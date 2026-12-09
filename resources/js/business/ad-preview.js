const placementsByBuilder = new WeakMap();
let previewModule;

class ZulorsAdPreview extends HTMLElement {
    static observedAttributes = ['data-preview'];

    set liveData(data) {
        const signature = JSON.stringify(data);
        if (signature === this.liveSignature) return;
        this.liveSignature = signature;
        this.currentData = data;
        this.preview?.update(data);
    }

    connectedCallback() {
        const panel = this.closest('details.ad-review-preview');
        if (panel && !panel.open) {
            this.openListener = () => {
                this.mountWhenPanelOpens();
            };
            this.previewPanel = panel;
            panel.addEventListener('toggle', this.openListener);
            // Alpine and Livewire can change <details open> while reconnecting
            // this custom element. In that case the toggle event may have
            // already fired before the listener was attached.
            this.panelObserver = new MutationObserver(() => this.mountWhenPanelOpens());
            this.panelObserver.observe(panel, { attributes: true, attributeFilter: ['open'] });
            queueMicrotask(() => this.mountWhenPanelOpens());
            return;
        }
        void this.mountPreview();
    }

    mountWhenPanelOpens() {
        if (!this.previewPanel?.open) return;
        this.stopWaitingForPanel();
        void this.mountPreview();
    }

    stopWaitingForPanel() {
        this.previewPanel?.removeEventListener('toggle', this.openListener);
        this.panelObserver?.disconnect();
        this.previewPanel = null;
        this.openListener = null;
        this.panelObserver = null;
    }

    async mountPreview() {
        try {
            previewModule ??= import('./ad-preview/mount.js');
            const { mountAdPreview } = await previewModule;
            if (!this.isConnected || this.preview) return;

            const builder = this.closest('[data-ad-builder]');
            const remember = this.hasAttribute('data-remember-placement') && builder;
            this.preview = mountAdPreview(
                this.querySelector('[data-ad-preview-mount]'),
                this.currentData ?? JSON.parse(this.dataset.preview),
                JSON.parse(this.dataset.labels),
                remember ? placementsByBuilder.get(builder) : null,
                remember ? placement => placementsByBuilder.set(builder, placement) : () => {},
            );
        } catch (error) {
            const status = this.querySelector('[role="status"]');
            if (status) status.textContent = JSON.parse(this.dataset.labels).error;
            const retry = this.querySelector('[data-ad-preview-retry]');
            if (retry) {
                retry.hidden = false;
                retry.onclick = () => {
                    retry.hidden = true;
                    previewModule = null;
                    void this.connectedCallback();
                };
            }
            console.error(error);
        }
    }

    attributeChangedCallback(name, previous, value) {
        if (!value || previous === value) return;
        if (this.closest('[data-ad-builder]')) {
            queueMicrotask(() => this.dispatchEvent(new CustomEvent('ad-preview-source', { bubbles: true })));
        } else {
            this.preview?.update(JSON.parse(value));
        }
    }

    disconnectedCallback() {
        this.stopWaitingForPanel();
        this.preview?.destroy();
        this.preview = null;
    }
}

customElements.define('zulors-ad-preview', ZulorsAdPreview);
