import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath } from 'node:url';

export default defineConfig({
    envFile: false,
    plugins: [vue()],
    resolve: { alias: {
        '@': fileURLToPath(new URL('../../resources/js/spa', import.meta.url)),
        '@M': fileURLToPath(new URL('../../resources/js/spa/apps/mobile', import.meta.url)),
        '@D': fileURLToPath(new URL('../../resources/js/spa/apps/desktop', import.meta.url)),
    } },
    test: { environment: 'node', include: ['tests/vue/creator-profile-menu.test.js'] },
});
