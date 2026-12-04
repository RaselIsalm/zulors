window.addEventListener('alpine:init', () => {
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
        get daysLabel() { return this.days ? this.days + (this.days === 1 ? ' day' : ' days') : '—'; },
        get renewalEndLabel() {
            if (!this.date || !this.days) return '—';
            const end = new Date(this.date + 'T00:00:00+06:00');
            if (Number.isNaN(end.getTime())) return '—';
            end.setUTCDate(end.getUTCDate() + 2 * this.days);
            return this.format(end);
        },
        get combinedBudgetLabel() {
            const daily = Number(this.form.daily_budget);
            return this.days && daily > 0 ? new Intl.NumberFormat(undefined, {style: 'currency', currency: 'USD'}).format(2 * daily * this.days) : '—';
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
        get endLabel() {
            const savedEnd = this.$el.closest('[data-ad-builder]').dataset.adScheduleEnd;
            if (savedEnd) return this.format(new Date(savedEnd + ':00+06:00'));
            if (!this.date || !this.days) return '—';
            const end = new Date(this.date + 'T00:00:00+06:00');
            if (Number.isNaN(end.getTime())) return '—';
            end.setUTCDate(end.getUTCDate() + this.days);
            return this.format(end);
        },
        get budgetLabel() {
            const daily = Math.round(Number(this.form.daily_budget) * 100);
            if (!this.days || !Number.isFinite(daily) || daily <= 0) return '—';
            const format = new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' });
            return format.format(daily * this.days / 100) + ' (' + format.format(daily / 100) + ' × ' + this.days + ')';
        },
    }));

});
