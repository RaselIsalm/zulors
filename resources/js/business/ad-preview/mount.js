import { createApp, h, shallowRef } from 'vue';
import AdPlacementPreview from './AdPlacementPreview.vue';

let previewCount = 0;

export function mountAdPreview(element, initialData, labels, initialPlacement, onPlacement) {
    const data = shallowRef(initialData);
    const app = createApp({
        render: () => h(AdPlacementPreview, { data: data.value, labels, initialPlacement, onPlacement }),
    });
    app.config.idPrefix = `ad-preview-${++previewCount}`;
    app.config.globalProperties.$t = key => labels[key] ?? key;
    app.mount(element);

    return {
        update: value => { data.value = value; },
        destroy: () => app.unmount(),
    };
}
