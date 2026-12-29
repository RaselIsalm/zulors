function mutationId() {
    return globalThis.crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, digit =>
        (Number(digit) ^ (globalThis.crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16));
}

function sameValue(a, b) {
    return JSON.stringify(a) === JSON.stringify(b);
}

window.addEventListener('alpine:init', () => {
    Alpine.data('adBuilder', (hasPhone, settings) => ({
        activeSection: 1,
        sectionTransitionDirection: 'next',
        draftStep: 1,
        completed: 0,
        saved: null,
        observed: null,
        version: null,
        saveRequest: null,
        pendingSave: null,
        autosaveTimer: null,
        autosaveEnabled: false,
        recoveryOnly: false,
        recoveryAvailable: true,
        recoveryKey: null,
        recoveryOwner: null,
        offline: globalThis.navigator?.onLine === false,
        editUrl: null,
        saveFailed: false,
        saveMessage: '',
        saveFailureStatus: null,
        navigationError: false,
        navigationErrorMessage: '',
        preserveEditorUrl: false,
        conflict: false,
        lastSaved: null,
        draftEditor: false,
        pendingAction: '',
        slowAction: false,
        allowSubmissionRedirect: false,
        actionFailed: false,
        inputRevision: 0,
        userChanged: false,
        reviewSnapshot: null,
        previewMedia: null,
        previewResize: null,
        previewNavObserver: null,
        previewOrigin: null,
        creativeTransfer: {},
        campaignRows: null,
        fallbackMedia: {},
        fallbackUploading: {},
        fallbackFailed: {},
        previewAsset: null,
        interceptors: [],

        get uploadNeedsPage() { return Object.values(this.fallbackUploading).some(Boolean) || this.creativeTransfer.phase === 'starting'; },
        get reelsMediaUrl() { return this.previewAsset?.reels_media_url || null; },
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
            if (placement === 'reels') {
                if (form.source_type === 'creative' && this.campaignItems !== null) {
                    return this.campaignItems.some(row => !row.reelsOnly && row.status === 'ready') && !this.campaignReelsPending;
                }
                return Boolean(this.reelsMediaUrl && !this.previewAsset?.upload_status);
            }
            if (form.source_type === 'post') return Boolean(form.source_post_id);
            if (this.campaignItems !== null) {
                return this.campaignItems.some(row => !row.reelsOnly && row.status === 'ready');
            }
            return Boolean(this.previewAsset?.media_url);
        },
        placementAllowed(placement) {
            if (placement !== 'reels') return true;
            const form = this.$wire.formData;
            if (!form || form.product_mode) return false;
            return form.source_type !== 'post' || !form.source_post_id || Boolean(this.reelsMediaUrl);
        },
        get campaignReels() {
            const form = this.$wire.formData;
            if (!form) return null;
            const selected = this.$wire.creativeList?.reels_id;
            const legacy = selected && this.campaignItems?.find(item => item.id === selected && item.reelsOnly);
            return form.source_type === 'creative' ? legacy || null : null;
        },
        get campaignReelsPending() { return Boolean(this.campaignReels && this.campaignReels.status !== 'ready'); },
        get reelsEnabled() { return this.$wire.formData?.placement_flags?.includes('reels') ?? false; },
        get unfinishedCreatives() {
            return (this.campaignItems ?? []).filter(row => row.status !== 'ready'
                && (!row.reelsOnly || (this.reelsEnabled && row.id === this.campaignReels?.id)));
        },
        get campaignReviewIssue() {
            if (this.unfinishedCreatives.length || this.campaignReelsPending
                || ['uploading', 'processing'].includes(this.creativeTransfer.status)) return settings.messages.creativesPending;
            if (this.reelsEnabled && !this.placementReady('reels')) return settings.messages.reelsRequired;
            return '';
        },
        get campaignReviewIssueKind() {
            if (this.unfinishedCreatives.length || this.campaignReelsPending
                || ['uploading', 'processing'].includes(this.creativeTransfer.status)) return 'creative';
            if (this.reelsEnabled && !this.placementReady('reels')) return 'reels';
            return '';
        },
        get reviewReady() { return this.reviewSnapshot !== null && this.reviewSnapshot === this.snapshot(); },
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
            this.draftStep = this.$wire.currentStep;
            this.completed = this.$wire.completedStep;
            this.saved = this.state();
            this.recoveryOnly = this.$root.hasAttribute('data-draft-recovery-only');
            this.autosaveEnabled = Boolean(this.$root.dataset.draftRecovery) && !this.recoveryOnly;
            this.recoveryKey = this.$root.dataset.draftRecovery || null;
            if (this.recoveryKey) this.restoreRecovery();
            this.activeSection = this.draftStep;
            this.observeChanges();
            this.$watch?.('$wire.formData', () => this.observeChanges());
            this.$watch?.('$wire.targetTopicChips', () => this.observeChanges());
            this.lastSaved = this.$root.dataset.savedAt || null;
            this.previewMedia = window.matchMedia('(min-width: 1024px)');
            this.previewResize = () => this.syncPreviewLayout();
            this.previewMedia.addEventListener('change', this.previewResize);
            this.$nextTick(() => {
                this.syncPreviewLayout();
                const nav = document.querySelector('.business-mobile-bottomnav');
                if (!nav || !this.$root.isConnected) return;
                this.previewNavObserver = new ResizeObserver(() => {
                    const height = nav.offsetHeight;
                    if (height) this.$root.style.setProperty('--ad-preview-nav-height', height + 'px');
                });
                this.previewNavObserver.observe(nav);
            });
            this.interceptors = ['prepareReview', 'confirmSave', 'cancelConfirmation', 'cancelSubmission', 'saveManualDraft', 'saveAsNewDraft']
                .map(action => this.$wire.$interceptRequest(action, ({ onError }) => onError(({ response, preventDefault }) => {
                    if (action === 'saveManualDraft') this.saveFailureStatus = response?.status;
                    preventDefault();
                })));
        },

        destroy() {
            clearTimeout(this.autosaveTimer);
            this.autosaveEnabled = false;
            this.previewMedia?.removeEventListener('change', this.previewResize);
            this.previewNavObserver?.disconnect();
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
                this.draftStep = Math.min(6, state.step, this.completed + 1);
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
            } catch {
                // Browser storage is optional and can be unavailable in a WebView.
            }
        },

        queueAutosave(preserveUrl = false) {
            if (!this.$root || (!this.autosaveEnabled && !this.recoveryOnly) || !this.userChanged || !this.dirty
                || this.creativeTransfer.submitted || this.creativeTransfer.published) return;
            const locator = this.$root.dataset.draftStartUrl;
            if (!preserveUrl && locator && window.history && window.location.href !== locator && !this.editUrl) {
                window.history.replaceState(window.history.state, '', locator);
            }
            try {
                window.localStorage.setItem(this.recoveryKey, JSON.stringify({
                    version: this.version, state: this.state(), savedAt: Date.now(),
                    owner: this.recoveryOwner ??= mutationId(),
                }));
                this.recoveryAvailable = true;
            } catch {
                this.recoveryAvailable = false;
            }
            if (this.recoveryOnly) return;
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
            this.campaignRows = rows;
            if (!sameValue(this.$wire.creativeList, manifest)) this.$wire.$set('creativeList', manifest, false);
            if (initializing) {
                if (this.saved) this.saved.creatives = manifest;
            }
        },

        state() {
            return JSON.parse(JSON.stringify({
                name: this.$wire.campaignName,
                form: this.$wire.formData,
                topics: this.$wire.targetTopicChips ?? [],
                upload: this.$wire.directCreativeId ?? null,
                ...(this.$wire.creativeList != null ? { creatives: this.$wire.creativeList } : {}),
                step: Math.min(this.draftStep, this.completed + 1),
                completed: this.completed,
            }));
        },

        snapshot() {
            const { step, completed, ...campaign } = this.state();
            return JSON.stringify(campaign);
        },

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

        setObjective(value) {
            const previous = this.$wire.formData.objective;
            if (previous === value) return;
            this.$wire.$set('formData.objective', value, false);
            if (value === 'lead') {
                this.$wire.$set('formData.destination_type', 'lead_form', false);
                this.$wire.$set('formData.target_url', null, false);
                this.setCta('SIGN_UP');
            } else if (previous === 'lead') {
                this.$wire.$set('formData.destination_type', 'external_url', false);
                this.$wire.$set('formData.target_url', null, false);
                this.markDirty();
            } else {
                this.markDirty();
            }
        },

        setDestination(value) {
            this.$wire.$set('formData.destination_type', value, false);
            if (value === 'zulors_message') {
                this.$wire.$set('formData.target_url', null, false);
                this.setCta('SEND_MESSAGE');
            }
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

        get suggestedCta() {
            return { traffic: 'VISIT_WEBSITE', message: 'SEND_MESSAGE', booking: 'BOOK_NOW',
                offer: 'GET_OFFER', awareness: 'NO_BUTTON', engagement: 'NO_BUTTON', lead: 'SIGN_UP' }[this.$wire.formData?.objective] ?? 'LEARN_MORE';
        },

        applyGoalTemplate() {
            this.setCta(this.suggestedCta);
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
                    && /^[a-z\d.\-:[\]]+$/i.test(url.hostname) && address.length <= settings.urlLimit && !/\s/.test(input);
            } catch {
                return false;
            }
        },

        goToSection(section) {
            this.focusSection(section);
        },

        syncPreviewLayout() {
            const preview = this.$refs.previewDialog;
            if (!preview) return;
            if (this.previewMedia.matches) {
                if (preview.matches(':modal')) preview.close();
                preview.open = true;
            } else if (!preview.matches(':modal')) {
                preview.open = false;
            }
        },

        openPreview(trigger) {
            const preview = this.$refs.previewDialog;
            if (preview.open) return;
            this.previewOrigin = { trigger, scrollY: window.scrollY };
            this.livePreview();
            preview.scrollTop = 0;
            preview.showModal();
        },

        finishPreview() {
            this.$refs.previewDialog?.querySelectorAll('video').forEach(video => video.pause());
            if (!this.previewOrigin) return;
            const { trigger, scrollY } = this.previewOrigin;
            this.previewOrigin = null;
            if (trigger.isConnected) {
                trigger.focus({ preventScroll: true });
                window.scrollTo({ top: scrollY, behavior: 'instant' });
            }
        },

        locateValidation(field) {
            this.observeChanges();
            this.goToIssue(field);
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
                if (this.editUrl && !this.preserveEditorUrl) window.history.replaceState(window.history.state, '', this.editUrl);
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

        async act(action) {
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
                    if (!this.saving && !this.conflict && !this.uploadNeedsPage && !this.campaignReviewIssue) {
                        const revision = this.inputRevision;
                        await this.$wire.$call('prepareReview', this.draftEditor ? this.version : null);
                        if (this.$wire.confirming && this.inputRevision === revision) this.reviewSnapshot = this.snapshot();
                    }
                } else {
                    if (action === 'cancelConfirmation') this.reviewSnapshot = null;
                    if (action === 'confirmSave' && !this.reviewReady) {
                        await this.$wire.$call('cancelConfirmation');
                        return;
                    }
                    if (action === 'saveAsNewDraft') {
                        const url = await this.$wire.$call(action, this.state().step, this.completed);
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
                this.$nextTick(() => this.scrollToControl(this.$root.querySelector('.ad-notice.ad-error')));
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
            const source = form.product_mode ? settings.sources?.product : settings.sources?.[form.source_type];
            const objective = settings.objectives?.[form.objective];
            const placements = (form.placement_flags ?? []).map(item => settings.placements?.[item]).filter(Boolean);
            const audience = [settings.categories?.[form.target_category], ...(this.$wire.targetTopicChips ?? [])].filter(Boolean);
            const budget = settings.fixedBudget
                ? (form.daily_budget ? `${this.formatBudget(form.daily_budget)} / day` : null)
                : (form.total_budget ? this.formatBudget(form.total_budget) : null);
            const start = form.schedule_mode === 'scheduled'
                ? [form.start_date, form.start_time].filter(Boolean).join(' ')
                : settings.schedule?.afterApproval;
            const end = settings.fixedBudget && settings.schedule?.days && form.duration_days
                ? `${form.duration_days} ${settings.schedule.days}`
                : (form.end_at || settings.schedule?.noEnd);
            switch (step) {
                case 1: return [source, objective, ...placements].filter(Boolean).join(' · ');
                case 2: return form.product_mode ? this.$root.querySelector('[data-selected-product]')?.textContent : form.source_type === 'post' ? this.$root.querySelector('[data-ad-selected-post] strong')?.textContent ?? settings.messages.boostPost
                    : this.campaignItems !== null ? this.campaignItems.map(row => row.asset?.type === 'video' ? settings.messages.oneVideo : settings.messages.oneImage).join(' · ')
                        : form.media_type === 'video' ? settings.messages.oneVideo : settings.messages.oneImage;
                case 3: return form.cta_type === 'NO_BUTTON' ? settings.ctas.NO_BUTTON : form.cta_text;
                case 4: return [audience.join(', '), budget].filter(Boolean).join(' · ') || settings.messages.broadAudience;
                case 5: return [start, end, form.frequency_cap ? settings.messages.frequency.replace('__COUNT__', form.frequency_cap) : null].filter(Boolean).join(' · ');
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
            const useAsset = sourceMatches && (!creative || (base.media_type === form.media_type && !this.$wire.removeMain
                && (!base.upload_id || base.upload_id === (this.$wire.directCreativeId ?? null))));
            const noButton = form.cta_type === 'NO_BUTTON';
            const derived = ['profile', 'zulors_message', 'lead_form'].includes(form.destination_type)
                || (form.destination_type === 'product' && form.product_mode)
                || (['phone', 'whatsapp'].includes(form.destination_type) && hasPhone)
                || (form.destination_type === 'internal_post' && Boolean(form.source_post_id));
            const target = derived ? (form.destination_type === base.destination_type ? base.target_url : null) : form.target_url;
            const title = creative ? form.title ?? '' : sourceMatches ? base.title : '';
            const content = creative ? form.content ?? '' : sourceMatches ? base.source_content : '';
            const preview = {
                ...base,
                placements: form.placement_flags ?? [],
                source_type: creative ? 'creative' : 'post',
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
                media_metadata: !localUrl && useAsset ? base.media_metadata : null,
                thumbnail_url: localUrl || !useAsset ? null : base.thumbnail_url,
                creative_items: !localUrl && useAsset ? base.creative_items : [],
                media_items: !localUrl && useAsset ? base.media_items : [],
                reels_media_type: localUrl ? form.media_type : useAsset ? base.reels_media_type : 'text',
                reels_media_url: localUrl || (useAsset ? base.reels_media_url : null),
                reels_thumbnail_url: localUrl || !useAsset ? null : base.reels_thumbnail_url,
                reels_framing_key: sourceMatches ? base.reels_framing_key : null,
                media_presentation: form.media_presentation,
            };
            if (this.campaignItems !== null && !form.product_mode) {
                if (creative) {
                    const assets = this.campaignItems.filter(row => !row.reelsOnly && row.asset?.source_url);
                    const items = assets.map(row => ({ ...row.asset, id: row.id }));
                    const primary = items[0];
                    const compact = items.find(item => item.type === 'image' || item.type === 'gif') ?? primary;
                    Object.assign(preview, {
                        creative_items: items, media_items: items.filter(item => ['image', 'gif'].includes(item.type)), media_type: primary?.type ?? 'text',
                        media_url: primary?.source_url, thumbnail_url: primary?.thumbnail_url, media_metadata: primary?.metadata,
                        compact_media_url: compact?.type === 'video' ? compact.thumbnail_url : compact?.source_url,
                    });
                }
                preview.upload_status = this.campaignItems.find(row => ['registering', 'queued', 'uploading', 'processing'].includes(row.status))?.status;
            }
            if (!form.product_mode) {
                const legacy = this.campaignReels?.asset;
                preview.reels_items = legacy?.source_url ? [{ ...legacy, id: this.campaignReels.id }]
                    : preview.creative_items ?? [];
                if (preview.reels_items.length || this.campaignItems !== null && creative) {
                    const reel = preview.reels_items[0];
                    preview.reels_media_type = reel?.type ?? 'text';
                    preview.reels_media_url = reel?.source_url;
                    preview.reels_thumbnail_url = reel?.thumbnail_url;
                    preview.reels_metadata = reel?.metadata;
                    preview.reels_framing_key = reel?.framing_key ?? null;
                }
                preview.sidebar_items = preview.creative_items;
            }
            const crop = form.media_presentation?.reels;
            if (localUrl || (crop && (crop.asset ?? null) !== (preview.reels_framing_key ?? null))) {
                preview.media_presentation = null;
            }
            if (!sameValue(this.previewAsset, preview)) this.previewAsset = preview;
            element.liveData = preview;
        },

        scrollToControl(control) {
            control?.focus({ preventScroll: true });
            control?.scrollIntoView({ block: 'start' });
        },

        focusSection(number, key = '') {
            this.sectionTransitionDirection = number >= this.activeSection ? '12px' : '-12px';
            this.activeSection = number;
            this.$nextTick(() => requestAnimationFrame(() => {
                if (this.activeSection !== number) return;
                const section = this.$root.querySelector(`[data-ad-step="${number}"]`);
                if (!key) {
                    section?.querySelector('h2')?.focus({ preventScroll: true });
                    this.$root.querySelector('.ad-section-nav')?.scrollIntoView({ block: 'start' });
                    return;
                }

                const field = key.replace(/^formData\./, '').split('.')[0];
                const controls = section?.querySelectorAll('input, select, textarea, button, [data-creative-control]');
                const targets = [...(controls ?? [])].filter(control =>
                    control.name === key || control.name === 'formData.' + field || control.getAttribute('wire:model') === key ||
                    control.id === 'ad-picker-' + field || control.id === 'ad-file-' + field ||
                    (field === 'source_post_id' && control.hasAttribute('data-ad-post-trigger'))
                );
                for (const control of targets) {
                    for (let group = control.closest('details'); group; group = group.parentElement.closest('details')) {
                        group.open = true;
                    }
                }
                const target = targets.find(control => control.getClientRects().length && !control.disabled)
                    || section?.querySelector('[aria-invalid=true]')
                    || section?.querySelector('[data-creative-error]')?.closest('[data-creative-control]')
                    || this.$root.querySelector('.ad-error-summary');
                this.scrollToControl(target);
            }));
        },

        goToIssue(key) {
            if (!key) {
                this.focusSection(this.$wire.currentStep);
                return;
            }
            const field = key.replace(/^formData\./, '').split('.')[0];
            const group = field === 'targetTopicChips' ? 'target_topics' : field;
            const number = Object.keys(settings.steps).find(step => settings.steps[step].includes(group))
                ?? (['creative', 'reelsCreative', 'creativeList'].includes(group) ? 2 : this.activeSection);
            this.focusSection(Number(number), key);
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
        number(value) { return new Intl.NumberFormat().format(value); },
        money(cents) { return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(cents / 100); },
    }));
});
