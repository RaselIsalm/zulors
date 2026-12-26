import { readPendingTextMessages, removePendingTextMessage } from './text-outbox.js';

const DATABASE = 'zulors-messenger-v2';
let opening;
const requestValue = request => new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
});

function openDatabase() {
    if (!opening) opening = new Promise((resolve, reject) => {
        if (!globalThis.indexedDB) return reject(new Error('Message storage is unavailable. Keep this text and enable browser storage.'));
        const request = indexedDB.open(DATABASE, 1);
        request.onupgradeneeded = () => {
            for (const name of ['pending', 'drafts', 'leases']) request.result.createObjectStore(name, { keyPath: 'key' });
        };
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('Close older Zulors tabs to update message storage.'));
        request.onsuccess = () => {
            request.result.onversionchange = () => { request.result.close(); opening = null; };
            resolve(request.result);
        };
    }).catch(error => { opening = null; throw error; });
    return opening;
}

export class MessengerDatabase {
    async transaction(name, action) {
        const database = await openDatabase();
        return new Promise((resolve, reject) => {
            const transaction = database.transaction(name, 'readwrite');
            let result;
            transaction.oncomplete = () => resolve(result);
            transaction.onerror = () => reject(transaction.error);
            transaction.onabort = () => reject(transaction.error || new Error('Message storage could not be updated.'));
            Promise.resolve(action(transaction.objectStore(name))).then(value => { result = value; }).catch(error => {
                transaction.abort(); reject(error);
            });
        });
    }
    async list(actorId) {
        const database = await openDatabase();
        const rows = await requestValue(database.transaction('pending').objectStore('pending').getAll());
        return rows.filter(row => String(row.actor_id) === String(actorId)).sort((a, b) => a.queued_at - b.queued_at);
    }
    async put(row) {
        row = JSON.parse(JSON.stringify(row)); // Vue reply snapshots may contain reactive proxies.
        return this.transaction('pending', async store => {
            const rows = await requestValue(store.getAll());
            const key = `${row.actor_id}:${row.client_uid}`;
            if (!rows.some(item => item.key === key) && rows.filter(item => String(item.actor_id) === String(row.actor_id)).length >= 100) {
                throw new Error('The message queue is full (100). Retry or cancel a pending message before sending another.');
            }
            const exists = rows.some(item => item.key === key);
            const queuedAt = exists ? row.queued_at : Math.max(Number(row.queued_at || Date.now()), ...rows.filter(item => String(item.actor_id) === String(row.actor_id)).map(item => Number(item.queued_at) + 1));
            await requestValue(store.put({ ...row, queued_at: queuedAt, key }));
        });
    }
    async remove(actorId, uid) {
        return this.transaction('pending', store => requestValue(store.delete(`${actorId}:${uid}`)));
    }
    async claim(actorId, uid) {
        return this.transaction('pending', async store => {
            const row = await requestValue(store.get(String(actorId) + ':' + uid));
            if (!row || !['queued', 'sending'].includes(row.stage)) return null;
            const sending = { ...row, stage: 'sending' };
            await requestValue(store.put(sending));
            return sending;
        });
    }
    async cancel(actorId, uid) {
        return this.transaction('pending', async store => {
            const row = await requestValue(store.get(String(actorId) + ':' + uid));
            if (!row || row.stage === 'sending') return null;
            await requestValue(store.delete(row.key));
            return row;
        });
    }
    async migrate(actorId) {
        // Copy first, remove second. A crash between them is harmless: UID is stable.
        for (const row of readPendingTextMessages(actorId)) {
            const existing = (await this.list(actorId)).some(item => item.client_uid === row.client_uid);
            if (!existing) await this.put({ ...row, actor_id: actorId, stage: 'queued', attempts: 0 });
            removePendingTextMessage(actorId, row.client_uid);
        }
    }
    async draft(actorId, chatId, value) {
        const key = `${actorId}:${chatId}`;
        if (value !== undefined) return this.transaction('drafts', store => requestValue(store.put({ key, ...value })));
        const database = await openDatabase();
        return requestValue(database.transaction('drafts').objectStore('drafts').get(key));
    }
    async lease(actorId, owner, release = false) {
        return this.transaction('leases', async store => {
            const key = String(actorId);
            const lease = await requestValue(store.get(key));
            if (lease && lease.owner !== owner && lease.expires > Date.now()) return false;
            await requestValue(store.put({ key, owner, expires: release ? 0 : Date.now() + 60000 }));
            return true;
        });
    }
}

export const messengerDatabase = new MessengerDatabase();
