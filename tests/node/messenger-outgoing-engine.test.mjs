import test from 'node:test';
import assert from 'node:assert/strict';
import { OutgoingEngine, retryDelay } from '../../resources/js/spa/kernel/services/chat/outgoing-engine.js';
import { cachePagination } from '../../resources/js/spa/kernel/helpers/chat/history-cursor.js';

class MemoryDatabase {
    rows = new Map();
    lock = null;
    key(actor, uid) { return String(actor) + ':' + uid; }
    async list(actor) { return [...this.rows.values()].filter(row => row.actor_id === actor).sort((a, b) => a.queued_at - b.queued_at); }
    async put(row) { this.rows.set(this.key(row.actor_id, row.client_uid), structuredClone(row)); }
    async remove(actor, uid) { this.rows.delete(this.key(actor, uid)); }
    async claim(actor, uid) {
        const row = this.rows.get(this.key(actor, uid));
        if (!row || !['queued', 'sending'].includes(row.stage)) return null;
        const value = { ...row, stage: 'sending' };
        await this.put(value); return value;
    }
    async cancel(actor, uid) {
        const row = this.rows.get(this.key(actor, uid));
        if (!row || row.stage === 'sending') return null;
        await this.remove(actor, uid); return row;
    }
    async lease(actor, owner, release) {
        if (this.lock && this.lock !== owner) return false;
        this.lock = release ? null : owner; return true;
    }
}
const deferred = () => { let resolve; const promise = new Promise(done => { resolve = done; }); return { promise, resolve }; };
const tick = () => new Promise(resolve => setImmediate(resolve));
const row = (uid, chat = 'chat-a', at = 1) => ({ actor_id: 7, chat_id: chat, content: uid, client_uid: uid, queued_at: at, stage: 'queued', attempts: 0 });
const engine = (database, send, extra = {}) => new OutgoingEngine({ database, send, actorId: 7, currentActor: () => 7, update() {}, ...extra });

test('captured recipient and actor survive UI changes; enqueue returns before acknowledgement', async () => {
    const db = new MemoryDatabase(), acknowledgement = deferred();
    const requests = [];
    const sender = engine(db, async payload => { requests.push(payload); return acknowledgement.promise; });
    await sender.enqueue({ chat_id: 'chat-a', content: 'Message A', client_uid: 'stable' });
    await tick();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].chat_id, 'chat-a');
    assert.equal(requests[0].expected_actor_id, 7);
    assert.equal((await db.list(7)).length, 1);
    acknowledgement.resolve({ id: 10 });
    await sender.flush();
    assert.equal((await db.list(7)).length, 0);
});

test('enqueue during the final empty scan is sent without waiting for a later recovery tick', async () => {
    const db = new MemoryDatabase();
    const scan = deferred();
    const originalList = db.list.bind(db);
    let holdFirstScan = true;
    db.list = async actor => {
        if (holdFirstScan) { holdFirstScan = false; await scan.promise; }
        return originalList(actor);
    };
    const requests = [];
    const sender = engine(db, async payload => { requests.push(payload.client_uid); return { id: requests.length }; });
    const alreadyRunning = sender.flush();
    await tick();
    const newlyQueued = sender.enqueue({ chat_id: 'chat-a', content: 'arrived during scan', client_uid: 'raced' });
    scan.resolve();
    await Promise.all([alreadyRunning, newlyQueued]);
    assert.deepEqual(requests, ['raced']);
    assert.equal((await db.list(7)).length, 0);
});

test('account switch stops unsent work and ignores late UI updates', async () => {
    const db = new MemoryDatabase(), acknowledgement = deferred();
    let actor = 7;
    const updates = [], requests = [];
    const sender = engine(db, payload => { requests.push(payload); return acknowledgement.promise; },
        { currentActor: () => actor, update: value => updates.push(value.stage) });
    await sender.enqueue({ chat_id: 'chat-a', content: 'First', client_uid: 'one' });
    await tick();
    await sender.enqueue({ chat_id: 'chat-a', content: 'Second', client_uid: 'two' });
    actor = 8;
    acknowledgement.resolve({ id: 10 });
    await sender.flush();
    assert.equal(requests.length, 1);
    assert.equal(updates.includes('sent'), false);
    assert.deepEqual((await db.list(7)).map(item => item.client_uid), ['two']);
    await assert.rejects(sender.enqueue({ chat_id: 'b', content: 'wrong account', client_uid: 'three' }));
});

