const SAVE_DELAY = 750;
const RETRYABLE_STATUS = [0, 408, 429, 500, 502, 503, 504];
const RECOVERY_DATABASE = 'zulors-campaign-drafts';

function mutationId() {
    return globalThis.crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, digit =>
        (Number(digit) ^ (globalThis.crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16));
}

function draftCache(key, value, scope = null) {
    const data = value == null ? value : JSON.parse(JSON.stringify(value));
    return new Promise((resolve, reject) => {
        if (!window.indexedDB) {
            reject(new Error('Draft recovery storage is unavailable'));
            return;
        }

        const request = window.indexedDB.open(RECOVERY_DATABASE, 1);
        request.onupgradeneeded = () => request.result.createObjectStore('pending');
        request.onerror = () => reject(request.error);
        request.onsuccess = () => {
            const db = request.result;
            const transaction = db.transaction('pending', value === undefined ? 'readonly' : 'readwrite');
            const store = transaction.objectStore('pending');
            const operation = scope ? store.getAll(IDBKeyRange.bound(scope + ':', scope + ':\uffff'))
                : data === undefined ? store.get(key) : data === null ? store.delete(key) : store.put(data, key);
            transaction.oncomplete = () => { db.close(); resolve(operation.result); };
            transaction.onabort = () => { db.close(); reject(transaction.error); };
        };
    });
}

function sameValue(a, b) {
    return JSON.stringify(a) === JSON.stringify(b);
}

if (typeof document !== 'undefined') {
    document.addEventListener('click', event => {
        const link = event.target.closest?.('a[href]');
        if (!link || !window.indexedDB || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href);
        if (url.origin !== window.location.origin || !['/logout', '/auth/logout'].includes(url.pathname)) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        const leave = () => window.location.assign(url.href);
        try {
            const request = window.indexedDB.deleteDatabase(RECOVERY_DATABASE);
            request.onsuccess = request.onerror = request.onblocked = leave;
        } catch {
            leave();
        }
    }, true);
}

