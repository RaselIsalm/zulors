const selectedPlacements = new WeakMap();

window.addEventListener('alpine:init', () => {
    Alpine.data('adPlacementPreview', (ad, placements, labels) => {
        let dispose;
        let destroyed = false;

        return {
            mounted: false,
            failed: false,
            async init() {
                try {
                    const { mountPlacementPreview } = await import('./mount-ad-placement-preview.js');
                    if (destroyed) return;

                    const builder = this.$el.closest('[data-ad-builder]');
                    dispose = mountPlacementPreview(this.$refs.stage, {
                        ad, placements, labels,
                        initialPlacement: selectedPlacements.get(builder),
                        remember: placement => { if (builder) selectedPlacements.set(builder, placement); },
                    });
                    this.mounted = true;
                } catch (error) {
                    if (destroyed) return;
                    this.failed = true;
                    console.error('Could not initialize the campaign preview.', error);
                }
            },
            destroy() {
                destroyed = true;
                dispose?.();
            },
        };
    });
});
