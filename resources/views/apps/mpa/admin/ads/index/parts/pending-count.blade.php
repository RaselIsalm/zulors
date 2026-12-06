<a class="block py-2 font-semibold" data-campaign-pending-count href="{{ route('admin.ads.index', ['type' => 'in_review']) }}"
    x-data="{
        pending: @js(app(\App\Services\Ad\CampaignLifecycle::class)->pendingCount()),
        timer: null,
        refreshing: false,
        async refresh(force = false) {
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
                const results = document.querySelector('[data-campaign-review-results]');
                if ((!changed && !force) || !results || results.contains(document.activeElement)) return;
                const page = await fetch(location.href, { cache: 'no-store' });
                if (!page.ok || page.redirected || results.contains(document.activeElement)) return;
                const next = new DOMParser().parseFromString(await page.text(), 'text/html').querySelector('[data-campaign-review-results]');
                if (next) results.replaceWith(next);
            } catch {} finally { this.refreshing = false; }
        },
        init() { this.timer = setInterval(() => this.refresh(), 15000); },
        destroy() { clearInterval(this.timer); }
    }" x-on:visibilitychange.document="refresh()" x-on:focus.window="refresh()" x-on:campaign:review-changed.window="refresh(true)">
    {{ __('Pending Campaigns') }} <span aria-live="polite" x-text="pending"></span>
</a>
