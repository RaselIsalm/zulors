import { PublicationDatabase } from '../spa/kernel/services/media/publications/database.js';
import { transferItem } from '../spa/kernel/services/media/publications/transfer.js';
import { buildVideoPresentationMetadata } from '../spa/kernel/services/media/video-metadata.js';
import { captureVideoPoster } from '../spa/kernel/services/media/video-poster.js';

export const fileTypes = {
    jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp',
    mp4: 'video/mp4', m4v: 'video/x-m4v', mov: 'video/quicktime', webm: 'video/webm',
    avi: 'video/x-msvideo', mkv: 'video/x-matroska', mpg: 'video/mpeg', mpeg: 'video/mpeg',
    '3gp': 'video/3gpp', '3g2': 'video/3gpp2',
};

export async function fingerprint(file) {
    const sample = 65536;
    const middle = Math.max(0, Math.floor((file.size - sample) / 2));
    const bytes = new Blob([String(file.size), file.slice(0, sample), file.slice(middle, middle + sample), file.slice(-sample)]);
    const digest = await crypto.subtle.digest('SHA-256', await bytes.arrayBuffer());
    return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
}

function videoMetadata(url) {
    return new Promise(resolve => {
        const video = document.createElement('video');
        const finish = metadata => {
            clearTimeout(timer);
            video.onloadedmetadata = video.onerror = null;
            video.removeAttribute('src');
            video.load();
            resolve(metadata);
        };
        const timer = setTimeout(() => finish(null), 1500);
        video.preload = 'metadata';
        video.onloadedmetadata = () => finish(buildVideoPresentationMetadata(
            video.videoWidth, video.videoHeight, video.duration
        ));
        video.onerror = () => finish(null);
        video.src = url;
    });
}

function captureLocalPoster(upload, file, isCurrent, onReady) {
    void captureVideoPoster(file).then(poster => {
        if (!poster || !isCurrent()) return;
        upload.preview_thumbnail_url = poster;
        onReady();
    }).catch(() => {});
}

