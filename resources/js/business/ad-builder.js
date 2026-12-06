function mutationId() {
    return globalThis.crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, digit =>
        (Number(digit) ^ (globalThis.crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16));
}

function sameValue(a, b) {
    return JSON.stringify(a) === JSON.stringify(b);
}

window.addEventListener('alpine:init', () => {
    Alpine.data('adBuilder', (stepLabel, errors, hasPhone, settings) => ({
        stepLabel,
        activeStep: 1,
        completed: 0,
        saved: null,
        observed: null,
        version: null,
        saveRequest: null,
        pendingSave: null,
        autosaveTimer: null,
        autosaveEnabled: false,
        recoveryKey: null,
        recoveryOwner: null,
        offline: globalThis.navigator?.onLine === false,
        returningToReview: false,
        editUrl: null,
        steppingBack: false,
        saveFailed: false,
        saveMessage: '',
        saveFailureStatus: null,
        conflict: false,
        lastSaved: null,
        draftEditor: false,
        pendingAction: '',
        slowAction: false,
        allowSubmissionRedirect: false,
        actionFailed: false,
        clientError: '',
        invalidField: '',
        inputRevision: 0,
        userChanged: false,
        reviewSnapshot: null,
        previewDesktop: window.matchMedia('(min-width: 1024px)').matches,
        previewMedia: null,
        previewResize: null,
        creativeTransfer: {},
        campaignRows: null,
        fallbackMedia: {},
        fallbackUploading: {},
        fallbackFailed: {},
        previewAsset: null,
        interceptors: [],

        get visibleStep() { return this.activeStep; },
        get uploadNeedsPage() { return Object.values(this.fallbackUploading).some(Boolean) || this.creativeTransfer.phase === 'starting'; },
        get reelsMediaUrl() { return this.previewAsset?.reels_media_type === 'video' ? this.previewAsset.reels_media_url : null; },
        get campaignItems() {
            if (this.campaignRows === null) return null;
            const form = this.$wire.formData;
            if (!form || form.product_mode) return [];
            return this.campaignRows.filter(row => form.source_type === 'creative' || row.reelsOnly);
        },
        placementReady(placement) {
            const form = this.$wire.formData;
            if (!form) return false;
            if (form.product_mode) return placement === 'feed' && Boolean(form.product_id);
            if (placement === 'reels') return Boolean(this.reelsMediaUrl && !this.campaignReelsPending
                && (!this.reelsNeedsCrop || this.reelsFramingApproved));
            if (form.source_type === 'post') return Boolean(form.source_post_id);
            if (this.campaignItems !== null) {
                return this.campaignItems.some(row => !row.reelsOnly && row.status === 'ready'
                    && (row.placements ?? ['feed', 'sidebar']).includes(placement));
            }
            return Boolean(this.previewAsset?.media_url);
        },
        addReadyPlacements() {
            const current = this.$wire.formData.placement_flags ?? [];
            const ready = ['feed', 'reels', 'sidebar'].filter(placement => this.placementReady(placement));
            this.$wire.$set('formData.placement_flags', [...new Set([...current, ...ready])], false);
            this.markDirty();
        },
        get campaignReels() {
            const form = this.$wire.formData;
            if (!form) return null;
            const selected = this.$wire.creativeList?.reels_id;
            if (selected) {
                const row = this.campaignItems?.find(item => item.id === selected);
                if (row || form.source_type !== 'post') return row;
            }
            if (form.source_type === 'creative') {
                return this.campaignItems?.find(row => !row.reelsOnly && row.status === 'ready' && row.asset?.type === 'video');
            }
        },
        get campaignReelsPending() { return Boolean(this.campaignReels && this.campaignReels.status !== 'ready'); },
        get reelsEnabled() { return this.$wire.formData?.placement_flags?.includes('reels') ?? false; },
        get reelsNeedsCrop() {
            if (!this.reelsMediaUrl || this.campaignReelsPending) return false;
            const metadata = this.previewAsset?.reels_metadata;
            const size = metadata?.display_dimensions ?? metadata?.dimensions;
            return !(size?.height > 0 && Math.abs(size.width / size.height - 9 / 16) < 0.035);
        },
        get reelsFramingRequired() { return this.reelsEnabled && this.reelsNeedsCrop; },
        get reelsFramingApproved() {
            const crop = this.$wire.formData?.media_presentation?.reels;
            return Boolean(crop?.approved && (crop.asset ?? null) === (this.previewAsset?.reels_framing_key ?? null));
        },
        get unfinishedCreatives() {
            return (this.campaignItems ?? []).filter(row => row.status !== 'ready'
                && (!row.reelsOnly || (this.reelsEnabled && row.id === this.campaignReels?.id)));
        },
        get campaignReviewIssue() {
            if (this.unfinishedCreatives.length || this.campaignReelsPending
                || ['uploading', 'processing'].includes(this.creativeTransfer.status)) return settings.messages.creativesPending;
            if (this.reelsEnabled && !this.reelsMediaUrl) return settings.messages.reelsRequired;
            if (this.reelsFramingRequired && !this.reelsFramingApproved) return settings.messages.reelsFramingRequired;
            return '';
        },
        get reviewReady() { return this.reviewSnapshot !== null && this.reviewSnapshot === this.snapshot(); },
        get maxStep() { return Math.min(6, Math.max(this.activeStep, this.completed + 1)); },
        get saving() { return Boolean(this.saveRequest); },
        get saveStatus() {
            if (this.offline && this.dirty) return settings.messages.offline;
            if (this.saveFailed) return this.saveMessage;
            if (this.saving) return settings.messages.saving;
            if (this.dirty || this.uploadNeedsPage) return settings.messages.unsaved;
            return this.lastSaved
                ? settings.messages.saved.replace('__TIME__', new Intl.DateTimeFormat(undefined, { timeStyle: 'short' }).format(new Date(this.lastSaved)))
                : '';
        },

        init() {
            this.draftEditor = this.$root.hasAttribute('data-draft-editor');
            this.version = this.$wire.savedVersion;
            this.activeStep = this.$wire.currentStep;
            this.completed = this.$wire.completedStep;
            this.saved = this.state();
            this.autosaveEnabled = Boolean(this.$root.dataset.draftRecovery);
            this.recoveryKey = this.$root.dataset.draftRecovery || null;
            if (this.recoveryKey) this.restoreRecovery();
            this.observeChanges();
            this.$watch?.('$wire.formData', () => this.observeChanges());
            this.$watch?.('$wire.targetTopicChips', () => this.observeChanges());
            this.lastSaved = this.$root.dataset.savedAt || null;
            this.replaceStepHistory();
            this.previewMedia = window.matchMedia('(min-width: 1024px)');
            this.previewResize = event => { this.previewDesktop = event.matches; };
            this.previewMedia.addEventListener('change', this.previewResize);
            this.interceptors = ['prepareReview', 'confirmSave', 'cancelConfirmation', 'cancelSubmission', 'saveManualDraft', 'saveAsNewDraft']
                .map(action => this.$wire.$interceptRequest(action, ({ onError }) => onError(({ response, preventDefault }) => {
                    if (action === 'saveManualDraft') this.saveFailureStatus = response?.status;
                    preventDefault();
                })));
            if (this.draftEditor) {
                this.$nextTick(() => {
                    this.queueAutosave();
                    if (this.visibleStep <= 2) return;
                    this.focusStep();
                });
            }
        },

        destroy() {
            clearTimeout(this.autosaveTimer);
            this.autosaveEnabled = false;
            this.previewMedia?.removeEventListener('change', this.previewResize);
            for (const file of Object.values(this.fallbackMedia)) URL.revokeObjectURL(file.url);
            this.interceptors.forEach(remove => remove());
        },

        reloadLatest() {
            this.clearRecovery();
            this.$root.dataset.adDirty = 'false';
            window.location.reload();
        },

        onTransfer(transfer) {
            this.creativeTransfer = transfer;
            this.queueAutosave();
        },

        restoreRecovery() {
            try {
                const recovery = JSON.parse(window.localStorage.getItem(this.recoveryKey) || 'null');
                if (!recovery?.state || !recovery.savedAt || Date.now() - recovery.savedAt > 7 * 86_400_000) return;
                const { state } = recovery;
                this.recoveryOwner = recovery.owner;
                if (sameValue(state, this.saved)) {
                    this.clearRecovery();
                    return;
                }
                this.conflict = recovery.version !== this.version;
                this.userChanged = true;
                this.$wire.$set('campaignName', state.name, false);
                this.$wire.$set('formData', state.form, false);
                this.$wire.$set('targetTopicChips', state.topics, false);
                this.$wire.$set('directCreativeId', state.upload ?? null, false);
                this.completed = Math.min(5, state.completed);
                this.activeStep = Math.min(6, state.step, this.completed + 1);
                this.saveFailed = this.conflict;
                if (this.conflict) this.saveMessage = settings.messages.conflict;
            } catch {
                // Browser storage is optional and can be unavailable in a WebView.
            }
        },

        clearRecovery() {
            if (!this.recoveryKey) return;
            try {
                const record = JSON.parse(window.localStorage.getItem(this.recoveryKey) || 'null');
                if (record?.owner && record.owner !== this.recoveryOwner) return;
                window.localStorage.removeItem(this.recoveryKey);
            } catch { /* storage unavailable */ }
        },

        queueAutosave() {
            if (!this.$root || !this.autosaveEnabled || !this.userChanged || !this.dirty
                || this.creativeTransfer.submitted || this.creativeTransfer.published) return;
            const locator = this.$root.dataset.draftStartUrl;
            if (locator && window.history && window.location.href !== locator && !this.editUrl) {
                window.history.replaceState(window.history.state, '', locator);
            }
            try {
                window.localStorage.setItem(this.recoveryKey, JSON.stringify({
                    version: this.version, state: this.state(), savedAt: Date.now(),
                    owner: this.recoveryOwner ??= mutationId(),
                }));
            } catch { /* storage unavailable */ }
            if (this.offline || this.saving || this.conflict || this.saveFailed || this.pendingAction || this.reviewReady || this.uploadNeedsPage) return;
            clearTimeout(this.autosaveTimer);
            this.autosaveTimer = setTimeout(() => {
                if (!this.offline && !this.pendingAction && !this.reviewReady && this.dirty && !this.uploadNeedsPage) void this.saveDraft();
            }, 750);
        },

        onFallbackFile({ field, file }) {
            const existing = this.fallbackMedia[field];
            if (existing) URL.revokeObjectURL(existing.url);
            if (file) {
                this.fallbackMedia[field] = { url: URL.createObjectURL(file), type: file.type.startsWith('video/') ? 'video' : 'image' };
            } else {
                delete this.fallbackMedia[field];
            }
        },

        onFallbackProgress({ field, uploading, failed = false }) {
            this.fallbackUploading[field] = uploading;
            this.fallbackFailed[field] = failed;
            this.queueAutosave();
        },

        onCampaignCreatives({ manifest, rows, initializing }) {
            const previousReels = this.campaignReels;
            const previousId = this.$wire.creativeList?.reels_id;
            this.campaignRows = rows;
            if (!sameValue(this.$wire.creativeList, manifest)) this.$wire.$set('creativeList', manifest, false);
            if (initializing) {
                if (this.saved) this.saved.creatives = manifest;
                return;
            }
            if (previousId !== manifest.reels_id || previousReels?.selectedUpload !== this.campaignReels?.selectedUpload
                || (previousReels?.status === 'ready' && this.campaignReels?.status !== 'ready')) {
                this.$wire.$set('formData.media_presentation', null, false);
            }
        },

        state() {
            return JSON.parse(JSON.stringify({
                name: this.$wire.campaignName,
                form: this.$wire.formData,
                topics: this.$wire.targetTopicChips ?? [],
                upload: this.$wire.directCreativeId ?? null,
                ...(this.$wire.creativeList != null ? { creatives: this.$wire.creativeList } : {}),
                step: this.activeStep,
                completed: this.completed,
            }));
        },

        snapshot() { return JSON.stringify(this.state()); },

        get legacyMediaChanged() {
            return Boolean(this.$wire.creative || this.$wire.reelsCreative || this.$wire.removeMain || this.$wire.removeReels);
        },

        get dirty() {
            if (!this.saved) return false;
            const state = this.state();
            return Boolean(state.form && (!sameValue(state, this.saved) || this.legacyMediaChanged));
        },

        markDirty() {
            this.userChanged = true;
            this.inputRevision++;
            const invalid = this.$root?.querySelector?.('[data-ad-client-invalid]');
            if (invalid) {
                if (invalid.dataset.adClientInvalid === '') invalid.removeAttribute('aria-invalid');
                else invalid.setAttribute('aria-invalid', invalid.dataset.adClientInvalid);
                invalid.removeAttribute('data-ad-client-invalid');
            }
            this.clientError = '';
            this.invalidField = '';
            this.$nextTick(() => this.queueAutosave());
        },

        setSource(source) {
            const product = source === 'product';
            if (product) source = 'creative';
            const previousProduct = this.$wire.formData.product_mode;
            if (this.$wire.formData.source_type === source && Boolean(previousProduct) === product) return;
            this.$wire.$set('formData.source_type', source, false);
            this.$wire.$set('formData.product_mode', product, false);
            this.$wire.$set('formData.product_id', null, false);
            if (product) this.$wire.$set('formData.placement_flags', ['feed'], false);
            if (previousProduct && !product) this.setDestination('external_url');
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
            const asset = this.previewAsset?.reels_framing_key ?? null;
            this.$wire.$set('formData.media_presentation', { reels: { x, y, approved, asset } }, false);
            this.markDirty();
        },

        turnOffReels() {
            const placements = this.$wire.formData.placement_flags.filter(placement => placement !== 'reels');
            if (!placements.length) return;
            this.$wire.$set('formData.placement_flags', placements, false);
            this.markDirty();
        },

        observeChanges() {
            const form = this.$wire.formData;
            if (!form || !this.$root) return;
            const state = JSON.parse(JSON.stringify({ form, topics: this.$wire.targetTopicChips ?? [] }));
            if (!state.form) return;
            if (this.observed?.form) {
                if (sameValue(state.form, this.observed.form) && sameValue(state.topics, this.observed.topics)) return;
                const edited = Object.entries(settings.steps).find(([, fields]) =>
                    fields.some(field => !sameValue(state.form[field], this.observed.form[field])));
                if (edited) this.completed = Math.min(this.completed, Number(edited[0]) - 1);
                if (!sameValue(state.topics, this.observed.topics)) this.completed = Math.min(this.completed, 3);
            }
            this.observed = state;
        },

        missingField(step) {
            const form = this.$wire.formData;
            const missing = value => String(value ?? '').trim() === '';
            const creative = form.source_type === 'creative';
            if (step === 1 && settings.steps?.[1]?.includes('title')) {
                if (creative && (missing(form.title) || form.title.length > settings.limits.title)) return 'title';
                if (!form.placement_flags?.length) return 'placement_flags';
            }
            if (step === 2) {
                if (form.product_mode) return form.product_id ? '' : 'product_id';
                if (!creative) return form.source_post_id && !this.$root.querySelector('[data-ad-removing-post="true"]') ? '' : 'source_post_id';
                if (this.campaignItems !== null) return this.campaignItems.some(row => !row.reelsOnly && row.valid) ? '' : 'creative';
                const upload = this.creativeTransfer;
                const selected = upload.id && upload.type === form.media_type && ['uploading', 'processing', 'ready'].includes(upload.status);
                const local = upload.previewType === form.media_type && Boolean(upload.preview) && !upload.error
                    || this.fallbackMedia.creative?.type === form.media_type;
                const savedType = this.$root.querySelector('[data-ad-step="2"]')?.dataset.savedCreative;
                if (upload.error === 'conflict' || (!selected && !local && !this.$wire.creative && (savedType !== form.media_type || this.$wire.removeMain))) return 'creative';
            }
            if (step === 3) {
                if (settings.steps?.[3]?.includes('title') && creative && (missing(form.title) || form.title.length > settings.limits.title)) return 'title';
                if (creative && (missing(form.content) || form.content.length > settings.limits.content)) return 'content';
                if (form.cta_type === 'NO_BUTTON') return '';
                if (missing(form.cta_text) || form.cta_text.length > settings.limits.cta) return 'cta_text';
                const type = form.destination_type;
                const derived = ['profile', 'zulors_message'].includes(type) || (type === 'product' && form.product_mode) || (type === 'internal_post' && !creative && form.source_post_id)
                    || (['phone', 'whatsapp'].includes(type) && hasPhone);
                if (!derived && missing(form.target_url)) return 'target_url';
                if (!derived && !this.validDestination(form.target_url)) return 'invalid_url';
            }
            if (step === 4) {
                if (!form.placement_flags?.length) return 'placement_flags';
                const inRange = (value, min, max) => !missing(value) && Number(value) >= min && Number(value) <= max;
                if (settings.fixedBudget) {
                    if (!inRange(form.daily_budget, ...settings.limits.daily) || !/^\d+(?:\.\d{1,2})?$/.test(String(form.daily_budget))) return 'daily_budget';
                    return '';
                }
                if (!inRange(form.total_budget, ...settings.limits.budget)) return missing(form.total_budget) ? 'total_budget' : 'invalid_budget';
                if (!inRange(form.price_per_view, ...settings.limits.bid)) return missing(form.price_per_view) ? 'price_per_view' : 'invalid_bid';
            }
            if (step === 5) {
                if (settings.fixedBudget && (!Number.isInteger(Number(form.duration_days))
                    || Number(form.duration_days) < 1 || Number(form.duration_days) > settings.limits.days)) return 'duration_days';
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

        get suggestedCta() {
            return { traffic: 'VISIT_WEBSITE', message: 'SEND_MESSAGE', booking: 'BOOK_NOW',
                offer: 'GET_OFFER', awareness: 'NO_BUTTON' }[this.$wire.formData?.objective] ?? 'LEARN_MORE';
        },

        applyGoalTemplate() {
            this.setCta(this.suggestedCta);
            this.markDirty();
        },

        setStartMode(mode) {
            this.$wire.$set('formData.schedule_mode', mode, false);
            if (mode === 'automatic') this.$wire.$set('formData.start_at', null, false);
            this.markDirty();
        },

        setDeliveryDay(day, selected) {
            const schedule = this.$wire.formData.delivery_schedule;
            const days = (schedule.days ?? []).map(Number);
            this.$wire.$set('formData.delivery_schedule', { ...schedule, days: selected ? [...new Set([...days, day])] : days.filter(value => value !== day) }, false);
            this.markDirty();
        },

        testDestination() {
            const form = this.$wire.formData;
            const target = form.target_url || this.previewAsset?.target_url;
            if (!target || !this.validDestination(target)) return;
            const address = /^[a-z][a-z\d+.-]*:\/\//i.test(target.trim()) ? target.trim() : 'https://' + target.trim();
            window.open(address, '_blank', 'noopener,noreferrer');
        },

        validDestination(value) {
            const input = value.trim();
            try {
                const address = /^[a-z][a-z\d+.-]*:\/\//i.test(input) ? input : 'https://' + input;
                const url = new URL(address);
                return !input.startsWith('/') && ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password
                    && /^[a-z\d.\-:[\]]+$/i.test(url.hostname) && address.length <= settings.limits.url && !/\s/.test(input);
            } catch {
                return false;
            }
        },

        replaceStepHistory() {
            if (this.$root.dataset.campaignId && window.history) window.history.replaceState({
                ...window.history.state,
                campaignId: this.$root.dataset.campaignId,
                campaignStep: this.activeStep,
            }, '', this.editUrl ?? '');
        },

        restoreStep(event) {
            if (event.state?.campaignId !== this.$root.dataset.campaignId) return;
            const step = Math.min(event.state.campaignStep, this.maxStep);
            if (this.steppingBack) {
                this.steppingBack = false;
                if (step !== this.activeStep) this.pushStepHistory(this.activeStep, step);
                else if (this.editUrl) this.replaceStepHistory();
                return;
            }
            this.navigate('editStep', step, false);
            if (this.editUrl) this.replaceStepHistory();
        },

        pushStepHistory(step, origin) {
            if (!this.$root.dataset.campaignId || !window.history) return;
            window.history.pushState({
                ...window.history.state,
                campaignId: this.$root.dataset.campaignId,
                campaignStep: step,
                previousCampaignStep: origin,
            }, '', this.editUrl ?? '');
        },

        navigate(action, step = null, history = true) {
            if (this.creativeTransfer.published || this.pendingAction === 'confirmSave') return;
            const origin = this.visibleStep;
            if (action === 'nextStep') {
                if (origin >= 6) return;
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
            if (origin === 6 && action === 'editStep') this.returningToReview = true;
            if (step === 6) this.returningToReview = false;
            this.markDirty();
            this.reviewSnapshot = null;
            this.activeStep = step;
            if (history && !this.steppingBack) this.pushStepHistory(step, origin);
            this.queueAutosave();
            this.focusStep();
        },

        returnToReview() {
            const invalid = [1, 2, 3, 4, 5].find(step => this.missingField(step));
            if (invalid) {
                this.activeStep = invalid;
                this.navigate('nextStep');
                this.replaceStepHistory();
                return;
            }
            this.completed = 5;
            this.navigate('editStep', 6);
        },

        locateValidation() {
            const target = Math.min(6, Math.max(1, this.$wire.currentStep));
            this.activeStep = target;
            this.completed = Math.min(this.completed, target - 1);
            this.replaceStepHistory();
            this.focusStep(true);
            this.observeChanges();
        },

        back() {
            const previous = this.visibleStep - 1;
            if (previous < 1) return;
            this.navigate('editStep', previous, false);
            if (this.steppingBack) return;
            if (window.history.state?.previousCampaignStep === previous) {
                this.steppingBack = true;
                window.history.back();
            } else {
                this.replaceStepHistory();
            }
        },

        async saveDraft() {
            if (!this.$root || this.saving || this.conflict) return false;
            if (this.offline) return false;
            clearTimeout(this.autosaveTimer);
            const fresh = !this.$root.dataset.savedAt && !this.lastSaved;
            const awaitingRegistration = () => this.campaignRows?.some(row => !row.selectedUpload && ['registering', 'queued'].includes(row.status));
            if (!fresh && !this.dirty && !this.uploadNeedsPage && !awaitingRegistration()) return true;
            this.saveFailed = false;
            this.saveFailureStatus = null;
            this.saveRequest = true;
            try {
                const deadline = Date.now() + 10_000;
                while (awaitingRegistration() && this.$root.isConnected !== false && !this.offline && Date.now() < deadline) {
                    await new Promise(resolve => setTimeout(resolve, 120));
                }
                if (!this.$root || this.$root.isConnected === false) return false;
                if (awaitingRegistration()) {
                    this.saveFailed = true;
                    this.saveMessage = settings.messages.registrationPending;
                    return false;
                }
                if (!this.pendingSave) this.pendingSave = { state: this.state(), mutation: mutationId() };
                const { state, mutation } = this.pendingSave;
                const result = await this.$wire.$call('saveManualDraft', state.step, state.completed, this.version, mutation, state);
                if (!this.$root) return false;
                if (!result?.version) {
                    this.conflict = Boolean(result?.conflict);
                    this.pendingSave = null;
                    this.saveFailed = true;
                    this.saveMessage = this.conflict ? settings.messages.conflict
                        : Object.values(result?.errors ?? {}).flat()[0] ?? settings.messages.failed;
                    return false;
                }
                this.version = result.version;
                this.lastSaved = result.saved_at;
                this.saved = state;
                this.pendingSave = null;
                this.editUrl = result.edit_url;
                this.clearRecovery();
                this.recoveryKey = this.$root.dataset.draftRecovery || this.recoveryKey;
                this.replaceStepHistory();
                window.dispatchEvent(new CustomEvent('ad-builder-saved'));
                return true;
            } catch {
                this.saveFailed = true;
                this.saveMessage = this.conflict ? settings.messages.conflict
                    : [401, 419].includes(this.saveFailureStatus) ? settings.messages.sessionExpired
                        : this.saveFailureStatus >= 500 ? settings.messages.serverFailure : settings.messages.failed;
                return false;
            } finally {
                this.saveRequest = null;
                this.queueAutosave();
            }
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
                    let saved = await this.saveDraft();
                    while (saved && this.dirty) saved = await this.saveDraft();
                    if (saved) {
                        this.$root.dataset.adDirty = 'false';
                        this.$dispatch('ad-editor-exit', this.$root.dataset.draftExitUrl);
                    }
                } else if (action === 'requestConfirmation') {
                    if (!this.saving && !this.conflict && !this.uploadNeedsPage && !this.campaignReviewIssue && this.visibleStep === 6) {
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
                            this.clearRecovery();
                            this.$root.dataset.adDirty = 'false';
                            window.location.assign(url);
                        }
                    } else {
                        if (action === 'confirmSave') this.allowSubmissionRedirect = true;
                        try {
                            await this.$wire.$call(action);
                        } finally {
                            if (action === 'confirmSave') this.allowSubmissionRedirect = false;
                        }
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
                this.queueAutosave();
            }
        },

        reviewSummary(step) {
            const form = this.$wire.formData;
            switch (step) {
                case 1: return [settings.objectives[form.objective], ...form.placement_flags.map(item => settings.placements[item])].filter(Boolean).join(' · ');
                case 2: return form.product_mode ? this.$root.querySelector('[data-selected-product]')?.textContent : form.source_type === 'post' ? this.$root.querySelector('[data-ad-selected-post] strong')?.textContent ?? settings.messages.boostPost
                    : this.campaignItems !== null ? this.campaignItems.map(row => row.asset?.type === 'video' ? settings.messages.oneVideo : settings.messages.oneImage).join(' · ')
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
            const sourceMatches = Boolean(form.product_mode) === Boolean(base.product_id)
                && (!form.product_mode || Number(form.product_id) === Number(base.product_id))
                && creative === (base.message_card_source === 'ad')
                && (creative || Number(form.source_post_id) === Number(base.source_post_id));
            const upload = this.creativeTransfer;
            const fallback = this.fallbackMedia.creative;
            const localUrl = creative && !form.product_mode && (upload.previewType === form.media_type ? upload.preview
                : fallback?.type === form.media_type ? fallback.url : null);
            const reelsUrl = this.fallbackMedia.reelsCreative?.url;
            const useAsset = sourceMatches && (!creative || (base.media_type === form.media_type && !this.$wire.removeMain
                && (!base.upload_id || base.upload_id === (this.$wire.directCreativeId ?? null))));
            const noButton = form.cta_type === 'NO_BUTTON';
            const derived = ['profile', 'zulors_message'].includes(form.destination_type)
                || (form.destination_type === 'product' && form.product_mode)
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
                headline: title,
                primary_text: content,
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
                reels_framing_key: sourceMatches ? base.reels_framing_key : null,
                media_presentation: form.media_presentation,
            };
            if (this.campaignItems !== null && !form.product_mode) {
                if (creative) {
                    const assets = this.campaignItems.filter(row => !row.reelsOnly && row.asset?.source_url);
                    const rotatable = assets.some(row => row.placements);
                    const items = assets.filter(row => !rotatable || (row.placements ?? ['feed', 'sidebar']).includes('feed'))
                        .map(row => ({ ...row.asset, id: row.id }));
                    const primary = items[0];
                    const compact = rotatable
                        ? assets.find(row => (row.placements ?? ['feed', 'sidebar']).includes('sidebar'))?.asset
                        : items.find(item => item.type === 'image' || item.type === 'gif') ?? primary;
                    Object.assign(preview, {
                        creative_items: items, media_items: items.filter(item => ['image', 'gif'].includes(item.type)), media_type: primary?.type ?? 'text',
                        media_url: primary?.source_url, thumbnail_url: primary?.thumbnail_url, media_metadata: primary?.metadata,
                        compact_media_url: compact?.type === 'video' ? compact.thumbnail_url : compact?.source_url,
                    });
                }
                const reel = this.campaignReels?.asset ?? (!creative && sourceMatches ? base.post_reels : null);
                if (creative || base.post_reels || this.$wire.creativeList?.reels_id) {
                    preview.reels_media_type = reel?.type ?? 'text';
                    preview.reels_media_url = reel?.source_url;
                    preview.reels_thumbnail_url = reel?.thumbnail_url;
                    preview.reels_metadata = reel?.metadata;
                    preview.reels_framing_key = reel?.framing_key ?? null;
                }
                preview.upload_status = this.campaignItems.find(row => ['registering', 'queued', 'uploading', 'processing'].includes(row.status))?.status;
            }
            const crop = form.media_presentation?.reels;
            if (crop && (crop.asset ?? null) !== (preview.reels_framing_key ?? null)) preview.media_presentation = null;
            if (!sameValue(this.previewAsset, preview)) this.previewAsset = preview;
            element.liveData = preview;
        },

        focusStep(errors = false, field = '') {
            this.$nextTick(() => requestAnimationFrame(() => {
                const section = this.$root.querySelector(`[data-ad-step="${this.visibleStep}"]`);
                const fieldTarget = field && section?.querySelector(
                    `[name="formData.${field}"], #ad-file-${field}, ${field === 'source_post_id' ? '[data-ad-post-trigger]' : '#ad-picker-' + field}`
                );
                const creativeError = errors && this.visibleStep === 2
                    ? section?.querySelector('[data-creative-error]')?.closest('[data-creative-control]') : null;
                const summary = [...this.$root.querySelectorAll('.ad-error-summary, .ad-notice.ad-error')]
                    .find(element => element.getClientRects().length);
                const target = errors
                    ? fieldTarget || section?.querySelector('[aria-invalid=true]') || creativeError || summary || section?.querySelector('h2, h3')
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

        async goToIssue(key) {
            const field = key.replace(/^formData\./, '');
            const group = field.split('.')[0];
            const step = Object.keys(settings.steps).find(step => settings.steps[step].includes(group))
                ?? (['creative', 'reelsCreative', 'creativeList'].includes(group) ? 2 : this.visibleStep);
            if (Number(step) !== this.visibleStep) await this.act('editStep', Number(step));
            this.focusStep(true, field);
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