window.addEventListener('alpine:init', () => {
    Alpine.data('adBuilder', (stepLabel, errors, hasPhone, settings) => ({
        stepLabel,
        activeStep: 1,
        completed: 0,
        saved: null,
        observed: null,
        version: null,
        saveTimer: null,
        saveRequest: null,
        pendingPatch: null,
        saveFailed: false,
        saveMessage: '',
        saveAttempts: 0,
        conflict: false,
        storageUnavailable: false,
        cacheReady: false,
        recovery: null,
        recoveryTab: null,
        needsCreativeReselection: false,
        lastSaved: null,
        draftEditor: false,
        pendingAction: '',
        slowAction: false,
        actionFailed: false,
        checkingCreative: false,
        clientError: '',
        invalidField: '',
        inputRevision: 0,
        reviewSnapshot: null,
        previewDesktop: window.matchMedia('(min-width: 1024px)').matches,
        previewMedia: null,
        previewResize: null,
        creativeTransfer: {},
        fallbackMedia: {},
        fallbackUploading: {},
        previewAsset: null,
        interceptors: [],
        disposed: false,

        get visibleStep() { return this.activeStep; },
        get uploadNeedsPage() { return Object.values(this.fallbackUploading).some(Boolean) || this.creativeTransfer.phase === 'starting'; },
        get reelsMediaUrl() { return this.previewAsset?.reels_media_type === 'video' ? this.previewAsset.reels_media_url : null; },
        get reviewReady() { return this.reviewSnapshot !== null && this.reviewSnapshot === this.snapshot(); },
        get maxStep() { return Math.min(6, Math.max(this.activeStep, this.completed + 1)); },
        get saving() { return Boolean(this.saveRequest); },
        get saveStatus() {
            if (this.saveFailed) return this.saveMessage;
            if (this.saving) return settings.messages.saving;
            if (this.dirty) return settings.messages.unsaved;
            return this.lastSaved
                ? settings.messages.saved.replace('__TIME__', new Intl.DateTimeFormat(undefined, { timeStyle: 'short' }).format(new Date(this.lastSaved)))
                : settings.messages.allSaved;
        },

        init() {
            this.draftEditor = this.$root.hasAttribute('data-draft-editor');
            this.version = this.$wire.savedVersion;
            this.activeStep = this.$wire.currentStep;
            this.completed = this.$wire.completedStep;
            this.saved = this.observed = this.state();
            this.replaceStepHistory();
            this.previewMedia = window.matchMedia('(min-width: 1024px)');
            this.previewResize = event => { this.previewDesktop = event.matches; };
            this.previewMedia.addEventListener('change', this.previewResize);
            this.interceptors = ['prepareReview', 'confirmSave', 'cancelConfirmation', 'cancelSubmission', 'saveDraft', 'saveAsNewDraft']
                .map(action => this.$wire.$interceptRequest(action, ({ onError }) => onError(({ response, preventDefault }) => {
                    if (response.status !== 419) preventDefault();
                })));
            if (this.draftEditor) {
                try {
                    this.recoveryTab = window.sessionStorage.getItem('zulors-campaign-tab') ?? mutationId();
                    window.sessionStorage.setItem('zulors-campaign-tab', this.recoveryTab);
                } catch {
                    this.recoveryTab = mutationId();
                }
                this.restoreRecovery();
                this.$nextTick(() => {
                    if (this.visibleStep <= 2) return;
                    this.focusStep();
                });
            }
        },

        destroy() {
            this.disposed = true;
            clearTimeout(this.saveTimer);
            this.previewMedia?.removeEventListener('change', this.previewResize);
            for (const file of Object.values(this.fallbackMedia)) URL.revokeObjectURL(file.url);
            this.interceptors.forEach(remove => remove());
        },

        get cacheKey() { return this.$root.dataset.draftRecoveryKey + ':' + this.recoveryTab; },

        async restoreRecovery() {
            try {
                let record = await draftCache(this.cacheKey);
                if (!record && this.$root.dataset.draftRecoveryKey) {
                    const candidates = await draftCache(null, undefined, this.$root.dataset.draftRecoveryKey);
                    record = candidates.sort((a, b) => b.timestamp - a.timestamp)[0];
                }
                if (this.disposed) return;
                this.cacheReady = true;
                if (!record?.state) { this.remember(); return; }
                const sameUpload = !record.upload || record.upload === this.$wire.directCreativeId;
                if (Date.now() - record.timestamp > 7 * 86400_000
                    || (!record.reselectFile && sameUpload && sameValue(record.state, this.saved))) {
                    this.writeRecovery(null, record.key);
                } else {
                    this.recovery = record;
                }
            } catch {
                this.storageUnavailable = true;
            }
        },

        writeRecovery(record, key = this.cacheKey) {
            if (!this.cacheReady || this.storageUnavailable) return;
            draftCache(key, record).catch(() => { this.storageUnavailable = true; });
        },

        remember() {
            if (!this.draftEditor || this.recovery || this.disposed) return;
            this.writeRecovery(this.dirty || this.uploadNeedsPage ? {
                key: this.cacheKey,
                state: this.state(),
                version: this.version,
                pending: this.pendingPatch,
                upload: this.$wire.directCreativeId ?? null,
                reselectFile: Object.values(this.fallbackUploading).some(Boolean),
                timestamp: Date.now(),
            } : null);
        },

        applyRecovery() {
            const record = this.recovery;
            if (!record) return;
            this.recovery = null;
            this.$wire.$set('campaignName', record.state.name, false);
            for (const [key, value] of Object.entries(record.state.form)) {
                this.$wire.$set('formData.' + key, value, false);
            }
            this.$wire.$set('targetTopicChips', record.state.topics, false);
            this.needsCreativeReselection = record.reselectFile || Boolean(record.upload && this.$wire.directCreativeId !== record.upload);
            this.activeStep = record.state.step;
            this.completed = record.state.completed;
            this.observed = this.state();
            this.replaceStepHistory();
            this.focusStep();
            const acknowledged = record.pending?.body.mutation
                && record.pending.body.mutation === this.$root.dataset.draftMutation;
            this.conflict = record.version !== this.version && !acknowledged;
            this.pendingPatch = this.conflict || acknowledged ? null : record.pending;
            this.saveFailed = this.conflict;
            this.saveMessage = this.conflict ? settings.messages.conflict : '';
            this.remember();
            if (record.key && record.key !== this.cacheKey) this.writeRecovery(null, record.key);
            this.scheduleSave();
        },

        discardRecovery() {
            this.writeRecovery(null, this.recovery?.key);
            this.recovery = null;
            this.remember();
        },

        async reloadLatest() {
            this.disposed = true;
            this.recovery = null;
            this.saved = this.state();
            try { if (this.cacheReady) await draftCache(this.cacheKey, null); } catch { /* Storage is optional. */ }
            this.$root.dataset.adDirty = 'false';
            window.location.reload();
        },

        onTransfer(transfer) {
            this.creativeTransfer = transfer;
            if (transfer.preview || transfer.status === 'ready') this.needsCreativeReselection = false;
            if (this.waitingForCreative && !['starting', 'removing'].includes(transfer.phase)) {
                this.waitingForCreative = false;
                if (this.visibleStep === 2 && !transfer.error) this.navigate('nextStep');
            }
            this.remember();
        },

        onFallbackFile({ field, file }) {
            const existing = this.fallbackMedia[field];
            if (existing) URL.revokeObjectURL(existing.url);
            if (file) {
                this.fallbackMedia[field] = { url: URL.createObjectURL(file), type: file.type.startsWith('video/') ? 'video' : 'image' };
                this.needsCreativeReselection = false;
            } else {
                delete this.fallbackMedia[field];
            }
        },

        onFallbackProgress({ field, uploading }) {
            this.fallbackUploading[field] = uploading;
            if (!this.uploadNeedsPage && this.saveMessage === settings.messages.waitForUpload) {
                this.saveFailed = false;
                this.saveMessage = '';
                this.scheduleSave();
            }
            this.remember();
        },

        waitingForCreative: false,

        state() {
            return JSON.parse(JSON.stringify({
                name: this.$wire.campaignName,
                form: this.$wire.formData,
                topics: this.$wire.targetTopicChips ?? [],
                step: this.activeStep,
                completed: this.completed,
            }));
        },

        snapshot() { return JSON.stringify(this.state()); },

        get legacyMediaChanged() {
            return Boolean(this.$wire.creative || this.$wire.reelsCreative || this.$wire.removeMain || this.$wire.removeReels);
        },

        get dirty() {
            return Boolean(this.saved && (!sameValue(this.state(), this.saved) || this.legacyMediaChanged));
        },

        markDirty() {
            this.inputRevision++;
            const invalid = this.$root.querySelector?.('[data-ad-client-invalid]');
            if (invalid) {
                if (invalid.dataset.adClientInvalid === '') invalid.removeAttribute('aria-invalid');
                else invalid.setAttribute('aria-invalid', invalid.dataset.adClientInvalid);
                invalid.removeAttribute('data-ad-client-invalid');
            }
            this.clientError = '';
            this.invalidField = '';
        },

        setSource(source) {
            if (this.$wire.formData.source_type === source) return;
            this.$wire.$set('formData.source_type', source, false);
            this.$wire.$set('formData.source_post_id', null, false);
            this.$wire.$set('formData.media_presentation', null, false);
            this.setCta(source === 'post' ? 'NO_BUTTON' : 'SEND_MESSAGE');
            if (source === 'post' && this.$wire.formData.destination_type === 'internal_post') {
                this.$wire.$set('formData.destination_type', 'external_url', false);
            }
        },

        setMediaType(type) {
            if (this.$wire.formData.media_type === type) return;
            this.$wire.$set('formData.media_type', type, false);
            this.$wire.$set('formData.media_presentation', null, false);
            this.markDirty();
        },

        setCta(value) {
            this.$wire.$set('formData.cta_type', value, false);
            this.$wire.$set('formData.cta_text', settings.ctas[value] ?? '', false);
            if (value === 'NO_BUTTON') this.$wire.$set('formData.target_url', null, false);
            this.markDirty();
        },

        setDestination(value) {
            this.$wire.$set('formData.destination_type', value, false);
            if (value === 'zulors_message') {
                this.$wire.$set('formData.target_url', null, false);
                this.setCta('SEND_MESSAGE');
            }
        },

        setCrop(x, y, approved = false) {
            this.$wire.$set('formData.media_presentation', { reels: { x, y, approved } }, false);
            this.markDirty();
        },

        observeChanges() {
            if (!this.observed) return;
            const state = this.state();
            if (!sameValue(state.form, this.observed.form) || !sameValue(state.topics, this.observed.topics)) {
                const edited = Object.entries(settings.steps).find(([, fields]) =>
                    fields.some(field => !sameValue(state.form[field], this.observed.form[field])));
                if (edited) this.completed = Math.min(this.completed, Number(edited[0]) - 1);
                if (!sameValue(state.topics, this.observed.topics)) this.completed = Math.min(this.completed, 3);
            }
            this.observed = this.state();
            this.remember();
            this.scheduleSave();
        },

        missingField(step) {
            const form = this.$wire.formData;
            const missing = value => String(value ?? '').trim() === '';
            const creative = form.source_type === 'creative';
            if (step === 1) {
                if (creative && (missing(form.title) || form.title.length > settings.limits.title)) return 'title';
                if (!form.placement_flags?.length) return 'placement_flags';
            }
            if (step === 2) {
                if (!creative) return form.source_post_id && !this.$root.querySelector('[data-ad-removing-post="true"]') ? '' : 'source_post_id';
                const upload = this.creativeTransfer;
                const selected = upload.id && upload.type === form.media_type && ['uploading', 'processing', 'ready'].includes(upload.status);
                const local = this.fallbackMedia.creative?.type === form.media_type;
                const savedType = this.$root.querySelector('[data-ad-step="2"]').dataset.savedCreative;
                if (upload.error === 'conflict' || (!selected && !local && !this.$wire.creative && (savedType !== form.media_type || this.$wire.removeMain))) return 'creative';
            }
            if (step === 3) {
                if (creative && (missing(form.content) || form.content.length > settings.limits.content)) return 'content';
                if (form.cta_type === 'NO_BUTTON') return '';
                if (missing(form.cta_text) || form.cta_text.length > settings.limits.cta) return 'cta_text';
                const type = form.destination_type;
                const derived = ['profile', 'zulors_message'].includes(type) || (type === 'internal_post' && !creative && form.source_post_id)
                    || (['phone', 'whatsapp'].includes(type) && hasPhone);
                if (!derived && missing(form.target_url)) return 'target_url';
                if (!derived && !this.validDestination(form.target_url)) return 'invalid_url';
            }
            if (step === 4) {
                const inRange = (value, min, max) => !missing(value) && Number(value) >= min && Number(value) <= max;
                if (settings.fixedBudget) {
                    if (!inRange(form.daily_budget, ...settings.limits.daily) || !/^\d+(?:\.\d{1,2})?$/.test(String(form.daily_budget))) return 'daily_budget';
                    if (!inRange(form.duration_days, 1, settings.limits.days) || !Number.isInteger(Number(form.duration_days))) return 'duration_days';
                    return '';
                }
                if (!inRange(form.total_budget, ...settings.limits.budget)) return missing(form.total_budget) ? 'total_budget' : 'invalid_budget';
                if (!inRange(form.price_per_view, ...settings.limits.bid)) return missing(form.price_per_view) ? 'price_per_view' : 'invalid_bid';
            }
            if (step === 5) {
                if (settings.fixedBudget && settings.newCampaign && form.schedule_mode === 'scheduled') {
                    if (!form.start_date) return 'start_date';
                    if (!form.start_time) return 'start_time';
                    if (new Date(form.start_date + 'T' + form.start_time + ':00+06:00') <= new Date()) return 'past_start';
                }
                if (form.end_at && form.start_at && form.end_at < form.start_at) return 'end_at';
                if (form.frequency_cap && (!Number.isInteger(Number(form.frequency_cap)) || Number(form.frequency_cap) < 1 || Number(form.frequency_cap) > 100)) return 'frequency_cap';
            }
            return '';
        },

        validDestination(value) {
            const input = value.trim();
            try {
                const url = new URL(input.startsWith('/') ? input : (/^[a-z][a-z\d+.-]*:/i.test(input) ? input : 'https://' + input), window.location.origin);
                return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password && input.length <= settings.limits.url && !/\s/.test(input);
            } catch {
                return false;
            }
        },

        replaceStepHistory() {
            if (this.$root.dataset.campaignId && window.history) window.history.replaceState({
                ...window.history.state,
                campaignId: this.$root.dataset.campaignId,
                campaignStep: this.activeStep,
            }, '');
        },

        restoreStep(event) {
            if (event.state?.campaignId === this.$root.dataset.campaignId) {
                this.navigate('editStep', Math.min(event.state.campaignStep, this.maxStep), false);
            }
        },

        navigate(action, step = null, history = true) {
            if (this.creativeTransfer.published || this.pendingAction === 'confirmSave') return;
            this.observeChanges();
            const origin = this.visibleStep;
            this.waitingForCreative = false;
            if (action === 'nextStep') {
                if (origin >= 6) return;
                if (origin === 2 && this.$wire.formData.source_type === 'creative'
                    && (['starting', 'removing'].includes(this.creativeTransfer.phase)
                        || (this.$root.querySelector('[data-ad-direct-file]') && !this.creativeTransfer.initialized))) {
                    this.waitingForCreative = true;
                    return;
                }
                const field = this.missingField(origin);
                if (field) {
                    this.clientError = errors[field];
                    this.invalidField = ({ invalid_url: 'target_url', invalid_budget: 'total_budget', invalid_bid: 'price_per_view', past_start: 'start_date' })[field] ?? field;
                    this.focusStep(true, this.invalidField);
                    return;
                }
                this.completed = Math.max(this.completed, origin);
                step = origin + 1;
            }
            if (!step || step < 1 || step > this.maxStep || step === origin) return;
            this.markDirty();
            this.reviewSnapshot = null;
            this.activeStep = step;
            if (history && window.history && this.$root.dataset.campaignId) window.history.pushState({
                ...window.history.state,
                campaignId: this.$root.dataset.campaignId,
                campaignStep: step,
            }, '');
            this.focusStep();
            this.observeChanges();
        },

        locateValidation() {
            const target = Math.min(6, Math.max(1, this.$wire.currentStep));
            this.activeStep = target;
            this.completed = Math.min(this.completed, target - 1);
            this.replaceStepHistory();
            this.focusStep(true);
            this.observeChanges();
        },

        scheduleSave() {
            if (!this.draftEditor || this.disposed || this.saveRequest || this.pendingAction || this.saveFailed || this.recovery || this.reviewReady
                || this.creativeTransfer.submitted || this.creativeTransfer.published) return;
            clearTimeout(this.saveTimer);
            if (this.dirty) this.saveTimer = setTimeout(() => this.saveDraft(), SAVE_DELAY);
        },

        draftPatch(state) {
            const firstWrite = !this.lastSaved;
            const form = Object.fromEntries(Object.entries(state.form)
                .filter(([key, value]) => firstWrite || !sameValue(value, this.saved.form[key])));
            const body = {
                version: this.version,
                mutation: mutationId(),
                step: state.step,
                completed: state.completed,
                form,
            };
            if (firstWrite || state.name !== this.saved.name) body.name = state.name;
            if (firstWrite || !sameValue(state.topics, this.saved.topics)) body.topics = state.topics;
            return { body, state };
        },

        async sendPatch(patch) {
            const controller = new AbortController();
            const deadline = setTimeout(() => controller.abort(), 15000);
            try {
                const response = await fetch(this.$root.dataset.draftSaveUrl, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    signal: controller.signal,
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify(patch.body),
                });
                const result = await response.json().catch(() => ({}));
                if (!response.ok || !result.version) {
                    throw Object.assign(new Error(result.message ?? 'save'), {
                        status: response.status,
                        conflict: result.code === 'draft_conflict',
                    });
                }
                return result;
            } finally {
                clearTimeout(deadline);
            }
        },

        saveDraft() {
            clearTimeout(this.saveTimer);
            if (this.saveRequest) return this.saveRequest;
            if (!this.draftEditor || this.recovery || this.conflict || !this.dirty) return Promise.resolve(!this.dirty);
            if (this.creativeTransfer.submitted || this.creativeTransfer.published) return Promise.resolve(false);
            this.saveFailed = false;
            this.saveRequest = this.writeDraft().finally(() => {
                this.saveRequest = null;
                this.remember();
                this.scheduleSave();
            });
            return this.saveRequest;
        },

        async writeDraft() {
            const state = this.state();
            const media = !this.pendingPatch && this.legacyMediaChanged;
            try {
                if (media) {
                    const saved = await this.$wire.$call('saveDraft', state.step, state.completed, this.version);
                    if (saved !== true) throw new Error('save');
                    this.version = this.$wire.savedVersion;
                    this.lastSaved = new Date().toISOString();
                    this.saved = state;
                } else {
                    const patch = this.pendingPatch ?? this.draftPatch(state);
                    this.pendingPatch = patch;
                    this.remember();
                    const result = await this.sendPatch(patch);
                    this.version = result.version;
                    this.lastSaved = result.saved_at;
                    this.saved = patch.state;
                    this.pendingPatch = null;
                }
                this.saveFailed = false;
                this.saveAttempts = 0;
                window.dispatchEvent(new CustomEvent('ad-builder-saved'));
                return true;
            } catch (error) {
                const status = error.status ?? 0;
                this.conflict = Boolean(error.conflict) || status === 409;
                this.saveFailed = true;
                this.saveMessage = this.conflict ? settings.messages.conflict
                    : !navigator.onLine ? settings.messages.offline
                    : [401, 419].includes(status) ? settings.messages.session
                    : settings.messages.failed;
                if (!RETRYABLE_STATUS.includes(status)) this.pendingPatch = null;
                if (navigator.onLine && RETRYABLE_STATUS.includes(status) && this.saveAttempts < 2) {
                    this.saveTimer = setTimeout(() => this.saveDraft(), 1000 * (2 ** this.saveAttempts++));
                }
                return false;
            }
        },

        async flushDraft() {
            if (!this.draftEditor) return true;
            if (this.uploadNeedsPage) {
                this.saveFailed = true;
                this.saveMessage = settings.messages.waitForUpload;
                return false;
            }
            if (this.saveRequest && !await this.saveRequest) return false;
            while (this.dirty) {
                if (!await this.saveDraft()) return false;
            }
            return !this.conflict && !this.recovery;
        },

        async act(action, step = null) {
            if (action === 'editStep' || action === 'nextStep') {
                this.navigate(action, step);
                return;
            }
            if (action === 'saveDraft') return this.saveDraft();
            if (this.pendingAction || this.creativeTransfer.published) return;

            this.actionFailed = false;
            this.pendingAction = action;
            const busyTimer = setTimeout(() => { this.slowAction = true; }, 150);
            try {
                if (action === 'saveAndExit') {
                    if (await this.flushDraft()) window.location.assign(this.$root.dataset.draftExitUrl);
                } else if (action === 'requestConfirmation') {
                    if (await this.flushDraft() && this.visibleStep === 6) {
                        const revision = this.inputRevision;
                        await this.$wire.$call('prepareReview', this.draftEditor ? this.version : null);
                        if (this.$wire.confirming && this.visibleStep === 6 && this.inputRevision === revision) this.reviewSnapshot = this.snapshot();
                    }
                } else {
                    if (action === 'cancelConfirmation') this.reviewSnapshot = null;
                    if (action === 'confirmSave' && !this.reviewReady) {
                        await this.$wire.$call('cancelConfirmation');
                        return;
                    }
                    if (action === 'saveAsNewDraft') {
                        const url = await this.$wire.$call(action, this.activeStep, this.completed);
                        if (typeof url === 'string') {
                            this.disposed = true;
                            try { if (this.cacheReady) await draftCache(this.cacheKey, null); } catch { /* Storage is optional. */ }
                            this.$root.dataset.adDirty = 'false';
                            window.location.assign(url);
                        }
                    } else {
                        await this.$wire.$call(action);
                    }
                    if (action === 'cancelSubmission') this.version = this.$wire.savedVersion;
                }
            } catch {
                this.actionFailed = true;
                this.focusStep(true);
            } finally {
                clearTimeout(busyTimer);
                this.slowAction = false;
                this.pendingAction = '';
                this.observeChanges();
            }
        },

        reviewSummary(step) {
            const form = this.$wire.formData;
            switch (step) {
                case 1: return [settings.objectives[form.objective], ...form.placement_flags.map(item => settings.placements[item])].filter(Boolean).join(' · ');
                case 2: return form.source_type === 'post' ? this.$root.querySelector('[data-ad-selected-post] strong')?.textContent ?? settings.messages.boostPost
                    : form.media_type === 'video' ? settings.messages.oneVideo : settings.messages.oneImage;
                case 3: return form.cta_type === 'NO_BUTTON' ? settings.ctas.NO_BUTTON : form.cta_text;
                case 4: return [settings.categories?.[form.target_category], ...(this.$wire.targetTopicChips ?? [])].filter(Boolean).join(', ') || settings.messages.broadAudience;
                case 5: return form.frequency_cap ? settings.messages.frequency.replace('__COUNT__', form.frequency_cap) : settings.messages.defaultFrequency;
                default: return '';
            }
        },

        formatBudget(value) {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: settings.currency }).format(Number(value));
        },

        livePreview() {
            const element = this.$root.querySelector('zulors-ad-preview');
            if (!element) return;
            const base = JSON.parse(element.dataset.preview);
            const form = this.$wire.formData;
            const creative = form.source_type === 'creative';
            const sourceMatches = creative === (base.message_card_source === 'ad')
                && (creative || Number(form.source_post_id) === Number(base.source_post_id));
            const upload = this.creativeTransfer;
            const fallback = this.fallbackMedia.creative;
            const localUrl = creative && (upload.previewType === form.media_type ? upload.preview
                : fallback?.type === form.media_type ? fallback.url : null);
            const reelsUrl = this.fallbackMedia.reelsCreative?.url;
            const useAsset = sourceMatches && (!creative || (base.media_type === form.media_type && !this.$wire.removeMain));
            const noButton = form.cta_type === 'NO_BUTTON';
            const derived = ['profile', 'zulors_message'].includes(form.destination_type)
                || (['phone', 'whatsapp'].includes(form.destination_type) && hasPhone)
                || (form.destination_type === 'internal_post' && Boolean(form.source_post_id));
            const target = derived ? (form.destination_type === base.destination_type ? base.target_url : null) : form.target_url;
            const title = creative ? form.title ?? '' : sourceMatches ? base.title : '';
            const content = creative ? form.content ?? '' : sourceMatches ? base.source_content : '';
            const preview = {
                ...base,
                placements: form.placement_flags ?? [],
                title,
                content,
                headline: form.headline || title,
                primary_text: form.primary_text || content,
                cta_text: form.cta_text,
                cta_type: form.cta_type,
                cta_icon: settings.destinationIcons[form.destination_type],
                cta_enabled: !noButton && (derived || Boolean(target)),
                native_message: !noButton && form.destination_type === 'zulors_message',
                target_url: target,
                message_greeting: form.message_greeting,
                message_card_source: creative ? 'ad' : 'post',
                media_type: localUrl ? form.media_type : useAsset ? base.media_type : 'text',
                media_url: localUrl || (useAsset ? base.media_url : null),
                thumbnail_url: localUrl || !useAsset ? null : base.thumbnail_url,
                media_items: !localUrl && useAsset ? base.media_items : [],
                reels_media_type: reelsUrl ? 'video' : localUrl ? form.media_type : useAsset ? base.reels_media_type : 'text',
                reels_media_url: reelsUrl || localUrl || (useAsset ? base.reels_media_url : null),
                reels_thumbnail_url: reelsUrl || localUrl || !useAsset ? null : base.reels_thumbnail_url,
                media_presentation: form.media_presentation,
            };
            if (!sameValue(this.previewAsset, preview)) this.previewAsset = preview;
            element.liveData = preview;
        },

        focusStep(errors = false, field = '') {
            this.$nextTick(() => requestAnimationFrame(() => {
                const section = this.$root.querySelector(`[data-ad-step="${this.visibleStep}"]`);
                const fieldTarget = field && section?.querySelector(
                    `[name="formData.${field}"], #ad-file-${field}, ${field === 'source_post_id' ? '[data-ad-post-trigger]' : '#ad-picker-' + field}`
                );
                const summary = [...this.$root.querySelectorAll('.ad-error-summary, .ad-notice.ad-error')]
                    .find(element => element.getClientRects().length);
                const target = errors
                    ? fieldTarget || section?.querySelector('[aria-invalid=true]') || summary || section?.querySelector('h2, h3')
                    : section?.querySelector('h2, h3');
                if (!target) return;
                if (fieldTarget) {
                    if (!target.hasAttribute('data-ad-client-invalid')) target.dataset.adClientInvalid = target.getAttribute('aria-invalid') ?? '';
                    target.setAttribute('aria-invalid', 'true');
                }
                target.focus({ preventScroll: true });
                const box = target.getBoundingClientRect();
                const header = [...document.querySelectorAll('.business-mobile-topbar, body > main > header')]
                    .find(element => element.getClientRects().length);
                if (box.top < Math.max(80, header?.getBoundingClientRect().bottom ?? 0) + 12 || box.bottom > window.innerHeight - 90) {
                    target.scrollIntoView({ block: 'start',
                        behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'auto' });
                }
            }));
        },
    }));
});

