window.addEventListener('alpine:init', () => {
    Alpine.data('adBuilder', (stepLabel, errors, hasPhone, fixedBudget) => ({
        stepLabel,
        pendingEdit: false,
        baseline: null,
        pendingAction: '',
        pendingOrigin: null,
        pendingStep: null,
        queuedStep: null,
        waitingForCreative: false,
        slowAction: false,
        busyTimer: null,
        actionFailed: false,
        clientError: '',
        creativeTransfer: {},
        interceptors: [],

        get visibleStep() { return this.pendingStep ?? this.$wire.currentStep; },
        stepIsBusy(step) {
            return (this.pendingAction === 'nextStep' && this.pendingOrigin === step)
                || (this.waitingForCreative && step === 2);
        },

        get maxStep() { return Math.min(5, Math.max(this.visibleStep, this.$wire.completedStep + 1)); },

        init() {
            this.baseline = this.snapshot();
            this.interceptors = ['nextStep', 'editStep', 'saveDraft', 'requestConfirmation', 'cancelConfirmation', 'confirmSave']
                .map(action => this.$wire.$interceptRequest(action, ({ onError }) => {
                    onError(({ response, preventDefault }) => {
                        if (response.status !== 419) preventDefault();
                    });
                }));
        },

        destroy() {
            clearTimeout(this.busyTimer);
            this.interceptors.forEach(remove => remove());
        },

        onTransfer(transfer) {
            this.creativeTransfer = transfer;
            if (!this.waitingForCreative || transfer.phase === 'starting' || transfer.phase === 'removing') return;
            this.waitingForCreative = false;
            if (this.visibleStep === 2 && !transfer.error) this.act('nextStep');
        },

        get hasDerivedDestination() {
            const form = this.$wire.formData;
            const type = form.destination_type;
            return ['profile', 'zulors_message'].includes(type)
                || (type === 'internal_post' && form.source_type === 'post' && Boolean(form.source_post_id))
                || (['phone', 'whatsapp'].includes(type) && hasPhone);
        },

        missingField(step) {
            const form = this.$wire.formData;
            const missing = value => String(value ?? '').trim() === '';
            const creative = form.source_type === 'creative';
            if (step === 1) {
                if (creative && missing(form.title)) return 'title';
                if (!form.placement_flags?.length) return 'placement_flags';
            }
            if (step === 2) {
                if (!creative) return form.source_post_id && !this.$root.querySelector('[data-ad-removing-post="true"]') ? '' : 'source_post_id';
                const upload = this.creativeTransfer;
                if (upload.error === 'conflict') return 'creative';
                if (upload.id && upload.type === form.media_type && ['uploading', 'processing', 'ready'].includes(upload.status)) return '';
                const savedType = this.$root.querySelector('[data-ad-step="2"]').dataset.savedCreative;
                if (!this.$wire.creative && (savedType !== form.media_type || this.$wire.removeMain)) return 'creative';
            }
            if (step === 3) {
                if (creative && missing(form.content)) return 'content';
                if (form.cta_type === 'NO_BUTTON') return '';
                if (missing(form.cta_text)) return 'cta_text';
                if (!this.hasDerivedDestination && missing(form.target_url)) return 'target_url';
            }
            if (step === 4) {
                if (fixedBudget) return missing(form.daily_budget) ? 'daily_budget' : (missing(form.duration_days) ? 'duration_days' : '');
                if (missing(form.total_budget)) return 'total_budget';
                if (missing(form.price_per_view)) return 'price_per_view';
            }
            return '';
        },

        async act(action, step = null) {
            if (this.creativeTransfer.published || this.$root.querySelector('[data-removing-media="true"]')) return;
            const navigating = action === 'editStep';
            const advancing = action === 'nextStep';
            const origin = this.visibleStep;
            if (navigating && (step < 1 || step > this.maxStep)) return;
            if (this.pendingAction) {
                if (navigating && ['nextStep', 'editStep', 'saveDraft'].includes(this.pendingAction)) {
                    this.queuedStep = step;
                    this.pendingStep = step;
                    this.focusStep();
                }
                return;
            }
            if (this.creativeTransfer.submitted && !['failed', 'cancelled'].includes(this.creativeTransfer.status)
                && (action === 'requestConfirmation' || action === 'confirmSave')) return;

            this.clientError = '';
            this.actionFailed = false;
            this.waitingForCreative = false;
            if (advancing && origin === 2 && this.$wire.formData.source_type === 'creative'
                && (['starting', 'removing'].includes(this.creativeTransfer.phase)
                    || (this.$root.querySelector('[data-ad-direct-file]') && !this.creativeTransfer.initialized))) {
                this.waitingForCreative = true;
                return;
            }
            if (advancing && origin < 5) {
                const missing = this.missingField(origin);
                if (missing) {
                    this.clientError = errors[missing];
                    this.focusStep(true, missing);
                    return;
                }
                step = origin + 1;
            }

            this.pendingOrigin = origin;
            this.pendingAction = action;
            this.pendingStep = step;
            this.busyTimer = setTimeout(() => { this.slowAction = true; }, 150);
            if (step !== null) this.focusStep();
            let accepted = false;
            try {
                await this.$wire.$call(action, ...(navigating ? [step] : []));
                accepted = !advancing || this.$wire.currentStep === origin + 1;
            } catch {
                this.actionFailed = true;
            } finally {
                clearTimeout(this.busyTimer);
                this.slowAction = false;
                const queued = this.queuedStep;
                this.pendingAction = '';
                this.pendingOrigin = null;
                this.pendingStep = this.queuedStep = null;
                if (accepted && queued !== null && queued !== this.$wire.currentStep) {
                    this.act('editStep', queued);
                } else if (!accepted && this.actionFailed) {
                    this.focusStep(true);
                }
            }
        },

        resizeCaption(field) {
            if (CSS.supports('field-sizing', 'content') || !field.offsetWidth) return;
            field.style.height = 'auto';
            field.style.height = (field.scrollHeight + field.offsetHeight - field.clientHeight) + 'px';
        },

        snapshot() {
            const values = Object.entries(this.$wire.formData).filter(([key]) => key !== 'cta_name_action').map(([key, value]) => [
                key, Array.isArray(value) ? [...value].sort() : String(value ?? ''),
            ]);
            return JSON.stringify([values, this.$wire.creative,
                this.$wire.directCreativeId, Object.keys(this.$wire.removedImages || {}).sort(), this.$wire.removeMain, this.$wire.removeReels]);
        },

        get dirty() { return this.pendingEdit || this.baseline !== this.snapshot(); },
        markDirty() { this.pendingEdit = true; this.clientError = ''; },
        markSaved() {
            this.pendingEdit = false;
            this.$nextTick(() => { this.baseline = this.snapshot(); });
        },

        focusStep(errors = false, field = '') {
            this.$nextTick(() => requestAnimationFrame(() => {
                const section = this.$root.querySelector(`[data-ad-step="${this.visibleStep}"]`);
                const fieldTarget = field && section?.querySelector(
                    `[name="formData.${field}"], #ad-file-${field}, [data-ad-post-trigger]`
                );
                const summary = [...this.$root.querySelectorAll('.ad-error-summary, .ad-notice.ad-error')]
                    .find(element => element.getClientRects().length);
                const target = errors
                    ? fieldTarget || section?.querySelector('[aria-invalid=true]') || summary || section?.querySelector('h2')
                    : section?.querySelector('h2');
                if (!target) return;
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

    Alpine.data('adBudgetSummary', (rate, balance, history, needsFunding, usd) => ({
        balance: Math.round(balance * 100), needsFunding, usd,
        get daily() { return Math.round(Math.max(0, Number(this.$wire.formData.daily_budget) || 0) * 100); },
        get days() {
            const days = Number(this.$wire.formData.duration_days);
            return Number.isInteger(days) && days > 0 ? days : 0;
        },
        get total() { return this.daily * this.days; },
        get capacity() { return Math.floor(this.daily / rate); },
        get estimateAvailable() {
            return Boolean(history && this.capacity && !this.$wire.formData.target_category && !this.$wire.targetTopicChips?.length);
        },
        get estimate() {
            if (!this.estimateAvailable) return 'Limited history';
            return history.map(value => this.number(Math.min(this.capacity, value))).join('–');
        },
        get placements() {
            const labels = { feed: 'Feed', reels: 'Reels', sidebar: 'Sidebar' };
            return (this.$wire.formData.placement_flags ?? []).map(placement => labels[placement]).filter(Boolean).join(', ') || '—';
        },
        get scheduleEnd() {
            const start = this.$wire.formData.start_at;
            if (!start || !this.days) return 'Delivery starts after approval and funding if you leave the start blank. The first Bangladesh calendar day counts toward your duration.';
            const date = new Date(start.slice(0, 10) + 'T00:00:00Z');
            if (Number.isNaN(date.getTime())) return '';
            date.setUTCDate(date.getUTCDate() + this.days);
            return 'Ends at 00:00 on ' + new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: 'UTC' }).format(date)
                + ' Bangladesh time. The start date counts as day one.';
        },
        number(value) { return new Intl.NumberFormat().format(value); },
        money(cents) { return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(cents / 100); },
    }));
});
