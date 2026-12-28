import { prepareImageFile } from '../spa/kernel/services/media/prepare-media-file.js';

const MAX_BYTES = 25 * 1024 * 1024;
const supported = /^(image\/(jpeg|jpg|png|webp|gif))$/i;
const heic = /\.(heic|heif)$/i;
const mimeTypes = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', gif: 'image/gif', heic: 'image/heic', heif: 'image/heif' };

export function marketplaceImages(endpoint, dependencies = {}) {
    const active = new Map();
    const urls = new Set();
    const send = dependencies.send || request;
    const transfer = dependencies.transfer || upload;
    const prepare = dependencies.prepare || preparePhoto;
    const preview = dependencies.preview || (file => URL.createObjectURL(file));
    const release = dependencies.release || (url => URL.revokeObjectURL(url));
    const uuid = dependencies.uuid || (() => crypto.randomUUID());
    let stopped = false;
    let sequence = 0;
    let saveWire = null;
    let pollTimer;

    return {
        token: null, items: [], initializing: true, error: '', saving: false, saveRequested: false, removing: 0, cancelling: false,
        async init() {
            if (this.token) return;
            this.initializing = true;
            this.error = '';
            try {
                const data = await send(`${endpoint}/open`, 'POST');
                if (stopped) return;
                this.token = data.token;
                this.items = data.items.map(item => ({ ...item, progress: item.state === 'ready' ? 100 : 0, preview: null, file: null }));
                sequence = this.items.reduce((next, item) => Math.max(next, item.position + 1), 0);
                this.poll();
            } catch (error) {
                this.error = error.message;
            } finally {
                this.initializing = false;
            }
        },
        chooseFiles(fileList) {
            if (!this.token || this.saving || this.cancelling || this.saveRequested) return;
            this.error = '';
            for (let file of Array.from(fileList || [])) {
                const extension = file.name.split('.').pop().toLowerCase();
                if (!file.type && mimeTypes[extension]) file = new File([file], file.name, { type: mimeTypes[extension] });
                const valid = supported.test(file.type) || heic.test(file.name);
                const url = valid ? preview(file) : null;
                if (url) urls.add(url);
                this.items.push({
                    key: uuid(), position: sequence++, file, preview: url, url: null, progress: 0,
                    state: valid && file.size <= MAX_BYTES ? 'queued' : 'failed', retryable: valid && file.size <= MAX_BYTES,
                    message: !valid ? 'Choose a JPEG, PNG, WebP, GIF or HEIC image.' : file.size > MAX_BYTES ? 'This photo exceeds 25 MB.' : '',
                });
            }
            if (this.$refs?.input) this.$refs.input.value = '';
            this.pump();
        },
        pump() {
            if (stopped || this.cancelling) return;
            for (const item of this.items.filter(item => item.state === 'queued').slice(0, Math.max(0, 3 - active.size))) {
                const controller = new AbortController();
                active.set(item.key, controller);
                item.state = 'preparing';
                void this.run(item, controller);
            }
            void this.finishSave();
        },
        async run(item, controller) {
            let prepared;
            try {
                prepared = await prepare(item.file, controller.signal);
                if (controller.signal.aborted || stopped || !this.items.includes(item)) return;
                item.state = 'uploading';
                const result = await transfer(`${endpoint}/${this.token}/${item.key}`, prepared.file, item.position, controller.signal, value => {
                    item.progress = value;
                    if (value === 100 && item.state === 'uploading') item.state = 'processing';
                });
                if (controller.signal.aborted || stopped || !this.items.includes(item)) return;
                if (result.state === 'ready') this.markReady(item, result);
                else if (result.state === 'processing') item.state = 'processing';
                else throw new Error('Photo upload was cancelled or failed.');
            } catch (error) {
                if (!controller.signal.aborted && !stopped && this.items.includes(item)) {
                    item.state = 'failed';
                    item.message = error.message || 'Photo upload failed. Try again.';
                    this.saveRequested = false;
                }
            } finally {
                await prepared?.cleanup?.();
                active.delete(item.key);
                if (item.state === 'processing') this.poll();
                this.pump();
            }
        },
        markReady(item, result) {
            item.state = 'ready';
            item.progress = 100;
            item.url = result.url;
            item.file = null;
            item.message = '';
            if (item.preview && result.url) {
                const previous = item.preview;
                const loaded = new Image();
                loaded.onload = () => {
                    if (stopped || item.preview !== previous) return;
                    item.preview = null;
                    this.releasePreview(previous);
                };
                loaded.src = result.url;
            }
        },
        poll() {
            clearTimeout(pollTimer);
            if (stopped || !this.items.some(item => item.state === 'processing' && !active.has(item.key))) return;
            pollTimer = setTimeout(async () => {
                try {
                    const data = await send(`${endpoint}/${this.token}`, 'GET');
                    if (stopped) return;
                    for (const item of this.items) {
                        if (item.state !== 'processing' || active.has(item.key)) continue;
                        const remote = data.items.find(value => value.key === item.key);
                        if (remote?.state === 'ready') this.markReady(item, remote);
                        else if (!remote || remote.state === 'failed' || data.state !== 'open' || Date.now() - (item.pollStarted ||= Date.now()) > 120000) {
                            item.state = 'failed';
                            item.message = 'Upload could not be confirmed. Retry or remove this photo.';
                            this.saveRequested = false;
                        }
                    }
                } catch {
                    for (const item of this.items.filter(item => item.state === 'processing' && !active.has(item.key))) {
                        if (Date.now() - (item.pollStarted ||= Date.now()) > 120000) {
                            item.state = 'failed';
                            item.message = 'Connection lost. Retry or remove this photo.';
                            this.saveRequested = false;
                        }
                    }
                }
                this.pump();
                this.poll();
            }, 1500);
        },
        retry(item) {
            if (!item.file || !item.retryable || this.saving || this.cancelling) return;
            item.message = '';
            item.progress = 0;
            item.state = 'queued';
            this.pump();
        },
        async remove(item) {
            if (this.saving || this.cancelling) return;
            const index = this.items.indexOf(item);
            if (index < 0) return;
            this.items.splice(index, 1);
            this.removing++;
            active.get(item.key)?.abort();
            try {
                // Persist even a queued removal, so a late upload cannot reattach it.
                await send(`${endpoint}/${this.token}/${item.key}`, 'DELETE');
                this.releasePreview(item.preview);
            } catch (error) {
                if (!stopped) {
                    if (item.state !== 'ready') item.state = 'failed';
                    item.message = error.message;
                    this.items.splice(Math.min(index, this.items.length), 0, item);
                    this.error = 'Could not remove the photo. Try again.';
                    this.saveRequested = false;
                }
            } finally {
                this.removing--;
                this.pump();
            }
        },
        move(item, offset) {
            if (this.saving || this.cancelling) return;
            const index = this.items.indexOf(item);
            const target = index + offset;
            if (index < 0 || target < 0 || target >= this.items.length) return;
            this.items.splice(index, 1);
            this.items.splice(target, 0, item);
        },
        save(wire) {
            if (this.saving || this.cancelling || !this.token) return;
            saveWire = wire;
            this.saveRequested = true;
            this.error = '';
            void this.finishSave();
        },
        async finishSave() {
            if (!this.saveRequested || this.saving || this.cancelling || stopped || this.removing || active.size) return;
            if (this.items.some(item => ['queued', 'preparing', 'uploading', 'processing'].includes(item.state))) return;
            if (!this.items.length || this.items.some(item => item.state !== 'ready')) {
                this.error = 'Add at least one photo and retry or remove failed photos before saving.';
                this.saveRequested = false;
                return;
            }
            this.saving = true;
            try { await saveWire.submitForm(this.token, this.items.map(item => item.key)); }
            catch (error) { this.error = error.message || 'Could not save the product. Try again.'; }
            finally { this.saving = false; this.saveRequested = false; }
        },
        async cancel(wire) {
            if (this.saving || this.cancelling) return;
            this.cancelling = true;
            this.saveRequested = false;
            active.forEach(controller => controller.abort());
            try { await wire.cancelForm(this.token); }
            catch (error) {
                this.error = error.message || 'Could not cancel. Try again.';
                for (const item of this.items) {
                    if (['preparing', 'uploading', 'processing'].includes(item.state)) {
                        item.state = 'failed';
                        item.message = 'Upload stopped. Retry or remove this photo.';
                    }
                }
            }
            finally { this.cancelling = false; }
        },
        releasePreview(url) {
            if (url && urls.delete(url)) release(url);
        },
        destroy() {
            stopped = true;
            clearTimeout(pollTimer);
            active.forEach(controller => controller.abort());
            urls.forEach(release);
            urls.clear();
        },
    };
}

