window.addEventListener('alpine:init', () => {
    Alpine.data('adBuilder', (stepLabel, errors, hasPhone, fixedBudget, stepFields) => ({
        stepLabel,
        pendingEdit: false,
        baseline: null,
        pendingAction: '',
        pendingOrigin: null,
        localStep: null,
        navigationVersion: 0,
        validation: null,
        queuedValidation: null,
        checkpoints: {},
        showServerErrors: true,
        waitingForCreative: false,
        slowAction: false,
        busyTimer: null,
        actionFailed: false,
        clientError: '',
        creativeTransfer: {},
        interceptors: [],

        get visibleStep() { return this.localStep ?? this.$wire.currentStep; },
        stepIsBusy(step) {
            return (this.pendingOrigin === step && this.validation?.version === this.navigationVersion
                && this.validation?.revision === this.stepRevision(step))
                || (this.queuedValidation?.origin === step && this.queuedValidation.version === this.navigationVersion)
                || (this.waitingForCreative && step === 2);
        },

        get lastValidatedStep() {
            let step = 0;
            while (step < this.$wire.completedStep && this.checkpoints[step + 1] === this.revision(step + 1)) step++;
            return step;
        },

        get maxStep() { return Math.min(5, Math.max(this.visibleStep, this.lastValidatedStep + 1)); },

        init() {
            this.baseline = this.snapshot();
            this.recordCheckpoints(this.$wire.completedStep);
            this.interceptors = ['nextStep', 'saveDraft', 'requestConfirmation', 'cancelConfirmation', 'confirmSave']
                .map(action => this.$wire.$interceptRequest(action, ({ onError }) => {
                    onError(({ response, preventDefault }) => {
                        if (response.status !== 419) preventDefault();
                    });
                }));
            this.interceptors.push(this.$wire.$interceptMessage('nextStep', ({ onSend, onSuccess }) => {
                const validation = this.validation;
                if (!validation) return;
                let submitted;
                onSend(() => { submitted = this.editableValues(); });
                onSuccess(({ onSync }) => {
                    const latest = this.editableValues();
                    const edits = Object.entries(latest).filter(([key, value]) => value !== submitted?.[key]);
                    validation.edited = validation.edited || validation.revision !== this.stepRevision(validation.step);
                    onSync(() => {
                        validation.checkpoints = this.checkpointValues();
                        // A server normalization (such as a destination URL) can overlap a newer edit.
                        for (const [key, value] of edits) {
                            if (key === 'targetTopicChips') this.$wire.targetTopicChips = JSON.parse(value);
                            else this.$wire.formData[key] = JSON.parse(value);
                        }
                    });
                });
            }));
        },

        editableValues() {
            const values = Object.entries(this.$wire.formData).map(([key, value]) => [key, JSON.stringify(value ?? null)]);
            return Object.fromEntries([...values, ['targetTopicChips', JSON.stringify(this.$wire.targetTopicChips)]]);
        },

        revision(step) {
            const fields = stepFields[step] ?? [];
            const values = fields.map(key => this.$wire.formData[key] ?? null);
            if (step === 2) values.push(this.$wire.directCreativeId, this.$wire.creative,
                this.$wire.removeMain, this.$wire.removeReels, Object.keys(this.$wire.removedImages || {}),
                this.creativeTransfer.id, this.creativeTransfer.error);
            if (step === 4) values.push(this.$wire.targetTopicChips);
            return JSON.stringify(values);
        },

        stepRevision(step) {
            return JSON.stringify(Object.keys(stepFields).slice(0, step).map(number => this.revision(Number(number))));
        },

        checkpointValues() {
            return Object.fromEntries(Object.keys(stepFields).map(step => [step, this.revision(Number(step))]));
        },

        recordCheckpoints(step, values = this.checkpointValues()) {
            for (let number = 1; number <= step; number++) this.checkpoints[number] = values[number];
        },

        goTo(step, field = '') {
            this.navigationVersion++;
            this.queuedValidation = null;
            this.localStep = step;
            this.actionFailed = false;
            this.showServerErrors = false;
            this.clientError = '';
            this.waitingForCreative = false;
            this.focusStep(false, field);
        },

        onValidationError() {
            if (this.pendingAction === 'nextStep') return;
            this.localStep = this.$wire.currentStep;
            this.showServerErrors = true;
            this.focusStep(true);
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
            if (this.creativeTransfer.published) return;
            if (action === 'editStep') {
                if (step >= 1 && step <= this.maxStep && !['confirmSave', 'requestConfirmation'].includes(this.pendingAction)) {
                    this.goTo(step);
                }
                return;
            }
            if (this.$root.querySelector('[data-removing-media="true"]')) return;
            if (action === 'nextStep') {
                if (this.visibleStep < 6) await this.advance(this.visibleStep);
                return;
            }
            if (this.pendingAction || (action !== 'saveDraft' && this.visibleStep !== 6)) return;
            if (this.creativeTransfer.submitted && !['failed', 'cancelled'].includes(this.creativeTransfer.status)
                && (action === 'requestConfirmation' || action === 'confirmSave')) return;

            this.actionFailed = false;
            this.clientError = '';
            this.beginAction(action);
            try {
                await this.$wire.$call(action);
            } catch {
                this.actionFailed = true;
                this.focusStep(true);
            } finally {
                this.endAction();
            }
        },

        async advance(origin) {
            if (this.pendingAction && this.pendingAction !== 'nextStep') return;
            if (origin === 2 && this.$wire.formData.source_type === 'creative'
                && (['starting', 'removing'].includes(this.creativeTransfer.phase)
                    || (this.$root.querySelector('[data-ad-direct-file]') && !this.creativeTransfer.initialized))) {
                this.waitingForCreative = true;
                return;
            }
            this.actionFailed = false;
            const missing = this.missingField(origin);
            if (missing) {
                this.clientError = errors[missing];
                this.focusStep(true, missing);
                return;
            }
            if (origin < 5 && origin <= this.lastValidatedStep) {
                this.goTo(origin + 1);
                return;
            }
            this.clientError = '';
            this.showServerErrors = false;
            const revision = this.stepRevision(origin);
            if (this.validation) {
                if (this.validation.step === origin && this.validation.revision === revision) {
                    this.validation.version = this.navigationVersion;
                    this.queuedValidation = null;
                } else {
                    this.queuedValidation = { origin, version: this.navigationVersion, revision };
                }
                return;
            }

            this.localStep = origin;
            this.validation = { step: origin, version: this.navigationVersion, revision };
            this.beginAction('nextStep', origin);
            try {
                const next = await this.$wire.$call('nextStep', origin);
                const validation = this.validation;
                const current = validation.version === this.navigationVersion && this.visibleStep === origin;
                if (next === origin + 1 && !validation.edited) {
                    this.recordCheckpoints(origin, validation.checkpoints);
                    if (current) this.goTo(next);
                } else if (current && !validation.edited && !this.queuedValidation) {
                    this.localStep = this.$wire.currentStep;
                    this.showServerErrors = true;
                    this.focusStep(true);
                }
            } catch {
                if (this.validation.version === this.navigationVersion && !this.queuedValidation) {
                    this.actionFailed = true;
                    this.focusStep(true);
                }
            } finally {
                const queued = this.queuedValidation;
                this.validation = this.queuedValidation = null;
                this.endAction();
                if (queued?.version === this.navigationVersion && queued.origin === this.visibleStep
                    && queued.revision === this.stepRevision(queued.origin)) this.advance(queued.origin);
            }
        },

        beginAction(action, origin = null) {
            this.pendingAction = action;
            this.pendingOrigin = origin;
            this.busyTimer = setTimeout(() => { this.slowAction = true; }, 200);
        },

        endAction() {
            clearTimeout(this.busyTimer);
            this.slowAction = false;
            this.pendingAction = '';
            this.pendingOrigin = null;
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

        editDuration() {
            this.goTo(4, 'duration_days');
        },

        focusStep(errors = false, field = '') {
            this.$nextTick(() => requestAnimationFrame(() => {
                const section = this.$root.querySelector(`[data-ad-step="${this.visibleStep}"]`);
                const fieldTarget = field && section?.querySelector(
                    `[name="formData.${field}"], #ad-file-${field}, [data-ad-post-trigger]`
                );
                const summary = [...this.$root.querySelectorAll('.ad-error-summary, .ad-notice.ad-error')]
                    .find(element => element.getClientRects().length);
                const target = fieldTarget || (errors
                    ? section?.querySelector('[aria-invalid=true]') || summary || section?.querySelector('h2')
                    : section?.querySelector('h2'));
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

    Alpine.data('adSchedule', () => ({
        get form() { return this.$wire.formData; },
        get clock() { return this.$wire.scheduleClock; },
        get today() { return this.clock.slice(0, 10); },
        get mode() { return this.form.schedule_mode; },
        get date() { return this.mode === 'automatic' ? this.today : (this.form.start_date || ''); },
        get time() { return this.mode === 'automatic' ? this.clock.slice(11) : (this.form.start_time || ''); },
        get days() {
            const days = Number(this.form.duration_days);
            return Number.isInteger(days) && days >= 1 && days <= 90 ? days : 0;
        },
        selectMode(mode) {
            if (mode === 'scheduled' && !this.form.start_date && !this.form.start_time) {
                const localClock = new Date(this.clock + ':00Z');
                const interval = 15 * 60 * 1000;
                const suggested = new Date((Math.floor(localClock.getTime() / interval) + 1) * interval).toISOString();
                this.$wire.$set('formData.start_date', suggested.slice(0, 10), false);
                this.$wire.$set('formData.start_time', suggested.slice(11, 16), false);
            }
            this.$wire.$set('formData.schedule_mode', mode, false);
        },
        format(localDate) {
            return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Dhaka' }).format(localDate);
        },
        get startLabel() {
            if (!this.date || !this.time) return '—';
            const start = new Date(this.date + 'T' + this.time + ':00+06:00');
            return Number.isNaN(start.getTime()) ? '—' : this.format(start);
        },
        get daysLabel() { return this.days ? this.days + (this.days === 1 ? ' day' : ' days') : '—'; },
        calendarEnd(days) {
            if (!this.date || !days) return '—';
            const end = new Date(this.date + 'T00:00:00+06:00');
            if (Number.isNaN(end.getTime())) return '—';
            end.setUTCDate(end.getUTCDate() + days);
            return this.format(end);
        },
        get endLabel() {
            const savedEnd = this.$el.closest('[data-ad-builder]').dataset.adScheduleEnd;
            if (savedEnd) return this.format(new Date(savedEnd + ':00+06:00'));
            return this.calendarEnd(this.days);
        },
        get renewalEndLabel() { return this.calendarEnd(2 * this.days); },
        get combinedBudgetLabel() {
            const total = 2 * Math.round(Number(this.form.daily_budget) * 100) * this.days;
            return total > 0 ? new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(total / 100) : '—';
        },
        get budgetLabel() {
            const daily = Math.round(Number(this.form.daily_budget) * 100);
            if (!this.days || !Number.isFinite(daily) || daily <= 0) return '—';
            const format = new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' });
            return format.format(daily * this.days / 100) + ' (' + format.format(daily / 100) + ' × ' + this.days + ')';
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
