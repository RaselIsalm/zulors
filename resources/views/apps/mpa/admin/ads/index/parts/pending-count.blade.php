<a class="mb-4 block rounded-xl border border-bord-pr bg-fill-qt px-4 py-3 font-semibold text-lab-pr hover:text-brand-900" data-campaign-pending-count href="{{ route('admin.ads.index', ['type' => 'in_review']) }}"
    x-data="{
        pending: @js(app(\App\Services\Ad\CampaignLifecycle::class)->pendingCount()),
        timer: null,
        refreshing: false,
        stale: false,
        async refresh(force = false) {
            this.stale ||= force;
            if (document.hidden || this.refreshing) return;
            this.refreshing = true;
            try {
                const response = await fetch(@js(route('admin.ads.pending')), {
                    headers: { Accept: 'application/json' }, cache: 'no-store'
                });
                if (!response.ok || response.redirected) return;
                const { count } = await response.json();
                const changed = count !== this.pending;
                this.pending = count;
                this.stale ||= changed || force;
                const results = document.querySelector('[data-campaign-review-results]');
                if (!this.stale || !results || results.contains(document.activeElement)
                    || results.querySelector('[data-campaign-bulk-approval][data-selection-active]')) return;
                this.stale = false;
                location.reload();
            } catch {} finally { this.refreshing = false; }
        },
        init() { this.timer = setInterval(() => this.refresh(), 15000); },
        destroy() { clearInterval(this.timer); }
    }" x-on:visibilitychange.document="refresh()" x-on:focus.window="refresh()" x-on:campaign:review-changed.window="refresh(true)">
    {{ __('Pending Campaigns') }} <span aria-live="polite" x-text="pending"></span>
</a>
