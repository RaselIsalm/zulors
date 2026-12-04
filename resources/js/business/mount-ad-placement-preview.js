import { createApp } from 'vue';
import AdPlacementPreview from './AdPlacementPreview.vue';

export function mountPlacementPreview(element, props) {
    const app = createApp(AdPlacementPreview, props);
    app.mount(element);
    return () => app.unmount();
}