test('scheduler permits two conversations and preserves each conversation FIFO', async () => {
    const db = new MemoryDatabase();
    for (const item of [row('a1', 'a', 1), row('a2', 'a', 2), row('b1', 'b', 3), row('c1', 'c', 4)]) await db.put(item);
    let active = 0, peak = 0;
    const chatActive = new Set(), requests = [];
    const sender = engine(db, async payload => {
        assert.equal(chatActive.has(payload.chat_id), false);
        chatActive.add(payload.chat_id); active++; peak = Math.max(peak, active); requests.push(payload.client_uid);
        await tick(); active--; chatActive.delete(payload.chat_id);
        return { id: requests.length };
    });
    await sender.flush();
    assert.equal(peak, 2);
    assert.ok(requests.indexOf('a1') < requests.indexOf('a2'));
    assert.equal((await db.list(7)).length, 0);
});

test('two tab workers share a lease and send a pending UID once', async () => {
    const db = new MemoryDatabase(), acknowledgement = deferred();
    await db.put(row('once'));
    let requests = 0;
    const send = async () => { requests++; await acknowledgement.promise; return { id: 1 }; };
    const a = engine(db, send), b = engine(db, send);
    const first = a.flush(); await tick();
    await b.flush();
    acknowledgement.resolve(); await first;
    clearTimeout(b.timer);
    assert.equal(requests, 1);
});

test('permanent failure waits for explicit retry and blocks its chat FIFO', async () => {
    const db = new MemoryDatabase(); await db.put(row('failed')); await db.put(row('next', 'chat-a', 2));
    const sender = engine(db, async () => { throw { response: { status: 403, data: { message: 'Blocked' } } }; });
    await sender.flush();
    const pending = await db.list(7);
    assert.equal(pending[0].stage, 'failed'); assert.equal(pending[0].status, 403);
    assert.equal(pending[1].attempts, 0);
    const requests = [];
    sender.send = async payload => { requests.push(payload.client_uid); return { id: 3 }; };
    await sender.retry('failed');
    assert.deepEqual(requests, ['failed', 'next']);
});

test('Retry-After is respected and automatic retries are bounded', async () => {
    const db = new MemoryDatabase(); await db.put(row('offline'));
    const sender = engine(db, async () => { throw { response: { status: 429, headers: { 'retry-after': '7' } } }; });
    const before = Date.now(); await sender.flush(); clearTimeout(sender.timer);
    const pending = (await db.list(7))[0];
    assert.equal(pending.stage, 'queued');
    assert.ok(pending.next_attempt_at >= before + 7000);
    await db.put({ ...pending, attempts: 4, next_attempt_at: 0 });
    await sender.flush();
    assert.equal((await db.list(7))[0].stage, 'failed');
    assert.equal(retryDelay({ response: { headers: { 'retry-after': new Date(11000).toUTCString() } } }, 1, 1000), 10000);
});

test('expired authentication pauses work and cancellation cannot cancel an active send', async () => {
    const db = new MemoryDatabase(); await db.put(row('expired'));
    const sender = engine(db, async () => { throw { response: { status: 401 } }; });
    await sender.flush();
    assert.equal((await db.list(7))[0].stage, 'auth_required');
    assert.equal(sender.paused, true);
    assert.equal(await sender.cancel('expired'), true);
    await db.put({ ...row('active'), stage: 'sending' });
    assert.equal(await sender.cancel('active'), false);
});

test('storage failure preserves composer ownership and starts no HTTP send', async () => {
    const db = new MemoryDatabase(); db.put = async () => { throw new Error('Quota exceeded'); };
    let sent = 0;
    await assert.rejects(engine(db, async () => { sent++; }).enqueue({ chat_id: 'a', content: 'Keep this text', client_uid: 'quota' }), /Quota/);
    assert.equal(sent, 0);
});

test('cache cursor is recalculated from retained history, including mobile truncation', () => {
    const messages = Array.from({ length: 115 }, (_, n) => ({ id: n + 1 }));
    assert.deepEqual(cachePagination(messages, { hasMore: false, nextBeforeId: null }, 100),
        { hasMore: true, nextBeforeId: 16, isLoadingOlder: false });
    assert.equal(cachePagination(messages, { hasMore: false }, 50).nextBeforeId, 66);
});
