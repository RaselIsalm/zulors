<section class="mb-6 rounded-3xl border border-bord-pr bg-bg-pr p-5 sm:p-6" x-data="postTestReactions">
    <form action="{{ route('admin.posts.test-reactions.store', $postData->id) }}" method="POST" x-ref="form" x-on:submit.prevent="submit">
        @csrf
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:max-w-60">
                <label class="mb-2 block font-semibold" for="post-test-reaction-target">{{ __('admin/posts.test_reactions.target') }}</label>
                <input id="post-test-reaction-target" class="w-full rounded-xl border border-bord-pr bg-fill-qt px-4 py-2" type="number"
                    name="target" min="1" max="2147483647" step="1" value="4000" required x-bind:disabled="busy">
            </div>
            <button class="rounded-full bg-fill-sc px-4 py-2 font-semibold text-brand-900 disabled:opacity-50" type="submit" disabled
                x-bind:disabled="busy || refreshing">
                {{ __('admin/posts.test_reactions.add') }}
            </button>
        </div>
    </form>
    <div class="mt-3 text-sm text-lab-sc" aria-live="polite">
        <p x-show="total !== null">{{ __('admin/posts.test_reactions.current') }} <strong x-text="format(total)"></strong></p>
        <p x-text="message"></p>
        <p x-text="error" class="text-red-600"></p>
    </div>
</section>

<script>
    document.addEventListener('alpine:init', () => {
        const statusUrl = @js(route('admin.posts.test-reactions.show', $postData->id));
        const labels = @js(__('admin/posts.test_reactions'));

        Alpine.data('postTestReactions', () => ({
            run: null,
            total: null,
            error: '',
            saving: false,
            refreshing: false,
            timer: null,

            get busy() {
                return this.saving || this.run?.status === 'pending';
            },

            get message() {
                if (!this.run) return '';
                if (this.run.status !== 'completed') return labels[this.run.status] ?? '';

                const result = labels.completed.replace(':added', this.format(this.run.added))
                    .replace(':total', this.format(this.run.total));

                return this.run.total < this.run.target
                    ? `${result} ${labels.shortage.replace(':target', this.format(this.run.target))}`
                    : result;
            },

            format(value) {
                return Number(value).toLocaleString();
            },

            init() {
                this.refresh();
                this.timer = setInterval(() => {
                    if (this.run?.status === 'pending') this.refresh();
                }, 2000);
            },

            destroy() {
                clearInterval(this.timer);
            },

            async refresh() {
                if (this.saving || this.refreshing) return;
                this.refreshing = true;
                try {
                    const response = await fetch(statusUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (!response.ok) throw new Error(labels.unavailable);
                    const data = await response.json();
                    if (!this.saving) {
                        this.run = data.run;
                        this.total = data.current_total;
                        if (this.error === labels.unavailable) this.error = '';
                    }
                } catch {
                    this.error = labels.unavailable;
                } finally {
                    this.refreshing = false;
                }
            },

            async submit() {
                if (this.busy || this.refreshing) return;
                const form = this.$refs.form;
                const body = new FormData(form);
                this.saving = true;
                this.error = '';
                try {
                    const response = await fetch(form.action, { method: 'POST', headers: { Accept: 'application/json' }, body });
                    if (response.ok) {
                        this.run = (await response.json()).run;
                    } else if (response.status === 409 || response.status === 422) {
                        const data = await response.json();
                        this.error = data.errors?.target?.[0] ?? data.message;
                    } else {
                        this.error = labels.unavailable;
                    }
                } catch {
                    this.error = labels.unavailable;
                } finally {
                    this.saving = false;
                    this.refresh();
                }
            },
        }));
    });
</script>