function csrfHeaders() {
    return { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('input[name="_token"]')?.value || '' };
}

async function request(url, method) {
    const response = await fetch(url, { method, headers: csrfHeaders(), credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout?.(30000) });
    if (response.status === 204) return {};
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.message || `Request failed (${response.status}).`);
    return body;
}

function upload(url, file, position, signal, progress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        const abort = () => xhr.abort();
        const finish = () => signal.removeEventListener('abort', abort);
        xhr.open('POST', url);
        xhr.timeout = 300000;
        Object.entries(csrfHeaders()).forEach(([key, value]) => xhr.setRequestHeader(key, value));
        xhr.upload.onprogress = event => { if (event.lengthComputable) progress(Math.round(event.loaded * 100 / event.total)); };
        xhr.onload = () => {
            finish();
            let body;
            try { body = JSON.parse(xhr.responseText); } catch { body = {}; }
            if (xhr.status >= 200 && xhr.status < 300 && body.state) resolve(body);
            else reject(new Error(body.message || `Photo upload failed (${xhr.status}). Try again.`));
        };
        xhr.onerror = xhr.ontimeout = () => { finish(); reject(new Error('Upload connection interrupted. Try again.')); };
        xhr.onabort = () => { finish(); reject(new DOMException('Upload cancelled', 'AbortError')); };
        if (signal.aborted) { reject(new DOMException('Upload cancelled', 'AbortError')); return; }
        signal.addEventListener('abort', abort, { once: true });
        const data = new FormData();
        data.append('image', file, file.name);
        data.append('position', String(position));
        xhr.send(data);
    });
}

async function preparePhoto(file, signal) {
    if (file.type === 'image/gif') return { file };
    const prepared = await prepareImageFile(file, { signal });
    if (supported.test(prepared.file.type)) return prepared;
    await prepared.cleanup?.();
    if (!heic.test(file.name)) throw new Error('This image format is not supported.');
    // Some browsers decode HEIC but keep the smaller original in the shared compressor.
    try {
        const bitmap = await createImageBitmap(file);
        try {
            const scale = Math.min(1, 2048 / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.9));
            if (!blob) throw new Error('Conversion failed');
            return { file: new File([blob], file.name.replace(heic, '.jpg'), { type: 'image/jpeg' }) };
        } finally { bitmap.close(); }
    } catch { throw new Error('This device cannot convert HEIC. Choose a JPEG or PNG copy.'); }
}

if (typeof window !== 'undefined') {
    window.addEventListener('alpine:init', () => Alpine.data('marketplaceImages', marketplaceImages));
}
