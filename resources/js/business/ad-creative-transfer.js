import { transferItem } from '../spa/kernel/services/media/publications/transfer.js';

const retryable = error => [0, 408, 429, 500, 502, 503, 504].includes(error.status ?? 0);

window.addEventListener('alpine:init', () => {
    Alpine.data('adCreativeTransfer', ({ uploadEndpoint, stagingEndpoint, maxVideo, maxImage, maxDuration }) => {
        let file;
        let controller;
        let previewUrl = '';
        let timer;
        let sequence = 0;
        let alive = true;
        let server = {};
        let mutation = Promise.resolve();
        let conflict = false;
        let selectionRequest;
        let stagedClient;

        return {
            upload: {},
            localName: '',
            localSelection: false,
            loadingSelection: true,
            progress: 0,
            error: '',
            attemptType: '',
            preview: '',
            previewType: '',
            phase: '',

            get selectedType() { return this.$wire.formData.media_type; },
            get hasSelection() { return this.upload.id && this.upload.type === this.selectedType; },
            get selectedAttempt() { return this.attemptType === this.selectedType; },

            async init() {
                try {
                    const state = this.$root.dataset.uploadEndpoint ? await this.api() : {};
                    if (!alive) return;
                    this.apply(state);
                    this.poll();
                } catch {
                    this.attemptType = this.selectedType;
                    this.error = 'status_failed';
                } finally {
                    this.loadingSelection = false;
                    if (alive) this.notify();
                }
            },

            destroy() {
                alive = false;
                controller?.abort();
                clearTimeout(timer);
                if (previewUrl) URL.revokeObjectURL(previewUrl);
            },

            async api(action = '', data = null, signal, client = stagedClient) {
                const base = client ? stagingEndpoint : (this.$root.dataset.uploadEndpoint || uploadEndpoint);
                const url = new URL(action ? `${base}/${action}` : base, window.location.origin);
                if (client) url.searchParams.set('client_uid', client);
                let response;
                try {
                    response = await fetch(url, {
                        method: data ? 'POST' : 'GET', credentials: 'same-origin',
                        signal: signal ?? AbortSignal.timeout?.(15000),
                        cache: 'no-store',
                        headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                        body: data ? JSON.stringify(data) : undefined,
                    });
                } catch (error) {
                    if (error.name === 'AbortError') throw error;
                    throw Object.assign(new Error('connection'), { status: 0 });
                }
                const body = await response.json().catch(() => ({}));
                if (!response.ok) throw Object.assign(new Error(body.message ?? 'upload'), {
                    status: response.status, code: body.code ?? '',
                });
                return body;
            },

            apply(state) {
                server = state;
                this.upload = state;
                if (state.published || this.$wire.directCreativeId !== (state.id ?? null)) {
                    if (this.$wire.directCreativeId !== (state.id ?? null)) this.$wire.$set('formData.media_presentation', null, false);
                    this.$wire.$set('directCreativeId', state.id ?? null, false);
                }
                this.notify();
            },

            notify() {
                this.$dispatch('ad-creative-state', { ...this.upload, initialized: !this.loadingSelection,
                    phase: this.phase, progress: this.progress, error: this.error, preview: this.preview, previewType: this.previewType });
            },

            queueMutation(task) {
                const result = mutation.then(task);
                mutation = result.catch(() => {});
                return result;
            },

            clearPreview() {
                if (previewUrl) URL.revokeObjectURL(previewUrl);
                previewUrl = this.preview = '';
                this.previewType = this.localName = '';
                this.localSelection = false;
            },

            resetTransfer() {
                controller?.abort();
                clearTimeout(timer);
                this.progress = 0;
                return ++sequence;
            },

            poll() {
                clearTimeout(timer);
                if (!alive || this.phase || this.upload.published
                    || !['uploading', 'processing', 'ready'].includes(this.upload.status)) return;
                const revision = sequence;
                const tracked = this.upload.id;
                timer = setTimeout(async () => {
                    if (!alive || revision !== sequence) return;
                    try {
                        const before = this.upload.status;
                        const state = await this.api();
                        if (revision !== sequence || !alive) return;
                        if (state.id !== tracked && !state.published) {
                            this.clearPreview();
                            file = selectionRequest = null;
                            this.attemptType = this.selectedType;
                            this.error = 'conflict';
                        }
                        this.apply(state);
                        if (state.status === 'ready' && before !== 'ready' && [2, 6].includes(this.$wire.currentStep) && !state.submitted) {
                            this.$wire.$refresh();
                        }
                    } catch { /* Retry status polling after a transient network error. */ }
                    this.poll();
                }, this.upload.status === 'ready' ? 15000 : 2500);
            },

            async choose(input) {
                const selection = input.files?.[0];
                input.value = '';
                if (!selection || this.loadingSelection || this.upload.published) return;
                const type = this.selectedType;
                const mime = selection.type || this.mimeFor(selection.name);
                if (!mime.startsWith(type + '/')) {
                    this.attemptType = type;
                    this.error = 'file_type';
                    return;
                }
                if (selection.size > Number(type === 'video' ? maxVideo : maxImage)) {
                    this.attemptType = type;
                    this.error = 'size_limit';
                    return;
                }

                conflict = false;
                const revision = this.resetTransfer();
                this.clearPreview();
                file = selection;
                previewUrl = URL.createObjectURL(selection);
                this.preview = previewUrl;
                this.previewType = this.attemptType = type;
                this.localName = selection.name;
                this.localSelection = true;
                this.phase = 'starting';
                this.error = '';
                selectionRequest = null;
                this.notify();
                const [duration, identity] = await Promise.all([
                    type === 'video' ? this.duration(previewUrl) : null, this.fileIdentity(selection),
                ]).catch(() => [null, null]);
                if (!alive || sequence !== revision) return;
                if (duration > Number(maxDuration)) {
                    this.clearPreview();
                    file = null;
                    this.phase = '';
                    this.error = 'duration_limit';
                    this.notify();
                    this.poll();
                    return;
                }
                selectionRequest = { client_uid: crypto.randomUUID(), type, name: selection.name,
                    mime, size: selection.size, duration_seconds: duration, file_identity: identity };
                await this.begin(revision);
            },

            async begin(revision) {
                let current;
                try {
                    current = await this.queueMutation(async () => {
                        if (!alive || sequence !== revision) return null;
                        if (conflict) throw new Error('conflict');
                        const request = selectionRequest;
                        if (request.file_identity && server.status === 'uploading'
                            && server.file_identity === request.file_identity && server.type === request.type) return server;
                        if (stagingEndpoint) {
                            let state;
                            try {
                                state = await this.api('start', request, undefined, request.client_uid);
                            } catch (error) {
                                state = await this.api('', null, undefined, request.client_uid).catch(() => null);
                                if (!state?.id) throw error;
                            }
                            if (!alive || sequence !== revision) return null;
                            stagedClient = request.client_uid;
                            return state;
                        }
                        const expected = server.id ?? null;
                        try {
                            server = await this.api('start', { ...request, replaces: expected });
                        } catch (error) {
                            const latest = await this.api().catch(() => null);
                            if (latest?.client_uid === request.client_uid) {
                                server = latest;
                            } else {
                                if (latest) server = latest;
                                if (error.status === 409 || (latest && (latest.id ?? null) !== expected)) {
                                    conflict = true;
                                    throw new Error('conflict');
                                }
                                throw error;
                            }
                        }
                        return server;
                    });

                    if (!current || !alive || sequence !== revision) return;
                    this.localSelection = false;
                    controller = new AbortController();
                    this.apply(current);
                    if (current.status === 'uploading') await this.send(revision);
                } catch (error) {
                    if (!alive || sequence !== revision || error.name === 'AbortError') return;
                    this.attemptType = selectionRequest?.type ?? this.selectedType;
                    if (error.message === 'conflict' || error.status === 409) {
                        conflict = true;
                        const latest = await this.api().catch(() => server);
                        if (!alive || sequence !== revision) return;
                        this.clearPreview();
                        file = selectionRequest = null;
                        this.error = 'conflict';
                        this.apply(latest);
                    } else if (error.status === 429) {
                        this.error = ({
                            user_capacity_full: 'user_capacity_full',
                            video_capacity_full: 'video_capacity_full',
                            video_backlog: 'video_backlog',
                            publishing_paused: 'publishing_paused',
                            rate_limited: 'rate_limited',
                        })[error.code] ?? 'rate_limited';
                    } else if (!current && error.status === 422) {
                        this.clearPreview();
                        file = selectionRequest = null;
                        this.error = 'invalid_media';
                        this.apply(server);
                    } else {
                        this.error = current ? 'connection' : 'start_failed';
                    }
                } finally {
                    if (alive && sequence === revision) {
                        this.phase = '';
                        this.notify();
                        this.poll();
                    }
                }
            },

            mimeFor(name) {
                const ext = name.toLowerCase().split('.').pop();
                return { mp4: 'video/mp4', m4v: 'video/x-m4v', mov: 'video/quicktime', webm: 'video/webm',
                    avi: 'video/x-msvideo', mkv: 'video/x-matroska', mpg: 'video/mpeg', mpeg: 'video/mpeg',
                    '3gp': 'video/3gpp', '3g2': 'video/3gpp2', jpg: 'image/jpeg', jpeg: 'image/jpeg',
                    png: 'image/png', webp: 'image/webp' }[ext] ?? '';
            },

            async fileIdentity(selection) {
                const length = 65536;
                const middle = Math.max(0, Math.floor((selection.size - length) / 2));
                const sample = new Blob([
                    String(selection.size), selection.slice(0, length), selection.slice(middle, middle + length), selection.slice(-length),
                ]);
                const digest = await crypto.subtle.digest('SHA-256', await sample.arrayBuffer());
                return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
            },

            duration(url) {
                return new Promise(resolve => {
                    const element = document.createElement('video');
                    const finish = value => {
                        clearTimeout(timeout);
                        element.onloadedmetadata = element.onerror = null;
                        element.removeAttribute('src');
                        element.load();
                        resolve(value);
                    };
                    const timeout = setTimeout(() => finish(null), 1500);
                    element.preload = 'metadata';
                    element.onloadedmetadata = () => finish(Number.isFinite(element.duration) && element.duration > 0 ? element.duration : null);
                    element.onerror = () => finish(null);
                    element.src = url;
                });
            },

            async send(revision) {
                this.phase = 'uploading';
                this.notify();
                const { signal } = controller;
                const client = stagedClient;
                const id = this.upload.id;
                for (let attempt = 0; attempt < 3; attempt++) {
                    try {
                        const { upload, generation, completed_parts, status } = await this.api('resume', { id }, signal, client);
                        let state;
                        if (status === 'processed' || status === 'processing') {
                            state = await this.api('', null, signal, client);
                        } else {
                            const parts = upload ? await transferItem({ upload, completed_parts, file, signal,
                                concurrency: upload.upload_concurrency, onProgress: progress => {
                                    if (revision === sequence) {
                                        this.progress = progress;
                                        this.notify();
                                    }
                                } }) : [];
                            state = await this.api('complete', { id, generation, parts }, signal, client);
                        }
                        if (revision !== sequence || !alive) return;
                        if (state.id !== id && !state.published) throw new Error('conflict');
                        this.apply(state);
                        return;
                    } catch (error) {
                        if (signal.aborted || error.message === 'conflict' || attempt === 2 || !retryable(error)) throw error;
                        await new Promise(resolve => setTimeout(resolve, 1000 * (attempt + 1)));
                    }
                }
            },

            async retry() {
                if (this.loadingSelection || this.phase) return;
                if (this.error === 'status_failed') {
                    this.loadingSelection = true;
                    this.error = '';
                    await this.init();
                    return;
                }
                this.error = '';
                if (selectionRequest && file && this.previewType === this.selectedType && this.upload.error !== 'processing_failed') {
                    conflict = false;
                    this.phase = 'starting';
                    this.notify();
                    await this.begin(this.resetTransfer());
                    return;
                }
                if (this.upload.error === 'processing_failed') {
                    const revision = this.resetTransfer();
                    this.phase = 'starting';
                    this.notify();
                    try {
                        const state = await this.api('retry', { id: this.upload.id });
                        if (alive && revision === sequence) this.apply(state);
                    } catch {
                        if (alive && revision === sequence) this.error = 'connection';
                    } finally {
                        if (alive && revision === sequence) {
                            this.phase = '';
                            this.notify();
                            this.poll();
                        }
                    }
                    return;
                }
                this.$refs.file.click();
            },

            async remove() {
                if (this.upload.published || this.phase === 'removing') return;
                conflict = false;
                const clientToCancel = selectionRequest?.client_uid ?? stagedClient;
                const attached = Boolean(this.$root.dataset.uploadEndpoint && this.upload.id
                    && (!clientToCancel || this.upload.client_uid === clientToCancel));
                const apiClient = attached ? null : stagedClient;
                const revision = this.resetTransfer();
                this.attemptType = this.selectedType;
                this.phase = 'removing';
                this.error = '';
                if (stagingEndpoint && !attached) {
                    this.notify();
                    try {
                        await this.queueMutation(async () => {
                            if (!clientToCancel) return;
                            if (conflict) throw new Error('conflict');
                            await this.api('remove', { client_uid: clientToCancel }, undefined, clientToCancel);
                        });
                        if (!alive || sequence !== revision) return;
                        file = selectionRequest = null;
                        stagedClient = null;
                        server = {};
                        this.clearPreview();
                        this.upload = {};
                        this.$wire.$set('directCreativeId', null, false);
                        this.$wire.$set('formData.media_presentation', null, false);
                        this.phase = '';
                        this.notify();
                        this.$nextTick(() => this.$refs.file?.focus({ preventScroll: true }));
                    } catch (error) {
                        if (!alive || sequence !== revision) return;
                        this.phase = '';
                        this.error = error.message === 'conflict' || error.status === 409 ? 'conflict' : 'remove_failed';
                        this.notify();
                    }
                    return;
                }

                file = selectionRequest = null;
                this.clearPreview();
                this.upload = {};
                this.$wire.$set('directCreativeId', null, false);
                this.notify();
                this.$nextTick(() => this.$refs.file?.focus({ preventScroll: true }));
                let failure = '';
                try {
                    await this.queueMutation(async () => {
                        if (conflict) throw new Error('conflict');
                        const expected = server.id;
                        if (!expected) return;
                        try {
                            server = await this.api('remove', { id: expected }, undefined, apiClient);
                        } catch (error) {
                            const latest = await this.api('', null, undefined, apiClient).catch(() => null);
                            if (latest) server = latest;
                            if (latest && !latest.id && !latest.published) return;
                            if (error.status === 409 || (latest && latest.id !== expected)) {
                                conflict = true;
                                throw new Error('conflict');
                            }
                            throw error;
                        }
                    });
                } catch (error) {
                    failure = error.message === 'conflict' ? 'conflict' : 'remove_failed';
                } finally {
                    if (alive && sequence === revision) {
                        this.phase = '';
                        this.error = failure;
                        this.apply(server);
                        this.poll();
                    }
                }
            },
        };
    });
});
