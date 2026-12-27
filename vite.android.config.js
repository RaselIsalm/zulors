import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import base from './vite.config.js';

export default defineConfig({
    base: '/__zulors_app__/', publicDir: false,
    define: { __VUE_I18N_LEGACY_API__: false, __INTLIFY_PROD_DEVTOOLS__: false },
    plugins: [tailwindcss(), vue({ template: { compilerOptions: { isCustomElement: tag => tag.startsWith('swiper-') } } })],
    resolve: { alias: { '@/kernel/vue/components/icons/SvgIcon.vue': new URL('./resources/js/spa/kernel/vue/components/icons/PackagedSvgIcon.vue', import.meta.url).pathname, '@/kernel/websockets/index.js': new URL('./resources/js/spa/kernel/websockets/lazy.js', import.meta.url).pathname, '@/kernel/services/sounds/index.js': new URL('./resources/js/spa/kernel/services/sounds/lazy.js', import.meta.url).pathname, '@/kernel/services/axios/index.js': new URL('./resources/js/spa/kernel/services/axios/lazy.js', import.meta.url).pathname, ...base.resolve.alias } },
    build: {
        target: base.build.target, outDir: 'android/LocalAndroidPreview/build/packaged-web',
        manifest: 'manifest.json', emptyOutDir: true,
        rollupOptions: { input: [
            'resources/js/spa/apps/mobile/bootstrap/packaged.js',
            'resources/fonts/stylesheet.css',
            'resources/css/spa/apps/mobile/main.css',
            'resources/css/spa/apps/mobile/dark/main.css'
        ] }
    }
});
