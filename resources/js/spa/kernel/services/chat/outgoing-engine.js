const PERMANENT = new Set([400, 403, 404, 409, 413, 415, 422]);

export function retryDelay(error, attempt, now = Date.now()) {
    const value = error?.response?.headers?.['retry-after'] ?? error?.response?.data?.retry_after;
    const seconds = Number(value);
    const headerDelay = Number.isFinite(seconds) ? seconds * 1000 : Date.parse(value) - now;
    return Math.max(1000, Number.isFinite(headerDelay) ? headerDelay : Math.min(60000, 1000 * (2 ** attempt)) + Math.random() * 500);
}

// One engine per store/account; all payloads retain the actor and recipient
// captured at enqueue time. UI state never determines the request recipient.
export class OutgoingEngine {
    constructor({ database, actorId, currentActor, send, update, online = () => globalThis.navigator?.onLine !== false }) {
        Object.assign(this, { database, actorId, currentActor, send, update, online });
        this.owner = globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`;
        this.running = null;
        this.timer = null;
        this.paused = false;
    }
    active() { return String(this.currentActor()) === String(this.actorId); }
    emit(row, result) { if (this.active()) this.update(row, result); }
    async enqueue(payload) {
        if (!this.active()) throw new Error('Your account changed. Open the conversation again.');
        const row = { ...payload, actor_id: this.actorId, queued_at: Date.now(), stage: 'queued', attempts: 0 };
        await this.database.put(row); // Composer may clear only after durable storage succeeds.
        this.emit(row);
        this.flush().catch(() => {});
        return row;
    }
    async restore() {
        await this.database.migrate?.(this.actorId);
        const rows = await this.database.list(this.actorId);
        for (const row of rows) this.emit(row);
        return rows;
    }
    async retry(uid) {
        const row = (await this.database.list(this.actorId)).find(item => item.client_uid === uid);
        if (!row || row.stage === 'sending') return false;
        this.paused = false;
        await this.database.put({ ...row, stage: 'queued', attempts: 0, next_attempt_at: 0, error: null });
        return this.flush();
    }
    async cancel(uid) {
        const row = await this.database.cancel(this.actorId, uid);
        if (!row) return false;
        this.emit({ ...row, stage: 'cancelled' });
        this.flush().catch(() => {});
        return true;
    }
    flush() {
        if (this.running) {
            // An enqueue can land after work() read an empty queue but before
            // its promise settles. Join that run, then scan once more so the
            // new row is not left until the 15s foreground recovery tick.
            return this.running.then(() => {
                if (this.active() && this.online() && !this.paused) return this.flush();
            });
        }
        if (!this.active() || !this.online() || this.paused) return Promise.resolve();
        clearTimeout(this.timer);
        this.running = this.work().finally(() => { this.running = null; });
        return this.running;
    }
    async work() {
        if (!await this.database.lease(this.actorId, this.owner)) {
            this.schedule(3000); return;
        }
        const heartbeat = setInterval(() => this.database.lease(this.actorId, this.owner).catch(() => {}), 15000);
        try {
            while (this.active() && this.online() && !this.paused) {
                const rows = await this.database.list(this.actorId);
                const chats = new Set();
                const ready = [];
                for (const row of rows) {
                    if (chats.has(row.chat_id)) continue;
                    chats.add(row.chat_id); // Failed/auth-paused rows hold their chat's FIFO.
                    if (['queued', 'sending'].includes(row.stage) && Number(row.next_attempt_at || 0) <= Date.now()) ready.push(row);
                }
                if (!ready.length) {
                    const delayed = rows.filter(row => row.stage === 'queued' && row.next_attempt_at > Date.now());
                    if (delayed.length) this.schedule(Math.min(...delayed.map(row => row.next_attempt_at)) - Date.now());
                    break;
                }
                await Promise.all(ready.slice(0, 2).map(row => this.deliver(row)));
            }
        } finally {
            clearInterval(heartbeat);
            await this.database.lease(this.actorId, this.owner, true);
            const heads = new Map();
            for (const row of await this.database.list(this.actorId)) if (!heads.has(row.chat_id)) heads.set(row.chat_id, row);
            if (this.active() && !this.paused && [...heads.values()].some(row => row.stage === 'queued' && Number(row.next_attempt_at || 0) <= Date.now())) this.schedule(1000);
        }
    }
    schedule(delay) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.flush().catch(() => {}), Math.max(1000, delay));
        this.timer.unref?.();
    }
    async deliver(row) {
        if (!this.active()) return;
        row = await this.database.claim(this.actorId, row.client_uid);
        if (!row) return;
        this.emit(row);
        try {
            const result = await this.send({ ...row, expected_actor_id: this.actorId });
            await this.database.remove(this.actorId, row.client_uid);
            this.emit({ ...row, stage: 'sent' }, result);
        } catch (error) {
            const status = Number(error?.response?.status || 0);
            const attempts = Number(row.attempts || 0) + 1;
            const auth = [401, 419].includes(status);
            const retry = !auth && !PERMANENT.has(status) && (!status || status === 408 || status === 429 || status >= 500) && attempts < 5;
            this.paused ||= auth;
            const next = { ...row, attempts, stage: auth ? 'auth_required' : retry ? 'queued' : 'failed',
                next_attempt_at: retry ? Date.now() + retryDelay(error, attempts) : 0,
                error: error?.response?.data?.message || error?.message || 'Message could not be sent.', status };
            await this.database.put(next);
            this.emit(next);
        }
    }
}
