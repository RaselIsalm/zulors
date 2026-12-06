import { PublicationDatabase } from '../spa/kernel/services/media/publications/database.js';
import { transferItem } from '../spa/kernel/services/media/publications/transfer.js';
import { fileTypes, fingerprint } from './campaign-creatives.js';

window.addEventListener('alpine:init', () => {
    Alpine.data('campaignMediaLibrary', ({ endpoint, account, limits, messages }) => {
        const cache = new PublicationDatabase(globalThis.indexedDB, 'zulors-campaign-library-v1');
        const memory = new Map();
        const active = new Map();
        const missing = new Set();
        const backoff = new Map();
        const owner = crypto.randomUUID();
        const stateKey = `zulors:campaign-media-batch:${account}`;
        const concurrency = matchMedia('(pointer: coarse), (max-width: 767px)').matches ? 2 : 4;
        let timer, stopped = false, running = false, scanCursor = null, scanAfter = 0;
        const key = (batch, uid) => `${account}:${batch}:${uid}`;

        return {
            statusLabels: { queued: 'Queued', uploading: 'Uploading', processing: 'Processing',
                ready: 'Ready', failed: 'Failed', cancelled: 'Cancelled' },
            tab: 'library', batches: [], batch: null, batchItems: [], library: [], counts: {},
            batchCursor: null, nextBatchCursor: null, nextLibraryCursor: null, nextHistoryCursor: null,
            registering: false, batchState: 'open', pendingFiles: [], progress: {}, error: '',

            init() {
                try {
                    const lastBatch = localStorage.getItem(stateKey);
                    if (lastBatch) void this.selectBatch(lastBatch);
                } catch { /* The batch can still be picked from server history. */ }
            },

            destroy() {
                stopped = true;
                clearTimeout(timer);
                active.forEach(controller => controller.abort());
            },

            async request(path = '', { method = 'GET', data, signal } = {}) {
                const response = await fetch(endpoint + path, {
                    method, credentials: 'same-origin', cache: 'no-store',
                    signal: signal ?? AbortSignal.timeout?.(20000),
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    body: data ? JSON.stringify(data) : undefined,
                });
                const body = await response.json().catch(() => ({}));
                if (!response.ok) throw Object.assign(new Error(body.message || messages.failed), {
                    status: response.status, retryAfter: Number(body.retry_after || response.headers.get('Retry-After')) || 5,
                });
                return body;
            },

            async open() {
                this.$refs.libraryDialog.showModal();
                await Promise.all([this.loadLibrary(), this.loadHistory()]);
                if (!this.batch) {
                    const latest = this.batches.find(batch => batch.state !== 'cancelled');
                    if (latest) await this.selectBatch(latest.id);
                }
                this.schedule(0);
            },

            async loadLibrary(cursor = null) {
                try {
                    const result = await this.request(cursor ? `?cursor=${encodeURIComponent(cursor)}` : '');
                    this.library = result.items;
                    this.nextLibraryCursor = result.next_cursor;
                } catch (error) { this.error = error.message; }
            },

            async loadHistory(cursor = null) {
                try {
                    const result = await this.request('/batches' + (cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''));
                    this.batches = result.batches;
                    this.nextHistoryCursor = result.next_cursor;
                } catch (error) { this.error = error.message; }
            },

            async selectBatch(id) {
                if (this.registering || this.pendingFiles.length) return;
                active.forEach(controller => controller.abort());
                this.batch = id;
                this.rememberBatch(id);
                scanCursor = null;
                scanAfter = 0;
                this.progress = {};
                this.batchCursor = null;
                this.batchItems = [];
                this.counts = {};
                this.batchState = 'paused';
                if (id) {
                    const records = await cache.list(account).catch(() => []);
                    this.pendingFiles = records.filter(record => record.batch === id).map(record => record.descriptor);
                    await this.loadBatch();
                }
                this.schedule(0);
            },

            async loadBatch(cursor = this.batchCursor) {
                if (!this.batch) return;
                const batch = this.batch;
                const result = await this.request(`/batches/${batch}` + (cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''))
                    .catch(error => { this.error = error.message; return null; });
                if (!result || this.batch !== batch) return;
                const previousReady = this.counts.published ?? 0;
                this.batchItems = result.items;
                this.counts = result.counts;
                this.batchState = result.state;
                this.batchCursor = cursor;
                this.nextBatchCursor = result.next_cursor;
                if (previousReady !== (this.counts.published ?? 0) && this.tab === 'library') void this.loadLibrary();
            },

            get total() { return Object.values(this.counts).reduce((sum, total) => sum + Number(total), 0); },

            async add(input) {
                const selected = Array.from(input.files);
                input.value = '';
                if (!selected.length || this.registering || this.pendingFiles.length) return;
                if (selected.length + this.total > 1000) { this.error = messages.limit; return; }
                this.registering = true;
                this.tab = 'batch';
                this.error = '';
                try {
                    if (!this.batch || this.batchState === 'cancelled') {
                        const id = crypto.randomUUID();
                        await this.request('/batches', { method: 'POST', data: { id } });
                        this.batch = id;
                        this.rememberBatch(id);
                        this.batchState = 'open';
                        this.batchCursor = null;
                        void this.loadHistory();
                    }
                    for (const file of selected) {
                        const mime = fileTypes[file.name.split('.').pop()?.toLowerCase()];
                        const type = mime?.split('/')[0];
                        if (!mime || !file.size || file.size > limits[type]) { this.error = messages.invalid; continue; }
                        const client_uid = crypto.randomUUID();
                        const localKey = key(this.batch, client_uid);
                        const descriptor = { client_uid, name: file.name, mime, type, size: file.size, file_identity: await fingerprint(file) };
                        await cache.transaction(['files', 'publications'], tx => {
                            tx.objectStore('files').put({ key: localKey, blob: file });
                            tx.objectStore('publications').put({ key: localKey, account, batch: this.batch, descriptor });
                        })
                            .catch(() => { memory.set(localKey, file); this.error = messages.keepOpen; });
                        this.pendingFiles.push(descriptor);
                    }
                    await this.register();
                } catch (error) { this.error = error.message; }
                finally { this.registering = false; this.schedule(0); }
            },

            async register() {
                while (this.pendingFiles.length && !stopped) {
                    const files = this.pendingFiles.slice(0, 25);
                    await this.request(`/batches/${this.batch}/files`, { method: 'POST', data: { files } });
                    this.pendingFiles.splice(0, files.length);
                    await cache.transaction(['publications'], tx => {
                        files.forEach(file => tx.objectStore('publications').delete(key(this.batch, file.client_uid)));
                    }).catch(() => {});
                }
                scanAfter = 0;
                await this.loadBatch();
            },

            async retryRegistration() {
                if (this.registering) return;
                this.registering = true;
                try { this.error = ''; await this.register(); }
                catch (error) { this.error = error.message; }
                finally { this.registering = false; this.schedule(0); }
            },

            async setState(state) {
                if (!this.batch || this.registering) return;
                if (state !== 'open') active.forEach(controller => controller.abort());
                try {
                    await this.request(`/batches/${this.batch}`, { method: 'PATCH', data: { state } });
                    this.batchState = state;
                    if (state === 'cancelled') {
                        const prefix = `${account}:${this.batch}:`;
                        const range = IDBKeyRange.bound(prefix, prefix + '\uffff');
                        for (const key of memory.keys()) if (key.startsWith(prefix)) memory.delete(key);
                        void cache.transaction(['files', 'publications'], tx => {
                            tx.objectStore('files').delete(range);
                            tx.objectStore('publications').delete(range);
                        }).catch(() => {});
                        this.rememberBatch(null);
                    }
                    await this.loadBatch();
                    void this.loadHistory();
                } catch (error) { this.error = error.message; }
                this.schedule(0);
            },

            rememberBatch(id) {
                try {
                    if (id) localStorage.setItem(stateKey, id);
                    else localStorage.removeItem(stateKey);
                } catch { /* Server batch history is still available. */ }
            },

            schedule(delay = 2500) {
                if (stopped) return;
                clearTimeout(timer);
                timer = setTimeout(() => this.tick(), delay);
            },

            async tick() {
                if (stopped || running) return;
                running = true;
                try {
                    if (!this.batch || !navigator.onLine) return;
                    await this.loadBatch();
                    if (this.batchState !== 'open' || active.size >= concurrency
                        || !(this.counts.queued || this.counts.uploading) || Date.now() < scanAfter) return;
                    const batch = this.batch;
                    for (let pages = 0; pages < 2 && active.size < concurrency; pages++) {
                        const page = await this.request(`/batches/${batch}?transferable=1` + (scanCursor ? `&cursor=${encodeURIComponent(scanCursor)}` : ''));
                        if (this.batch !== batch || page.state !== 'open' || stopped) break;
                        for (const item of page.items) {
                            if (active.size >= concurrency) break;
                            const localKey = key(batch, item.client_uid);
                            if (active.has(item.id) || missing.has(localKey) || (backoff.get(localKey) ?? 0) > Date.now()) continue;
                            const file = memory.get(localKey) || await cache.file(localKey).catch(() => null);
                            if (!file) { missing.add(localKey); this.progress[item.id] = { needsFile: true }; continue; }
                            if (stopped || this.batch !== batch || this.batchState !== 'open') return;
                            void this.send(batch, item, file, localKey);
                        }
                        if (active.size >= concurrency) break;
                        scanCursor = page.next_cursor;
                        if (!scanCursor) {
                            if (!active.size) scanAfter = Date.now() + 15000;
                            break;
                        }
                    }
                } catch (error) { this.error = error.message; }
                finally { running = false; this.schedule(); }
            },

            async send(batch, item, file, localKey) {
                const controller = new AbortController();
                active.set(item.id, controller);
                let leaseTimer;
                try {
                    const leased = await cache.lease(localKey, owner).catch(() => true);
                    if (!leased || controller.signal.aborted) return;
                    leaseTimer = setInterval(() => void cache.lease(localKey, owner).catch(() => {}), 10000);
                    const path = `/batches/${batch}/files/${item.id}`;
                    const options = { method: 'POST', data: {}, signal: controller.signal };
                    const session = await this.request(path + '/resume', options);
                    const parts = session.upload ? await transferItem({
                        upload: session.upload, completed_parts: session.completed_parts, file,
                        signal: controller.signal, concurrency: 1,
                        onProgress: percent => { this.progress[item.id] = { percent }; },
                    }) : [];
                    if (!['processing', 'processed', 'published'].includes(session.status)) {
                        await this.request(path + '/complete', {
                            ...options, data: { generation: session.generation, parts },
                        });
                    }
                    memory.delete(localKey);
                    void cache.transaction(['files'], tx => tx.objectStore('files').delete(localKey)).catch(() => {});
                    delete this.progress[item.id];
                } catch (error) {
                    if (!controller.signal.aborted) {
                        backoff.set(localKey, Date.now() + (error.retryAfter || 5) * 1000);
                        this.progress[item.id] = { error: error.status === 429 ? null : error.message };
                        if (error.status === 401 || error.status === 419) this.error = messages.session;
                    }
                } finally {
                    clearInterval(leaseTimer);
                    await cache.release(localKey, owner).catch(() => {});
                    active.delete(item.id);
                }
            },

            async reselect(item, input) {
                const file = input.files[0];
                input.value = '';
                if (!file) return;
                if (file.size !== item.size || await fingerprint(file) !== item.file_identity) {
                    this.error = messages.sameFile;
                    return;
                }
                const localKey = key(this.batch, item.client_uid);
                memory.set(localKey, file);
                void cache.transaction(['files'], tx => tx.objectStore('files').put({ key: localKey, blob: file })).catch(() => {});
                missing.delete(localKey);
                backoff.delete(localKey);
                scanCursor = null;
                scanAfter = 0;
                delete this.progress[item.id];
                this.schedule(0);
            },

            async retryFailed(item) {
                try {
                    await this.request(`/batches/${this.batch}/files/${item.id}/retry`, { method: 'POST', data: {} });
                    await this.loadBatch();
                } catch (error) { this.error = error.message; }
            },
        };
    });
});
