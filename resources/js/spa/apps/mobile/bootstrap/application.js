import '@M/bootstrap/initialization/index.js';

import { createApp, defineAsyncComponent } from 'vue';
import { createI18n } from 'vue-i18n';
import { createPinia } from 'pinia';

import outsideClickDirective from '@/kernel/vue/directives/click.outside.js';
import longPressDirective from '@/kernel/vue/directives/long.press.js';

import { postDeleteListener } from '@/kernel/vue/plugins/pinia/post/delete-listener.js';

import ZulorsMobile from '@M/bootstrap/boot/ZulorsMobile.vue';
import Router from '@M/router/index.js';
import { installNativeBackBridge } from '@M/core/services/native-back/index.js';
import { deferStartupTask, markStartupEvent } from '@/kernel/services/startup/index.js';
import { installPerformanceMonitoring, installRouterPerformance } from '@/kernel/services/performance/index.js';

import globalProperties from '@/kernel/vue/plugins/global.properties.js';
import globalHelpers from '@M/core/global/global.helpers.js';
import LanguageMessages from '@/lang/index.js';
import { installViewportKeyboardGuard } from '@/kernel/vue/composables/input/index.js';
import { installAppLifecycleState } from '@/kernel/services/app-lifecycle-state.js';

if(/\bZulors(Android|Local)App\b/.test(navigator.userAgent)) {
    document.documentElement.classList.add('zulors-android-app');
}

const Application = createApp(ZulorsMobile);

installPerformanceMonitoring();
installRouterPerformance(Router);

installViewportKeyboardGuard();

Application.directive('outside-click', outsideClickDirective);
Application.directive('longpress', longPressDirective);

function humanizeI18nKey(key) {
    return String(key)
        .split('.')
        .pop()
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (letter) => {
            return letter.toUpperCase();
        });
}

function normalizeI18nOutput(value, key) {
    if(typeof value !== 'string') {
        return value;
    }

    const output = value.trim();
    const rawKeyPattern = /^[a-z][a-z0-9_]*(\.[a-zA-Z0-9_]+)+$/;

    if((key && output === key) || rawKeyPattern.test(output)) {
        return humanizeI18nKey(output);
    }

    return value;
}

function initializeI18n() {
    const messages = LanguageMessages.startupMessages();
    const locale = LanguageMessages.langLocale || 'en';

    return createI18n({
        locale: locale,
        warnHtmlInMessage: false,
        warnHtmlMessage: false,
        legacy: false,
        globalInjection: true,
        fallbackLocale: 'en',
        missingWarn: false,
        fallbackWarn: false,
        missing: (locale, key) => {
            return humanizeI18nKey(key);
        },
        postTranslation: (value, key) => {
            return normalizeI18nOutput(value, key);
        },
        messages: {
            en: messages || {},
            [locale]: messages || {}
        }
    });
}

markStartupEvent('application_script_loaded', {
    variant: 'mobile'
});

const ZulorsI18n = initializeI18n();
const rawTranslate = ZulorsI18n.global.t.bind(ZulorsI18n.global);
const translate = (...args) => {
    return normalizeI18nOutput(rawTranslate(...args), args[0]);
};

window.__t = translate;

const PiniaInstance = createPinia();
PiniaInstance.use(postDeleteListener);

Application.use(globalProperties);
Application.use(PiniaInstance);
Application.use(Router);
Application.use(globalHelpers);
Application.use(ZulorsI18n);
Application.config.globalProperties.$t = translate;

installNativeBackBridge(Router);
installAppLifecycleState(Router, 'mobile');

window.__zulorsNavigateToNotificationTarget = (rawUrl) => {
	try {
		const target = new URL(String(rawUrl || ''), window.location.origin);
		if(target.origin !== window.location.origin || !target.pathname.startsWith('/')) return false;
		Router.push(`${target.pathname}${target.search}${target.hash}`);
		return true;
	}
	catch(error) {
		return false;
	}
};

if('serviceWorker' in navigator) {
	navigator.serviceWorker.addEventListener('message', (event) => {
		if(event.data?.type !== 'zulors:navigate-notification-target') return;

		const handled = Boolean(window.__zulorsNavigateToNotificationTarget?.(event.data.url));
		event.ports?.[0]?.postMessage({ handled });
	});
}

Application.component('Border', defineAsyncComponent(() => {
    return import("@/kernel/vue/components/general/Border.vue");
}));

Application.component('VerificationBadge', defineAsyncComponent(() => {
    return import("@/kernel/vue/components/general/badges/VerificationBadge.vue");
}));

Application.component('Name', defineAsyncComponent(() => {
    return import("@M/components/people/Name.vue");
}));

Application.component('SvgIcon', defineAsyncComponent(() => {
    return import("@/kernel/vue/components/icons/SvgIcon.vue");
}));

Application.component('PrimaryTransition', defineAsyncComponent(() => {
    return import("@M/components/general/transitions/PrimaryTransition.vue");
}));

Application.component('FileFormatIcon', defineAsyncComponent(() => {
    return import("@/kernel/vue/components/icons/FileFormatIcon.vue");
}));

Application.component('PrimaryDotsAnimation', defineAsyncComponent(() => {
    return import("@M/components/general/animations/PrimaryDotsAnimation.vue");
}));

Application.component('PrimarySpinAnimation', defineAsyncComponent(() => {
    return import("@M/components/general/animations/PrimarySpinAnimation.vue");
}));

Application.mount("#zulors-mobile-app");
markStartupEvent('vue_mounted', {
    variant: 'mobile'
});

Router.isReady().then(() => {
    markStartupEvent('router_ready', {
        variant: 'mobile',
        route: Router.currentRoute.value?.name ?? null
    });
}).catch((error) => {
    markStartupEvent('router_ready_failed', {
        variant: 'mobile',
        message: String(error?.message ?? 'unknown')
    });
});

deferStartupTask(() => {
    LanguageMessages.hydrateI18n(ZulorsI18n)
        .then((meta) => {
            markStartupEvent('translations_hydrated', {
                variant: 'mobile',
                source: meta?.source ?? 'unknown',
                serverTiming: meta?.serverTiming ?? null,
                cacheHeader: meta?.cacheHeader ?? null
            });
        })
        .catch(() => {
            //
        });
}, 120);
