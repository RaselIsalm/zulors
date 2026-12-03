import { transferItem } from '../spa/kernel/services/media/publications/transfer.js';

const retryable = error => [0, 408, 429, 500, 502, 503, 504].includes(error.status ?? 0);

window.addEventListener('alpine:init', () => {
    Alpine.data('adCreativeTransfer', ({ uploadEndpoint, maxVideo, maxImage, maxDuration }) => {
        let file;
        let controller;
        let previewUrl = '';
        let timer;
        let sequence = 0;
        let alive = true;

        return {
            upload: {},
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
                    const state = await this.api();
                    if (!alive) return;
                    this.apply(state);
                    this.poll();
                } catch {
                    // The server form still displays existing saved assets.
                } finally {
                    this.loadingSelection = false;
                }
            },

            destroy() {
                alive = false;
                controller?.abort();
                clearTimeout(timer);
                if (previewUrl) URL.revokeObjectURL(previewUrl);
            },

            async api(action = '', data = null, signal) {
                let response;
                try {
                    response = await fetch(action ? `${uploadEndpoint}/${action}` : uploadEndpoint, {
                        method: data ? 'POST' : 'GET', credentials: 'same-origin', signal,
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
                if (!response.ok) throw Object.assign(new Error(body.message ?? 'upload'), { status: response.status });
                return body;
            },

            apply(state) {
                this.upload = state;
                this.notify();
            },

            notify() {
                this.$dispatch('ad-creative-state', { ...this.upload, phase: this.phase, progress: this.progress, error: this.error });
            },

            poll() {
                clearTimeout(timer);
                if (!alive || this.upload.published || !['uploading', 'processing', 'ready'].includes(this.upload.status)) return;
                const revision = sequence;
                timer = setTimeout(async () => {
                    if (!alive || revision !== sequence) return;
                    try {
                        const before = this.upload.status;
                        const state = await this.api();
                        if (revision !== sequence || !alive) return;
                        this.apply(state);
                        if (state.status === 'ready' && before !== 'ready' && [2, 6].includes(this.$wire.currentStep) && !state.submitted) {
                            this.$wire.$refresh();
                        }
                    } catch { /* Retry status polling after a transient network error. */ }
                    this.poll();
                }, 2500);
            },

            async choose(input) {
                if (this.loadingSelection) return;
                const selection = input.files?.[0];
                input.value = '';
                if (!selection) return;
                const type = this.selectedType;
                this.error = '';
                const mime = selection.type || this.mimeFor(selection.name);
                this.attemptType = type;
                if (!mime.startsWith(type + '/')) {
                    this.error = 'file_type';
                    return;
                }
                if (selection.size > Number(type === 'video' ? maxVideo : maxImage)) {
                    this.error = 'size_limit';
                    return;
                }
                file = selection;
                controller?.abort();
                clearTimeout(timer);
                if (previewUrl) URL.revokeObjectURL(previewUrl);
                previewUrl = URL.createObjectURL(selection);
                this.preview = previewUrl;
                this.previewType = type;
                this.phase = 'starting';
                this.progress = 0;
                const revision = ++sequence;
                controller = new AbortController();
                this.notify();
                try {
                    const [duration, identity] = await Promise.all([
                        type === 'video' ? this.duration(previewUrl) : null, this.fileIdentity(selection),
                    ]);
                    if (sequence !== revision) return;
                    if (duration > Number(maxDuration)) {
                        this.error = 'duration_limit';
                        return;
                    }
                    const canResume = this.upload.status === 'uploading' && identity === this.upload.file_identity && this.upload.type === type;
                    if (!canResume) {
                        const state = await this.api('start', { client_uid: crypto.randomUUID(), type, name: selection.name,
                            mime, size: selection.size, duration_seconds: duration, file_identity: identity,
                            replaces: this.upload.id ?? null }, controller.signal);
                        if (sequence !== revision || !alive) return;
                        this.apply(state);
                    }
                    if (revision !== sequence || !alive) return;
                    this.$wire.$set('directCreativeId', this.upload.id, false);
                    await this.send(revision);
                } catch (error) {
                    if (revision === sequence && error.name !== 'AbortError') {
                        this.error = 'connection';
                        try { this.apply(await this.api()); } catch { /* Preserve the retry control while offline. */ }
                    }
                } finally {
                    if (revision === sequence) {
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
                for (let attempt = 0; attempt < 3; attempt++) {
                    try {
                        const { upload, generation, completed_parts, status } = await this.api('resume', { id: this.upload.id }, signal);
                        if (status === 'processed' || status === 'processing') break;
                        const parts = upload ? await transferItem({ upload, completed_parts, file, signal,
                            concurrency: upload.upload_concurrency, onProgress: progress => {
                                if (revision === sequence) {
                                    this.progress = progress;
                                    this.notify();
                                }
                            } }) : [];
                        const state = await this.api('complete', { id: this.upload.id, generation, parts }, signal);
                        if (revision === sequence && alive) this.apply(state);
                        break;
                    } catch (error) {
                        if (signal.aborted || attempt === 2 || !retryable(error)) throw error;
                        await new Promise(resolve => setTimeout(resolve, 1000 * (attempt + 1)));
                    }
                }
            },

            async retry() {
                this.error = '';
                if (this.upload.error === 'processing_failed') {
                    try { this.apply(await this.api('retry', { id: this.upload.id })); }
                    catch { this.error = 'connection'; }
                    this.poll();
                    return;
                }
                if (file && this.upload.id && this.upload.status === 'uploading') {
                    controller?.abort();
                    controller = new AbortController();
                    const revision = ++sequence;
                    try { await this.send(revision); }
                    catch (error) { if (revision === sequence && error.name !== 'AbortError') this.error = 'connection'; }
                    finally { if (revision === sequence) { this.phase = ''; this.notify(); this.poll(); } }
                } else {
                    this.$refs.file.click();
                }
            },

            async remove() {
                controller?.abort();
                const revision = ++sequence;
                try {
                    this.apply(await this.api('remove', { id: this.upload.id }));
                    if (revision !== sequence) return;
                    this.$wire.$set('directCreativeId', null, false);
                    if (previewUrl) URL.revokeObjectURL(previewUrl);
                    previewUrl = this.preview = '';
                    this.error = this.phase = '';
                } catch { this.error = 'connection'; }
                this.notify();
            },
        };
    });
});
