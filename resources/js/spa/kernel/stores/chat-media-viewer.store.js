import { defineStore } from 'pinia';

export const useChatMediaViewerStore = defineStore('chat_media_viewer_store', {
    state: () => ({
        viewerData: null,
    }),
    actions: {
        open(viewerData = null) {
            if(! viewerData?.media?.sourceUrl) return false;

            this.viewerData = viewerData;
            return true;
        },
        close() {
            this.viewerData = null;
        },
    },
});