window.addEventListener('alpine:init', () => {
    Alpine.data('adInterestSearch', (catalog, limit, aliases) => ({
        catalog, limit,
        query: '',
        open: false,
        active: -1,
        get selected() { return this.$wire.targetTopicChips ?? []; },
        get showResults() { return this.open && this.query.trim() !== '' && this.selected.length < this.limit; },
        get results() {
            const query = this.query.trim().normalize('NFC').toLowerCase();
            const exact = Object.hasOwn(aliases, query) ? aliases[query] : query;
            const rank = ([key, labels]) => key === exact || labels[1].normalize('NFC') === query
                ? 2 : (labels[0].toLowerCase().startsWith(query) ? 1 : 0);
            return Object.entries(this.catalog)
                .filter(([key, labels]) => !this.selected.includes(key)
                    && (key === exact || labels.join(' ').normalize('NFC').toLowerCase().includes(query)))
                .sort((left, right) => rank(right) - rank(left))
                .slice(0, 6);
        },
        move(direction) {
            this.open = true;
            const count = this.results.length;
            if (this.showResults && count) this.active = (Math.max(this.active, direction === 1 ? -1 : 0) + direction + count) % count;
        },
        choose(key) {
            if (!key || this.selected.includes(key) || this.selected.length >= this.limit) return;
            this.$wire.$set('targetTopicChips', [...this.selected, key], false);
            this.query = '';
            this.active = -1;
            this.$refs.interestSearch?.focus();
        },
        remove(key) {
            this.$wire.$set('targetTopicChips', this.selected.filter(topic => topic !== key), false);
        },
    }));

    Alpine.data('adBudgetSummary', (rate, needsFunding) => ({
        needsFunding,
        summary: {},
        init() {
            const read = () => { this.summary = { ...this.$el.dataset }; };
            read();
            this.observer = new MutationObserver(read);
            this.observer.observe(this.$el, { attributes: true, attributeFilter: ['data-budget-balance', 'data-budget-usd', 'data-budget-history'] });
        },
        destroy() { this.observer.disconnect(); },
        get balance() { return Math.round(Number(this.summary.budgetBalance) * 100); },
        get usd() { return this.summary.budgetUsd === 'true'; },
        get history() { return JSON.parse(this.summary.budgetHistory || 'null'); },
        get daily() { return Math.round(Math.max(0, Number(this.$wire.formData.daily_budget) || 0) * 100); },
        get days() {
            const days = Number(this.$wire.formData.duration_days);
            return Number.isInteger(days) && days > 0 ? days : 0;
        },
        get total() { return this.daily * this.days; },
        get capacity() { return Math.floor(this.daily / rate); },
        get estimateAvailable() {
            return Boolean(this.history && this.capacity && !this.$wire.formData.target_category && !this.$wire.targetTopicChips?.length);
        },
        get estimate() {
            if (!this.estimateAvailable) return 'Limited history';
            return this.history.map(value => this.number(Math.min(this.capacity, value))).join('–');
        },
        get placements() {
            const labels = { feed: 'Feed', reels: 'Reels', sidebar: 'Sidebar' };
            return (this.$wire.formData.placement_flags ?? []).map(placement => labels[placement]).filter(Boolean).join(', ') || '—';
        },
        number(value) { return new Intl.NumberFormat().format(value); },
        money(cents) { return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(cents / 100); },
    }));
});