window.addEventListener('alpine:init', () => {
    Alpine.data('campaignCreatives', ({ manifest, initial, staging, saved, account, limits, messages }) => {
        const files = new PublicationDatabase(globalThis.indexedDB, 'zulors-campaign-files-v1');
        const controllers = new Map();
        const selectedFiles = new Map();
        const urls = new Map();
        let timer;
        let stopped = false;
        let polling = false;
        let pollCursor = 0;
        const cacheKey = uid => `${account}:${uid}`;
        const forgetFile = uid => {
            if (!uid) return;
            selectedFiles.delete(uid);
            if (urls.has(uid)) URL.revokeObjectURL(urls.get(uid));
            urls.delete(uid);
            void files.transaction(['files'], tx => tx.objectStore('files').delete(cacheKey(uid))).catch(() => {});
        };
        const preview = (upload, asset) => upload?.client_uid && urls.has(upload.client_uid)
            ? { ...upload.asset, type: upload.type, source_url: urls.get(upload.client_uid), upload_status: upload.status,
                metadata: upload.preview_metadata || upload.asset?.metadata || asset?.metadata,
                thumbnail_url: upload.preview_thumbnail_url || upload.asset?.thumbnail_url || asset?.thumbnail_url }
            : upload?.asset || asset;
        const task = (row, key) => row[key]?.client_uid ? { row, key, upload: row[key] } : null;

        return {
            rows: initial.map(row => ({ ...row, upload: row.upload.id ? { ...row.upload, attached: true } : null,
                replacement: row.replacement ? { ...row.replacement, attached: true } : null })),
            reelsId: manifest.reels_id,
            notice: '',

            get mediaMode() {
                const types = new Set(this.rows.map(row => this.status(row)?.type || this.asset(row)?.type)
                    .filter(type => type === 'image' || type === 'video'));
                return types.size > 1 ? 'mixed' : (types.values().next().value ?? null);
            },

            init() {
                this.notify(true);
                for (const row of this.rows) {
                    for (const upload of [row.upload, row.replacement]) {
                        if (upload && ['queued', 'uploading'].includes(upload.status)) void this.restoreFile(upload);
                    }
                    this.finishReplacement(row);
                }
                this.tick();
            },

            destroy() {
                stopped = true;
                clearTimeout(timer);
                controllers.forEach(controller => controller.abort());
                urls.forEach(url => URL.revokeObjectURL(url));
            },

            async restoreFile(upload) {
                const file = await files.file(cacheKey(upload.client_uid)).catch(() => null);
                if (stopped) return;
                upload.needs_file = !file;
                if (file) {
                    selectedFiles.set(upload.client_uid, file);
                    urls.set(upload.client_uid, URL.createObjectURL(file));
                    if (upload.type === 'video') void this.hydrateVideoPreview(upload, file);
                }
                this.notify();
            },

            async hydrateVideoPreview(upload, file) {
                const uid = upload.client_uid;
                const metadata = await videoMetadata(urls.get(uid));
                if (stopped || selectedFiles.get(uid) !== file) return;
                if (metadata) upload.preview_metadata = metadata;
                this.notify();
                captureLocalPoster(upload, file,
                    () => !stopped && selectedFiles.get(uid) === file,
                    () => this.notify());
            },

            asset(row) { return preview(row.upload, row.asset); },
            status(row) { return row.replacement ?? row.upload; },
            statusText(row) {
                const upload = this.status(row);
                if (upload?.error_message) return upload.error_message;
                if (upload?.needs_file || upload?.status === 'cancelled') return messages.reselect;
                return messages[upload?.status] || messages.ready;
            },

            notify(initializing = false) {
                const creativeSource = this.$wire.formData.source_type === 'creative';
                const items = this.rows.filter(row => row.entry.media_id || row.entry.library_id || row.upload?.id).map(row => {
                    const { id, media_id, library_id, reels_only } = row.entry;
                    const reference = media_id ? { media_id } : library_id ? { library_id } : { upload_id: row.upload.id };
                    return { id, reels_only, ...reference,
                        ...(!creativeSource && row.entry.placements ? { placements: row.entry.placements } : {}),
                        ...(row.replacement?.id ? { replacement_id: row.replacement.id } : {}) };
                });
                this.$dispatch('ad-campaign-creatives', {
                    manifest: { items, reels_id: this.reelsId },
                    rows: this.rows.map(row => ({
                        id: row.entry.id, reelsOnly: row.entry.reels_only, asset: this.asset(row),
                        status: this.status(row)?.status ?? row.asset?.upload_status ?? 'ready',
                        name: this.status(row)?.name || row.name,
                        statusText: this.statusText(row),
                        valid: Boolean(row.entry.media_id || row.entry.library_id || row.upload && !['failed', 'cancelled'].includes(row.upload.status)),
                    })),
                    initializing,
                });
            },

            async request(upload, action = '', data, signal) {
                const endpoint = upload.attached ? this.$root?.dataset.savedEndpoint || saved : staging;
                const url = new URL(action ? `${endpoint}/${action}` : endpoint, location.origin);
                if (upload.attached) url.searchParams.set('id', upload.id);
                else url.searchParams.set('client_uid', upload.client_uid);
                const response = await fetch(url, {
                    method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
                    signal: signal ?? AbortSignal.timeout?.(15000),
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    body: data ? JSON.stringify(data) : undefined,
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok) throw Object.assign(new Error(result.message || messages.failed), {
                    status: response.status, code: result.code, retryAfter: result.retry_after || 5,
                });
                return result;
            },

            add(input, type) {
                const selected = Array.from(input.files);
                input.value = '';
                if (!selected.length) return;
                if (this.mediaMode === 'mixed' || (this.mediaMode && this.mediaMode !== type)) {
                    this.notice = messages.mediaMode;
                    return;
                }
                if (type === 'video' && (selected.length > 1 || this.mediaMode === 'video')) {
                    this.notice = messages.singleVideo;
                    return;
                }
                this.notice = '';
                for (const file of selected) {
                    const row = { entry: { id: crypto.randomUUID(), reels_only: false },
                    asset: { type }, upload: null, replacement: null };
                    this.rows.push(row);
                    void this.register(this.rows.at(-1), 'upload', file, type);
                }
            },

            replace(row, input) {
                const file = input.files[0];
                input.value = '';
                if (!file) return;
                const current = this.status(row);
                const type = current?.type || this.asset(row)?.type;
                const key = row.entry.media_id || row.entry.library_id || row.upload?.id ? 'replacement' : 'upload';
                if (row[key]) this.discard(row[key]);
                void this.register(row, key, file, type);
            },

            async resumeFile(row, file) {
                const upload = this.status(row);
                const same = upload.file_identity && await fingerprint(file).catch(() => '') === upload.file_identity;
                if (!same) {
                    upload.error_message = messages.sameFile;
                    return;
                }
                await this.rememberFile(upload.client_uid, file);
                if (upload.type === 'video') await this.hydrateVideoPreview(upload, file);
                upload.needs_file = false;
                upload.error_message = '';
                this.notify();
            },

            async rememberFile(uid, file) {
                selectedFiles.set(uid, file);
                if (urls.has(uid)) URL.revokeObjectURL(urls.get(uid));
                urls.set(uid, URL.createObjectURL(file));
                await files.transaction(['files'], tx => tx.objectStore('files').put({ key: cacheKey(uid), blob: file })).catch(() => {});
            },

            async register(row, key, file, type) {
                const uid = crypto.randomUUID();
                const mime = fileTypes[file.name.split('.').pop().toLowerCase()];
                row[key] = { client_uid: uid, type, name: file.name, status: 'registering', progress: 0 };
                const upload = row[key];
                this.notify();
                if (!mime?.startsWith(type + '/') || !file.size || file.size > limits[type]) {
                    Object.assign(upload, { status: 'failed', error_message: messages.invalid });
                    this.notify();
                    return;
                }
                void this.rememberFile(uid, file);
                if (key === 'upload') this.notify();
                const [identity, metadata] = await Promise.all([
                    fingerprint(file).catch(() => null),
                    type === 'video' ? videoMetadata(urls.get(uid)) : null,
                ]);
                if (stopped || row[key]?.client_uid !== uid || !this.rows.includes(row)) return;
                if (type === 'video') {
                    if (metadata) upload.preview_metadata = metadata;
                    this.notify();
                    captureLocalPoster(upload, file,
                        () => !stopped && row[key]?.client_uid === uid && this.rows.includes(row),
                        () => this.notify());
                }
                const duration = Number(metadata?.duration_seconds || 0) || null;
                if (duration > limits.duration) {
                    Object.assign(upload, { status: 'failed', error_message: messages.duration });
                    forgetFile(uid);
                    this.notify();
                    return;
                }
                upload.descriptor = { client_uid: uid, name: file.name, mime, type, size: file.size,
                    duration_seconds: duration, file_identity: identity, append: true };
                await this.start(row, key, upload);
            },

            async start(row, key, upload) {
                if (upload.starting) return;
                upload.starting = true;
                try {
                    const state = await this.request(upload, 'start', upload.descriptor);
                    if (stopped || row[key]?.client_uid !== upload.client_uid || !this.rows.includes(row)) {
                        if (!stopped) this.discard(state);
                        return;
                    }
                    Object.assign(upload, state);
                } catch (error) {
                    const transient = !error.status || error.status >= 500 || (error.status === 429 && error.code !== 'publishing_paused');
                    upload.status = transient ? 'queued' : 'failed';
                    upload.retry_at = transient ? Date.now() + (error.retryAfter ?? 5) * 1000 : 0;
                    upload.error_message = transient ? '' : error.message;
                } finally {
                    upload.starting = false;
                }
                if (!stopped) this.notify();
            },

            async send(row, key, upload) {
                const file = selectedFiles.get(upload.client_uid);
                if (!file) return;
                const controller = new AbortController();
                controllers.set(upload.client_uid, controller);
                const { signal } = controller;
                try {
                    const session = await this.request(upload, 'resume', { id: upload.id }, signal);
                    let state;
                    if (['processed', 'processing'].includes(session.status)) {
                        state = await this.request(upload, '', null, signal);
                    } else {
                        upload.status = 'uploading';
                        this.notify();
                        const parts = session.upload ? await transferItem({
                            upload: session.upload, completed_parts: session.completed_parts, file, signal,
                            concurrency: session.upload.upload_concurrency, onProgress: percent => { upload.progress = percent; },
                        }) : [];
                        state = await this.request(upload, 'complete', { id: upload.id, generation: session.generation, parts }, signal);
                    }
                    if (!signal.aborted) this.applyState(row, key, state);
                } catch (error) {
                    if (signal.aborted) return;
                    if (error.status === 429 && error.code !== 'publishing_paused' || !navigator.onLine || !error.status || error.status >= 500) {
                        upload.status = 'queued';
                        upload.retry_at = Date.now() + (error.retryAfter ?? 5) * 1000;
                    } else {
                        upload.status = 'failed';
                        upload.error_message = error.status === 410 ? messages.reselect : error.message;
                    }
                } finally {
                    controllers.delete(upload.client_uid);
                    if (!stopped) this.notify();
                }
            },

            applyState(row, key, state) {
                if (!state.id || row[key]?.id !== state.id) return;
                Object.assign(row[key], state, { error_message: '', retry_at: 0 });
                if (state.status === 'ready') forgetFile(state.client_uid);
                this.finishReplacement(row);
            },

            finishReplacement(row) {
                if (row.replacement?.status !== 'ready') return;
                if (row.upload) this.discard(row.upload);
                delete row.entry.media_id;
                delete row.entry.library_id;
                row.upload = row.replacement;
                row.replacement = null;
                this.notify();
            },

            async retry(row) {
                const key = row.replacement ? 'replacement' : 'upload';
                const upload = row[key];
                if (!upload || upload.retrying) return;
                upload.error_message = '';
                upload.retrying = true;
                try {
                    if (!upload.id && upload.descriptor) await this.start(row, key, upload);
                    else if (upload.error === 'processing_failed') this.applyState(row, key, await this.request(upload, 'retry', { id: upload.id }));
                    else if (selectedFiles.has(upload.client_uid)) upload.status = 'queued';
                    else upload.needs_file = true;
                } catch (error) {
                    upload.error_message = error.message;
                } finally {
                    upload.retrying = false;
                    this.notify();
                }
            },

            discard(upload) {
                controllers.get(upload.client_uid)?.abort();
                forgetFile(upload.client_uid);
                if (upload.id && !upload.attached) {
                    void this.request(upload, 'remove', { client_uid: upload.client_uid }).catch(() => {});
                }
            },

            remove(row) {
                if (row.upload) this.discard(row.upload);
                if (row.replacement) this.discard(row.replacement);
                this.rows.splice(this.rows.indexOf(row), 1);
                this.notice = '';
                if (this.reelsId === row.entry.id) this.reelsId = null;
                this.$dispatch('ad-creative-change');
                this.notify();
            },

            cancelReplacement(row) {
                this.discard(row.replacement);
                row.replacement = null;
                this.notify();
            },

            reorder(row, direction) {
                const from = this.rows.indexOf(row);
                const to = from + direction;
                if (to < 0 || to >= this.rows.length) return;
                this.rows.splice(from, 1);
                this.rows.splice(to, 0, row);
                this.$dispatch('ad-creative-change');
                this.notify();
            },

            tick() {
                if (stopped) return;
                const tasks = this.rows.flatMap(row => [task(row, 'upload'), task(row, 'replacement')]).filter(Boolean);
                if (navigator.onLine) {
                    for (const { row, key, upload } of tasks) {
                        if (!upload.id && upload.descriptor && upload.status === 'queued' && upload.retry_at <= Date.now()) {
                            void this.start(row, key, upload);
                        }
                    }
                    for (const { row, key, upload } of tasks) {
                        if (controllers.size >= 2) break;
                        if (upload.id && ['queued', 'uploading'].includes(upload.status)
                            && (upload.retry_at ?? 0) <= Date.now() && !controllers.has(upload.client_uid)) void this.send(row, key, upload);
                    }
                    const pending = tasks.filter(({ upload }) => upload.status === 'processing');
                    if (!polling && pending.length) {
                        const { row, key, upload } = pending[pollCursor++ % pending.length];
                        polling = true;
                        void this.request(upload).then(state => {
                            if (!stopped) {
                                this.applyState(row, key, state);
                                this.notify();
                            }
                        }).catch(() => {}).finally(() => { polling = false; });
                    }
                }
                timer = setTimeout(() => this.tick(), 1800);
            },
        };
    });
});
