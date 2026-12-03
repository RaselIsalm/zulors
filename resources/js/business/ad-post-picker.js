window.addEventListener('alpine:init', () => {
    Alpine.data('adPostPicker', () => ({
        posts: [],
        search: '',
        sort: 'recent',
        page: 0,
        hasMore: false,
        loading: false,
        waitingForStep: false,
        browsingError: false,
        selectionError: '',
        pendingPost: null,
        removing: false,
        removeError: false,
        debounce: null,
        request: 0,
        viewportListener: null,
        removeInterceptors: [],

        init() {
            this.removeInterceptors = ['browseBoostPosts', 'chooseBoostPost', 'clearBoostPostSelection'].map(action =>
                this.$wire.$interceptRequest(action, ({ onError }) => {
                    onError(({ response, preventDefault }) => {
                        if (response.status !== 419) preventDefault();
                    });
                })
            );
        },

        openPicker(stepPending) {
            this.waitingForStep = stepPending;
            this.$refs.dialog.showModal();
            if (window.visualViewport) {
                const viewport = window.visualViewport;
                const dialog = this.$refs.dialog;
                this.viewportListener = () => {
                    dialog.style.setProperty('--ad-post-viewport-height', `${viewport.height}px`);
                    dialog.style.setProperty('--ad-post-viewport-bottom', `${Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop)}px`);
                };
                this.viewportListener();
                viewport.addEventListener('resize', this.viewportListener);
                viewport.addEventListener('scroll', this.viewportListener);
            }
            const focus = !stepPending && matchMedia('(min-width: 768px) and (pointer: fine)').matches
                ? this.$refs.search
                : this.$refs.title;
            focus.focus();
            this.search = '';
            this.sort = 'recent';
            this.selectionError = '';
            if (stepPending) {
                this.posts = [];
                this.loading = true;
                this.browsingError = false;
                this.hasMore = false;
            } else {
                this.refreshPosts();
            }
        },

        syncPicker(stepPending, step, source) {
            if (!this.$refs.dialog?.open) return;
            if (step !== 2 || source !== 'post') {
                this.$refs.dialog.close();
                return;
            }
            if (this.waitingForStep && !stepPending) {
                this.waitingForStep = false;
                this.refreshPosts();
            }
        },

        closePicker() {
            if (this.pendingPost !== null) return;
            this.$refs.dialog.close();
        },

        pickerClosed() {
            if (this.$refs.dialog.open) return;
            clearTimeout(this.debounce);
            this.waitingForStep = false;
            this.request++;
            this.clearViewportListener();
            this.focusTrigger();
        },

        focusTrigger(root = this.$root) {
            this.$nextTick(() => requestAnimationFrame(() => {
                root?.querySelector('[data-ad-post-trigger]')?.focus({ preventScroll: true });
            }));
        },

        clearViewportListener() {
            if (!this.viewportListener) return;
            window.visualViewport.removeEventListener('resize', this.viewportListener);
            window.visualViewport.removeEventListener('scroll', this.viewportListener);
            this.viewportListener = null;
        },

        refreshPosts(delay = 0) {
            clearTimeout(this.debounce);
            const request = ++this.request;
            this.posts = [];
            this.page = 0;
            this.hasMore = false;
            this.loading = true;
            this.browsingError = false;
            this.$refs.results.scrollTop = 0;

            if (delay) {
                this.debounce = setTimeout(() => this.fetchPosts(1, request), delay);
            } else {
                this.fetchPosts(1, request);
            }
        },

        updateSearch(value, delay = 250) {
            this.search = value;
            this.refreshPosts(delay);
        },

        loadMore() {
            if (this.loading || this.pendingPost !== null) return;
            this.fetchPosts(this.page + 1, ++this.request);
        },

        async fetchPosts(page, request) {
            this.loading = true;
            this.browsingError = false;
            try {
                const result = await this.$wire.browseBoostPosts(this.search.trim(), this.sort, page);
                if (request !== this.request || !this.$refs.dialog?.open) return;

                const seen = new Set(this.posts.map(post => post.id));
                this.posts = [...this.posts, ...result.posts.filter(post => !seen.has(post.id))];
                this.hasMore = result.hasMore;
                this.page = page;
            } catch {
                if (request === this.request) this.browsingError = true;
            } finally {
                if (request === this.request) this.loading = false;
            }
        },

        async selectPost(post) {
            if (this.pendingPost !== null) return;
            this.pendingPost = post.id;
            this.selectionError = '';
            try {
                if (await this.$wire.chooseBoostPost(post.id)) {
                    this.$refs.dialog.close();
                } else {
                    this.selectionError = 'unavailable';
                }
            } catch {
                this.selectionError = 'retry';
            } finally {
                this.pendingPost = null;
            }
        },

        async removePost() {
            if (this.removing) return;
            const picker = this.$root;
            this.removing = true;
            this.removeError = false;
            try {
                await this.$wire.clearBoostPostSelection();
            } catch {
                this.removeError = true;
            } finally {
                this.removing = false;
                this.focusTrigger(picker);
            }
        },

        destroy() {
            clearTimeout(this.debounce);
            this.request++;
            this.clearViewportListener();
            this.removeInterceptors.forEach(remove => remove());
        },
    }));
});
