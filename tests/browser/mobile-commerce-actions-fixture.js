import { createApp, h } from 'vue';
import Toolbar from '@M/components/layout/Toolbar.vue';
import CommerceHeaderActions from '@M/components/layout/CommerceHeaderActions.vue';
import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

const kind = new URLSearchParams(window.location.search).get('kind') === 'job' ? 'job' : 'market';
const messages = {
	'labels.more': 'More',
	'market.nav_menu.create_product.title': 'Create product',
	'market.nav_menu.create_product.description': 'Create a new product and start selling.',
	'market.nav_menu.bookmarks.title': 'Bookmarks',
	'market.nav_menu.bookmarks.description': 'View your saved product bookmarks.',
	'job.nav_menu.create_job.title': 'Create job',
	'job.nav_menu.create_job.description': 'Create a new job listing on your business account.',
	'job.nav_menu.bookmarks.title': 'Bookmarks',
	'job.nav_menu.bookmarks.description': 'View your saved job bookmarks.',
};

const app = createApp({
	render: () => h(Toolbar, { title: kind === 'job' ? 'Jobs' : 'Market' }, {
		default: () => h(CommerceHeaderActions, { kind }),
	}),
});

app.component('SvgIcon', SvgIcon);
app.component('RouterLink', {
	props: { to: { type: Object, required: true } },
	setup(props, { slots }) {
		return () => h('a', {
			href: props.to.name === 'saved_jobs' ? '/saved/jobs' : '/saved/products',
		}, slots.default?.());
	},
});
app.directive('outside-click', {});
app.config.globalProperties.$t = (key) => messages[key] || key;
app.config.globalProperties.$config = (key) => key === 'features.business_accounts.enabled';
app.config.globalProperties.$getRoute = (name) => name === 'business_jobs_create'
	? '/business/jobs/create'
	: '/business/market/create';
window.mobileCommerceErrors = [];
app.config.errorHandler = (error) => window.mobileCommerceErrors.push(error.message);
app.mount('#app');
