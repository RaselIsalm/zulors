import 'core-js/es/object/has-own.js';

import '../alpinejs/confirm.modal.js';

import '../alpinejs/components/code.js';
import './ad-post-picker.js';
import './ad-builder.js';
import './marketplace-images.js';
import './campaign-creatives.js';
import './campaign-media-library.js';
import './ad-preview.js';
import './ad-creative-transfer.js';
import { listenForCampaignStatus } from '../mpa/campaign-realtime.js';

import {
	BusinessPageCache,
	getBusinessNavigationTarget,
	isBusinessUnsavedFormPath,
	isOneShotBusinessPath,
	shouldInterceptBusinessClick,
	canPrefetchBusinessPage,
	getCampaignEditorKind,
	shouldConfirmBusinessFormNavigation,
} from './navigation-policy.js';
import { afterBusinessLivewireInitialization, hasBusinessFormChanges } from './unsaved-form.js';

const BUSINESS_PREFETCH_LIMIT = 2;
const CAMPAIGN_CREATE_PATH = '/business/ads/create';
const CAMPAIGN_OPEN_DIALOGS = '.campaign-dialog[open], [data-campaign-status-dialog][open]';
const businessPageCache = new BusinessPageCache();
const pendingBusinessPageRequests = new Map();
const businessPrefetchQueue = [];
let activeBusinessPrefetches = 0;
let activeBusinessNavigationRequest = null;
let businessNavigationSequence = 0;
let businessHistoryIndex = 0;
let businessPageTitleBase = document.title;
let activeBusinessPagePathname = window.location.pathname;
let revertingCancelledBusinessPop = false;
let campaignNavigationPending = false;
let businessApexChartsPromise = null;
const businessFormBaselines = new Map();
let businessFormMediaBaseline = '';
let businessFormBaselineReady = false;

class BusinessPageError extends Error {
	constructor(message, status, redirect = null) {
		super(message);
		this.status = status;
		this.redirect = redirect;
	}
}

function getBusinessCacheKey(path) {
	const targetUrl = new URL(path, window.location.origin);
	return `${targetUrl.pathname}${targetUrl.search}`;
}

function isBusinessOneShotPath(path) {
	return isOneShotBusinessPath(new URL(path, window.location.origin).pathname);
}

function resolveBusinessTabName(pathname) {
	if(pathname === '/business' || pathname === '/business/') return 'overview';
	if(pathname.startsWith('/business/market/')) return 'marketplace';
	if(pathname === '/business/market') return 'marketplace';
	if(pathname.startsWith('/business/jobs/')) return 'jobs';
	if(pathname === '/business/jobs') return 'jobs';
	if(pathname.startsWith('/business/wallet')) return 'wallet';
	if(pathname.startsWith('/business/ads')) return 'campaign';
	if(pathname.startsWith('/business/settings')) return 'settings';
	if(pathname === '/document/help-center') return 'help';

	return 'overview';
}

function isBusinessMoreTab(tabName) {
	return ['campaign', 'settings', 'help'].includes(tabName);
}

function getBusinessTabLabel(tabName) {
	const items = [...document.querySelectorAll('[data-business-tab]')];
	const item = items.find(candidate => candidate.dataset.businessTab === tabName);

	if(! item) {
		return '';
	}

	return item.getAttribute('aria-label') || item.textContent.trim().replace(/\s+/g, ' ');
}

function getBusinessPageLabel(path, documentToRead = document, preferredLabel = '') {
	if(preferredLabel) {
		return preferredLabel;
	}

	const pathname = new URL(path, window.location.origin).pathname;
	const tabName = resolveBusinessTabName(pathname);

	if(pathname === '/document/help-center') {
		return documentToRead.querySelector('.document-container h1')?.textContent.trim()
			|| getBusinessTabLabel('help')
			|| 'Help';
	}

	if(isBusinessOneShotPath(pathname) && !isBusinessUnsavedFormPath(pathname)) {
		if(pathname.includes('/market/')) return getBusinessTabLabel('marketplace') || 'Create Product';
		if(pathname.includes('/jobs/')) return getBusinessTabLabel('jobs') || 'Create Job';
	}

	if(isBusinessUnsavedFormPath(pathname)) {
		const createHeading = documentToRead.querySelector('[data-business-refresh-region] h1, [data-business-refresh-region] h2')?.textContent.trim();
		if(createHeading) return createHeading;
		return pathname.includes('/market/') ? 'Create Product' : 'Create Job';
	}

	const mobileTitle = documentToRead.querySelector('.business-mobile-topbar .flex-1 span')?.textContent.trim();
	return mobileTitle || getBusinessTabLabel(tabName) || 'Business Account';
}

function setBusinessDocumentTitle(label, responseTitle = '') {
	const prefix = label ? `${label} · ` : '';
	const baseTitle = responseTitle && responseTitle.startsWith(prefix)
		? responseTitle.slice(prefix.length)
		: (responseTitle && responseTitle !== businessPageTitleBase ? responseTitle : businessPageTitleBase);

	document.title = label ? `${label} · ${baseTitle}` : baseTitle;
}

function resolveInlinePageScript(source) {
	let immediate = source.replace(/\bconst\s+alpineComponent\s*=/g, 'window.alpineComponent =');
	let deferredChart = '';
	const loadStart = immediate.search(/window\.addEventListener\(\s*(['"])load\1\s*,\s*\(\)\s*=>\s*\{/);

	if(loadStart >= 0) {
		const prefix = immediate.slice(loadStart);
		const handlerStart = prefix.indexOf('{') + 1;
		const handlerEnd = prefix.lastIndexOf('});');

		if(handlerStart > 0 && handlerEnd >= handlerStart) {
			deferredChart = prefix.slice(handlerStart, handlerEnd);
			deferredChart = deferredChart.replace(
				'new ApexCharts(document.querySelector("#chart"), {',
				'window.__businessActiveChart = new ApexCharts(document.querySelector("#chart"), {'
			);
			immediate = immediate.slice(0, loadStart);
		}
	}

	const alpineInitMatch = immediate.match(/window\.addEventListener\(\s*(['"])alpine:init\1\s*,\s*\(\)\s*=>\s*\{/);

	if(alpineInitMatch) {
		const eventStart = immediate.indexOf(alpineInitMatch[0]);
		const handlerStart = eventStart + alpineInitMatch[0].length;
		const handlerEnd = immediate.lastIndexOf('});');

		if(handlerEnd >= handlerStart) {
			immediate = `${immediate.slice(0, eventStart)}(() => {${immediate.slice(handlerStart, handlerEnd)}})();`;
		}
	}

	return { immediate, deferredChart };
}

function executeBusinessInlineScript(source) {
	if(! source.trim()) {
		return;
	}

	const script = document.createElement('script');
	script.textContent = source;
	document.head.append(script);
	script.remove();
}

function ensureBusinessApexCharts() {
	if(window.ApexCharts) {
		return Promise.resolve();
	}

	if(! businessApexChartsPromise) {
		businessApexChartsPromise = import('../mpa/apexcharts.js')
			.catch(error => {
				businessApexChartsPromise = null;
				throw error;
			});
	}

	return businessApexChartsPromise;
}

function runBusinessPageScripts(page) {
	for(const source of page.scripts || []) {
		const { immediate, deferredChart } = resolveInlinePageScript(source);
		executeBusinessInlineScript(immediate);

		if(deferredChart) {
			ensureBusinessApexCharts()
				.then(() => executeBusinessInlineScript(`(() => {${deferredChart}})();`))
				.catch(error => console.warn('Business page chart could not be loaded.', error));
		}
	}
}

function extractPageContent(region, { help = false } = {}) {
	const scriptNodes = [...region.querySelectorAll('script')];
	const scripts = scriptNodes
		.filter(script => !script.src && script.type !== 'application/ld+json')
		.map(script => script.textContent)
		.filter(source => source.trim() !== '');

	scriptNodes.forEach(script => script.remove());

	if(help) {
		return {
			content: `<div class="business-help-content">${region.innerHTML}</div>`,
			scripts,
		};
	}

	return { content: region.innerHTML, scripts };
}

function getPageChrome(documentToRead) {
	const selectors = {
		header: 'main > header',
		sidebar: 'main > aside',
		mobile: '.business-mobile',
	};
	const chrome = {};

	for(const [name, selector] of Object.entries(selectors)) {
		const element = documentToRead.querySelector(selector);
		chrome[name] = element ? element.outerHTML : null;
	}

	return chrome;
}

function parseBusinessPage(html, path, preferredLabel = '') {
	const parsedDocument = new DOMParser().parseFromString(html, 'text/html');
	const pathname = new URL(path, window.location.origin).pathname;
	const businessRegion = parsedDocument.querySelector('[data-business-refresh-region]');
	const helpRegion = pathname === '/document/help-center'
		? parsedDocument.querySelector('.document-container')
		: null;
	const region = businessRegion || helpRegion;

	if(! region) {
		return null;
	}

	const isHelp = Boolean(helpRegion && !businessRegion);
	const editorShell = parsedDocument.body.hasAttribute('data-business-editor-shell');
	const { content, scripts } = extractPageContent(region, { help: isHelp });
	const label = editorShell
		? businessRegion.querySelector('h1')?.textContent.trim()
		: getBusinessPageLabel(path, parsedDocument, preferredLabel);

	return {
		kind: isHelp ? 'help' : 'business',
		content,
		scripts,
		label: label || getBusinessPageLabel(path, parsedDocument, preferredLabel),
		title: parsedDocument.title || businessPageTitleBase,
		chrome: isHelp || editorShell ? null : getPageChrome(parsedDocument),
		editorShell,
		editorMobileCreate: editorShell ? parsedDocument.querySelector('[data-editor-mobile-create]')?.innerHTML : null,
		path,
		autoRefresh: isHelp ? 'off' : (parsedDocument.body.dataset.businessAutoRefresh || 'off'),
	};
}

function captureCurrentBusinessPage(path = `${window.location.pathname}${window.location.search}${window.location.hash}`) {
	const region = document.querySelector('[data-business-refresh-region]');

	if(! region) {
		return null;
	}

	const { content, scripts } = extractPageContent(region.cloneNode(true));
	const label = getBusinessPageLabel(path);

	return {
		kind: 'business',
		content,
		scripts,
		label,
		title: document.title,
		chrome: getPageChrome(document),
		autoRefresh: document.body.dataset.businessAutoRefresh || 'off',
	};
}

function replaceShellElement(selector, html) {
	const currentElement = document.querySelector(selector);

	if(! currentElement || ! html) {
		return;
	}

	const parsed = new DOMParser().parseFromString(html, 'text/html');
	const nextElement = parsed.body.firstElementChild;

	if(nextElement) {
		currentElement.replaceWith(nextElement);
	}
}

function activateBusinessNavigation(path) {
	const pathname = new URL(path, window.location.origin).pathname;
	const tabName = resolveBusinessTabName(pathname);
	const moreActive = isBusinessMoreTab(tabName);

	for(const item of document.querySelectorAll('[data-business-tab]')) {
		const itemTab = item.dataset.businessTab;
		const isActive = itemTab === tabName || (itemTab === 'more' && moreActive);
		item.classList.toggle('business-mobile-nav-item-active', isActive);
		item.classList.toggle('business-mobile-more-item-active', isActive && item.classList.contains('business-mobile-more-item'));

		if(item.closest('aside')) {
			item.classList.toggle('sidenav-active', isActive);
			item.classList.toggle('sidenav-inactive', !isActive);
		}
	}

	const moreToggle = document.querySelector('#business-more-toggle');
	if(moreToggle) moreToggle.checked = false;
}

function updateBusinessChrome(page, path) {
	if(page.chrome) {
		replaceShellElement('main > header', page.chrome.header);
		replaceShellElement('main > aside', page.chrome.sidebar);
		replaceShellElement('.business-mobile', page.chrome.mobile);
	}
	else if(page.editorShell) {
		document.querySelectorAll('.business-mobile-topbar [data-business-create-action], .business-mobile-topbar [data-campaign-create]')
			.forEach(element => element.remove());
		if(page.editorMobileCreate) {
			document.querySelector('.business-mobile-topbar .business-mobile-avatar')
				?.insertAdjacentHTML('beforebegin', page.editorMobileCreate);
		}
	}
	else {
		document.querySelectorAll('[data-business-create-action]').forEach(element => element.remove());
	}

	document.body.dataset.businessAutoRefresh = page.autoRefresh || 'off';
	activateBusinessNavigation(path);

	const mobileTitle = document.querySelector('.business-mobile-topbar .flex-1 span');
	if(mobileTitle) mobileTitle.textContent = page.label;

	setBusinessDocumentTitle(page.label, page.title);
}

function restoreBusinessScrollPosition(region, scrollTop) {
	window.scrollTo({ top: scrollTop, behavior: 'instant' });
	const appliedScroll = window.scrollY;
	if(appliedScroll >= scrollTop) return;

	const sequence = businessNavigationSequence;
	const scrollingElement = document.scrollingElement;
	const observer = new ResizeObserver(() => {
		if(sequence !== businessNavigationSequence || window.scrollY !== appliedScroll) {
			observer.disconnect();
			return;
		}
		if(scrollingElement.scrollHeight - scrollingElement.clientHeight < scrollTop) return;

		observer.disconnect();
		window.scrollTo({ top: scrollTop, behavior: 'instant' });
	});
	observer.observe(region);
	observer.observe(scrollingElement);
	window.setTimeout(() => observer.disconnect(), 2_000);
}

function applyBusinessShellPage(page, path, { scrollTop = 0, metric = null, focusEditor = false } = {}) {
	const region = document.querySelector('[data-business-refresh-region]');

	if(! region) {
		return false;
	}
	const campaignFocus = isCampaignList(path) && (
		region.querySelector('[data-campaign-status-trigger]:focus') ? '[data-campaign-status-trigger]'
			: region.querySelector('.campaign-filter-tab:focus') ? '.campaign-filter-tab[aria-current="page"]'
				: region.querySelector('[data-campaign-clear-search]:focus') ? '.campaign-search input[type="search"]' : ''
	);

	try {
		window.__businessActiveChart?.destroy?.();
	}
	catch(error) {
		console.debug('Could not dispose the previous business chart.', error);
	}
	window.__businessActiveChart = null;

	region.innerHTML = page.content;
	region.classList.remove('business-route-pending');
	region.removeAttribute('aria-busy');
	document.body.removeAttribute('data-business-nav-pending');

	updateBusinessChrome(page, path);
	activeBusinessPagePathname = new URL(path, window.location.origin).pathname;
	runBusinessPageScripts(page);

	if(window.Alpine?.initTree) {
		window.Alpine.initTree(region);
	}
	captureBusinessFormBaseline(region);
	if(focusEditor) region.querySelector('.ad-page-title')?.focus({ preventScroll: true });
	if(campaignFocus) region.querySelector(campaignFocus)?.focus({ preventScroll: true });

	window.dispatchEvent(new CustomEvent('business:shell-updated', {
		detail: { path, kind: page.kind },
	}));

	restoreBusinessScrollPosition(region, scrollTop);
	const sequence = businessNavigationSequence;
	window.requestAnimationFrame(() => {
		if(sequence !== businessNavigationSequence) return;
		if(metric) {
			const paintedAt = performance.now();
			const editorReadyMs = metric.editorStartedAt === undefined ? undefined : paintedAt - metric.editorStartedAt;
			dispatchBusinessNavigationMetric({
				...metric,
				renderMs: paintedAt - metric.renderStartedAt,
				...(editorReadyMs === undefined ? {} : { editorReadyMs }),
				...(focusEditor && !metric.editorHadPlaceholder ? { editorVisibleMs: editorReadyMs } : {}),
			});
		}
		prefetchContextualBusinessPage(path);
	});

	return true;
}

function campaignEditorEntry(path, anchor, currentPath) {
	const kind = getCampaignEditorKind(new URL(path, window.location.origin).pathname);
	if(!kind) return null;
	return {
		kind,
		name: anchor?.dataset.campaignName,
		back: currentPath && isCampaignList(currentPath) ? currentPath : '/business/ads?type=draft',
		returnViaHistory: Boolean(anchor && currentPath && isCampaignList(currentPath)),
	};
}

function showCampaignEditorPending(path, label, entry, sequence, startedAt, scrollTop) {
	const region = document.querySelector('[data-business-refresh-region]');
	const template = document.getElementById('campaign-editor-pending');
	if(!region || !template) return null;

	const pending = template.content.firstElementChild.cloneNode(true);
	pending.dataset.editorKind = entry.kind;
	const heading = pending.querySelector('[data-editor-heading]');
	heading.textContent = (entry.kind === 'create' ? template.dataset.createTitle : template.dataset.editTitle) || label;
	const name = pending.querySelector('[data-editor-name]');
	name.textContent = entry.name || '';
	name.hidden = !entry.name;
	pending.querySelector('[data-editor-return]').href = entry.back;

	showBusinessNavigationPending(path, heading.textContent);
	region.replaceChildren(pending);
	// The visible status can be announced while its placeholders are loading.
	region.removeAttribute('aria-busy');
	heading.focus({ preventScroll: true });
	window.scrollTo({ top: scrollTop, behavior: 'instant' });
	requestAnimationFrame(() => {
		if(sequence === businessNavigationSequence && pending.isConnected) {
			dispatchBusinessNavigationMetric({
				path, source: 'editor-placeholder', editorVisibleMs: performance.now() - startedAt,
			});
		}
	});
	return pending;
}

function showCampaignEditorError(pending, error, path, entry) {
	const template = document.getElementById('campaign-editor-pending');
	const missing = [403, 404, 410].includes(error.status);
	document.body.removeAttribute('data-business-nav-pending');
	pending.closest('[data-business-refresh-region]')?.classList.remove('business-route-pending');
	pending.querySelector('[data-editor-loading]').hidden = true;
	pending.querySelector('[data-editor-placeholders]').hidden = true;
	const message = pending.querySelector('[data-editor-error]');
	message.textContent = missing ? template.dataset.missing : template.dataset.failed;
	message.hidden = false;
	const retry = pending.querySelector('[data-editor-retry]');
	retry.hidden = missing;
	retry.onclick = () => void navigateBusinessShell(path, { historyMode: 'retry', editorEntry: entry });
}

function dispatchBusinessNavigationMetric(detail) {
	window.dispatchEvent(new CustomEvent('business:navigation-metric', { detail }));

	try {
		if(window.localStorage.getItem('business:navigation-debug') === '1') {
			console.info('[business navigation]', detail);
		}
	}
	catch(error) {
		// Storage can be unavailable in private browsing modes.
	}
}

function showBusinessNavigationPending(path, label) {
	const region = document.querySelector('[data-business-refresh-region]');
	if(! region) return;

	try {
		window.__businessActiveChart?.destroy?.();
	}
	catch(error) {
		console.debug('Could not dispose the previous business chart.', error);
	}
	window.__businessActiveChart = null;

	let status = region.querySelector('[data-business-navigation-status]');
	if(! status) {
		status = document.createElement('span');
		status.className = 'sr-only';
		status.dataset.businessNavigationStatus = '';
		status.setAttribute('role', 'status');
		region.prepend(status);
	}
	status.textContent = `Loading ${label || 'page'}`;
	region.classList.add('business-route-pending');
	region.setAttribute('aria-busy', 'true');
	document.body.dataset.businessNavPending = 'true';
	activeBusinessPagePathname = new URL(path, window.location.origin).pathname;
	activateBusinessNavigation(path);

	const mobileTitle = document.querySelector('.business-mobile-topbar .flex-1 span');
	if(mobileTitle) mobileTitle.textContent = label;
	setBusinessDocumentTitle(label);
}

function removeQueuedPrefetch(job) {
	const queueIndex = businessPrefetchQueue.indexOf(job);
	if(queueIndex >= 0) businessPrefetchQueue.splice(queueIndex, 1);
	job.queued = false;
}

function startBusinessPageRequest(job, { prefetch = false } = {}) {
	if(job.started) return;
	job.started = true;
	job.queued = false;
	job.prefetch = prefetch;

	if(prefetch) {
		activeBusinessPrefetches++;
	}
	else if(job.navigationPriority) {
		activeBusinessNavigationRequest = job;
	}

	const requestStartedAt = performance.now();
	const timeout = getCampaignEditorKind(job.key.split('?')[0])
		? window.setTimeout(() => job.controller.abort(new Error('Campaign editor request timed out.')), 20_000)
		: null;

	fetch(job.path, {
		cache: 'no-store',
		credentials: 'same-origin',
		signal: job.controller.signal,
		priority: job.navigationPriority || job.key === CAMPAIGN_CREATE_PATH ? 'high' : 'low',
		headers: {
			'Accept': 'text/html',
			'X-Requested-With': 'XMLHttpRequest',
			'X-Business-Shell': '1',
		},
	})
		.then(async response => {
			const responseReceivedAt = performance.now();
			const finalTarget = getBusinessNavigationTarget(response.url, window.location.origin);
			const finalUrl = new URL(response.url || job.path, window.location.origin);
			const loginRedirect = finalUrl.origin === window.location.origin && /^\/auth\//.test(finalUrl.pathname)
				? finalUrl.href : null;

			if(! response.ok || ! finalTarget) {
				throw new BusinessPageError(`Business route request returned ${response.status}.`, response.status, loginRedirect);
			}

			const html = await response.text();
			const parseStartedAt = performance.now();
			const page = parseBusinessPage(html, finalTarget);

			if(! page) {
				throw new BusinessPageError('The route response does not contain a supported app page.', response.status, finalUrl.href);
			}

			page.requestMs = responseReceivedAt - requestStartedAt;
			page.downloadMs = parseStartedAt - responseReceivedAt;
			page.parseMs = performance.now() - parseStartedAt;
			page.serverTiming = response.headers.get('Server-Timing');
			return page;
		})
		.then(job.resolve, job.reject)
		.finally(() => {
			window.clearTimeout(timeout);
			if(job.prefetch) activeBusinessPrefetches = Math.max(0, activeBusinessPrefetches - 1);
			if(activeBusinessNavigationRequest === job) activeBusinessNavigationRequest = null;
			if(pendingBusinessPageRequests.get(job.key) === job) pendingBusinessPageRequests.delete(job.key);
			drainBusinessPrefetchQueue();
		});
}

function drainBusinessPrefetchQueue() {
	if(activeBusinessNavigationRequest && getCampaignEditorKind(activeBusinessNavigationRequest.key.split('?')[0])) return;
	if(pendingBusinessPageRequests.get(CAMPAIGN_CREATE_PATH)?.started) return;
	while(activeBusinessPrefetches < BUSINESS_PREFETCH_LIMIT && businessPrefetchQueue.length) {
		const job = businessPrefetchQueue.shift();
		if(pendingBusinessPageRequests.get(job.key) === job) {
			startBusinessPageRequest(job, { prefetch: true });
		}
	}
}

function requestBusinessPage(path, { priority = false, prefetchPriority = false, fresh = false } = {}) {
	const key = getBusinessCacheKey(path);
	let job = fresh ? null : pendingBusinessPageRequests.get(key);

	if(job) {
		if(priority) {
			job.navigationPriority = true;

			if(job.queued) {
				removeQueuedPrefetch(job);
				startBusinessPageRequest(job);
			}
			else if(job.prefetch) {
				job.prefetch = false;
				activeBusinessPrefetches = Math.max(0, activeBusinessPrefetches - 1);
				activeBusinessNavigationRequest = job;
				drainBusinessPrefetchQueue();
			}
			else {
				activeBusinessNavigationRequest = job;
			}
		}
		else if(prefetchPriority && job.queued) {
			removeQueuedPrefetch(job);
			startBusinessPageRequest(job, { prefetch: true });
		}

		return job.promise;
	}

	let resolveRequest;
	let rejectRequest;
	job = {
		key,
		path: key,
		controller: new AbortController(),
		promise: new Promise((resolve, reject) => {
			resolveRequest = resolve;
			rejectRequest = reject;
		}),
		resolve: resolveRequest,
		reject: rejectRequest,
		started: false,
		queued: false,
		prefetch: false,
		navigationPriority: priority,
	};
	pendingBusinessPageRequests.set(key, job);

	if(priority) {
		startBusinessPageRequest(job);
	}
	else if(prefetchPriority) {
		startBusinessPageRequest(job, { prefetch: true });
	}
	else {
		job.queued = true;
		businessPrefetchQueue.push(job);
		drainBusinessPrefetchQueue();
	}

	return job.promise;
}

function cancelActiveBusinessNavigation(exceptPath = '') {
	const activeJob = activeBusinessNavigationRequest;
	if(! activeJob || activeJob.key === getBusinessCacheKey(exceptPath)) return;

	activeBusinessNavigationRequest = null;
	activeJob.controller.abort();
	if(pendingBusinessPageRequests.get(activeJob.key) === activeJob) {
		pendingBusinessPageRequests.delete(activeJob.key);
	}
}

function isCampaignList(path) {
    return /^\/business\/ads\/?(?:[?#]|$)/.test(path);
}

function bypassBusinessPageCache(path) {
    return !canPrefetchBusinessPage(path);
}

function prefetchBusinessPage(path, { priority = false } = {}) {
    if (bypassBusinessPageCache(path)) return;
	const key = getBusinessCacheKey(path);
	if(businessPageCache.hasFresh(key)) return;
	const pending = pendingBusinessPageRequests.get(key);
	if(pending) {
		if(priority && pending.queued) requestBusinessPage(key, { prefetchPriority: true });
		return;
	}

	requestBusinessPage(key, { prefetchPriority: priority })
		.then(page => {
			businessPageCache.set(key, page, { oneShot: isBusinessOneShotPath(key) });
			if(page.kind === 'business' && page.scripts?.some(script => script.includes('new ApexCharts'))) {
				ensureBusinessApexCharts().catch(() => {});
			}
		})
		.catch(() => {});
}

function scheduleBusinessPrefetch(paths) {
	if(navigator.onLine === false || navigator.connection?.saveData) return;
	const connectionType = navigator.connection?.effectiveType;
	if(connectionType === 'slow-2g' || connectionType === '2g') return;

	const prefetch = () => new Set(paths).forEach(path => prefetchBusinessPage(path));
	if(typeof window.requestIdleCallback === 'function') {
		window.requestIdleCallback(prefetch, { timeout: 1200 });
	}
	else {
		window.setTimeout(prefetch, 180);
	}
}

function prefetchBusinessTargets(selector, tabNames = null) {
	const allowedNames = tabNames ? new Set(tabNames) : null;
	const paths = [...document.querySelectorAll(selector)]
		.filter(anchor => !allowedNames || allowedNames.has(anchor.dataset.businessTab))
		.map(anchor => getBusinessNavigationTarget(anchor.getAttribute('href'), window.location.origin))
		.filter(Boolean);

	scheduleBusinessPrefetch(paths);
}

function prefetchContextualBusinessPage(path) {
	const pathname = new URL(path, window.location.origin).pathname;
	let selector = null;

	if(isCampaignList(path) && navigator.onLine !== false && !navigator.connection?.saveData) {
		const create = document.querySelector('a[data-campaign-create]');
		const target = create && getBusinessNavigationTarget(create.href, window.location.origin);
		if(target) prefetchBusinessPage(target, { priority: true });
	}

	if(pathname === '/business' || pathname === '/business/' || pathname === '/business/ads' || pathname === '/business/ads/' || pathname.startsWith('/business/ads/')) {
		selector = 'a[data-business-tab="campaign"], .campaign-sidebar-drafts, .business-ads-tabs a';
    }
    else if(pathname.startsWith('/business/market/') && !pathname.endsWith('/create')) {
		selector = 'a[data-business-create-action][href*="/business/market/create"], .business-mobile-topbar a[data-business-create-action]';
	}
	else if(pathname === '/business/market') {
		selector = 'a[data-business-create-action][href*="/business/market/create"], .business-mobile-topbar a[data-business-create-action]';
	}
	else if(pathname.startsWith('/business/jobs') && !pathname.endsWith('/create')) {
		selector = 'a[data-business-create-action][href*="/business/jobs/create"], .business-mobile-topbar a[data-business-create-action]';
	}

	if(selector) prefetchBusinessTargets(selector);
}

function showBusinessShellFallback(href) {
	window.location.assign(href);
}

function setBusinessHistoryEntry(path, index, scrollTop = 0, replace = false, editorEntry = null) {
	const state = {
		...(history.state || {}),
		businessShell: true,
		businessPageIndex: index,
		businessScrollTop: scrollTop,
		campaignEditorEntry: editorEntry,
	};
	if(replace) history.replaceState(state, '', path);
	else history.pushState(state, '', path);

	businessHistoryIndex = index;
}

function askToLeaveDirtyBusinessForm() {
	return window.confirm(document.body.dataset.businessUnsavedConfirm || 'You have unsaved changes. Leave this page?');
}

async function prepareCampaignForBusinessNavigation(adBuilder, preserveEditorUrl = false) {
	const state = window.Alpine?.$data(adBuilder);
	if(!state) return false;

	state.navigationError = false;
	state.navigationErrorMessage = '';
	state.preserveEditorUrl = preserveEditorUrl;
	state.queueAutosave(true);

	if(state.uploadNeedsPage) {
		state.navigationError = true;
		state.navigationErrorMessage = state.creativeTransfer?.phase === 'starting'
			? 'Wait for the selected media to finish uploading before leaving this page.'
			: 'Wait for the campaign media upload to finish before leaving this page.';
		state.preserveEditorUrl = false;
		return false;
	}

	if(adBuilder.hasAttribute('data-draft-recovery-only')) {
		if(!state.recoveryAvailable) {
			state.navigationError = true;
			state.navigationErrorMessage = 'This browser could not keep a recovery copy of your edits. Keep this page open and try again.';
			state.preserveEditorUrl = false;
			return false;
		}
		state.preserveEditorUrl = false;
		return true;
	}

	const deadline = Date.now() + 12_000;
	while(state.saving && Date.now() < deadline) {
		await new Promise(resolve => window.setTimeout(resolve, 50));
	}

	if(state.saving) {
		state.navigationError = true;
		state.navigationErrorMessage = 'Campaign changes are still saving. Retry in a moment.';
		state.preserveEditorUrl = false;
		return false;
	}

	if(state.dirty) {
		const saved = await state.saveDraft();
		state.preserveEditorUrl = false;
		if(!saved || state.dirty) {
			state.navigationError = true;
			state.navigationErrorMessage = state.saveMessage || 'Campaign changes could not be saved. Retry the save before leaving this page.';
			return false;
		}
	}

	state.preserveEditorUrl = false;
	return true;
}

function showCampaignNavigationError(adBuilder, message = '') {
	const state = window.Alpine?.$data(adBuilder);
	if(!state) return;
	state.navigationError = true;
	state.navigationErrorMessage = message || state.saveMessage || 'Campaign changes could not be saved. Retry the save before leaving this page.';
}

function businessFormHasUnsavedChanges() {
	// Marketplace drafts upload media immediately. Leaving the editor must never
	// trigger the generic business unsaved-changes prompt because the draft and
	// its uploaded media are already managed by the Marketplace form.
	const marketplaceEditor = /^\/business\/market\/(?:create|\d+\/edit)\/?$/.test(activeBusinessPagePathname)
		|| /^\/business\/market\/(?:create|\d+\/edit)\/?$/.test(window.location.pathname);
	if (marketplaceEditor) return false;

	const adBuilder = document.querySelector('[data-ad-builder]');
	if (adBuilder) return adBuilder.dataset.adDirty === 'true';
	if(!shouldConfirmBusinessFormNavigation(activeBusinessPagePathname) || !businessFormBaselineReady) return false;

	const controls = document.querySelectorAll('[data-business-refresh-region] input, [data-business-refresh-region] textarea, [data-business-refresh-region] select, [data-business-refresh-region] [contenteditable="true"]');
	const fields = [];

	for(const control of controls) {
		const isLivewireControl = control.getAttributeNames().some(name => name === 'wire:model' || name.startsWith('wire:model.'));
		if(! isLivewireControl) continue;

		const componentId = control.closest('[wire\\:id]')?.getAttribute('wire:id') || 'business-form';
		const fieldKey = getBusinessFormFieldKey(control);
		fields.push({
			componentId,
			fieldKey,
			value: getBusinessFormControlValue(control),
			differsFromDefault: businessFormControlDiffersFromDefault(control),
		});
	}

	if(hasBusinessFormChanges(fields, businessFormBaselines)) return true;

	const region = document.querySelector('[data-business-refresh-region]');
	return region ? captureBusinessFormMediaState(region) !== businessFormMediaBaseline : false;
}

function getBusinessFormFieldKey(control) {
	const wireModel = control.getAttributeNames().find(name => name === 'wire:model' || name.startsWith('wire:model.'));
	const discriminator = control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)
		? control.value
		: '';
	return [control.name || control.id || wireModel || '', control.type || control.tagName, discriminator].join(':');
}

function getBusinessFormControlValue(control) {
	if(control.matches('[contenteditable="true"]')) return control.innerHTML;
	if(control instanceof HTMLInputElement && control.type === 'file') return control.files?.length || 0;
	if(control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) return control.checked;
	if(control instanceof HTMLSelectElement && control.multiple) return [...control.selectedOptions].map(option => option.value);
	if(control instanceof HTMLSelectElement) return control.value;
	return 'value' in control ? control.value : '';
}

function businessFormControlDiffersFromDefault(control) {
	if(control.matches('[contenteditable="true"]')) return control.innerHTML !== '';
	if(control instanceof HTMLInputElement && control.type === 'file') return Boolean(control.files?.length);
	if(control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) return control.checked !== control.defaultChecked;
	if(control instanceof HTMLSelectElement) return [...control.options].some(option => option.selected !== option.defaultSelected);
	return 'value' in control && control.value !== control.defaultValue;
}

function captureBusinessFormBaseline(region) {
	businessFormBaselines.clear();
	businessFormBaselineReady = false;
	if(region.querySelector('[data-ad-builder]')) return;

	const nextBaselines = new Map();
	const controls = region.querySelectorAll('input, textarea, select, [contenteditable="true"]');
	businessFormMediaBaseline = captureBusinessFormMediaState(region);

	for(const control of controls) {
		const isLivewireControl = control.getAttributeNames().some(name => name === 'wire:model' || name.startsWith('wire:model.'));
		if(!isLivewireControl) continue;

		const componentId = control.closest('[wire\\:id]')?.getAttribute('wire:id') || 'business-form';
		if(!nextBaselines.has(componentId)) nextBaselines.set(componentId, new Map());
		nextBaselines.get(componentId).set(getBusinessFormFieldKey(control), getBusinessFormControlValue(control));
	}

	for(const [componentId, fields] of nextBaselines) {
		businessFormBaselines.set(componentId, fields);
	}
	businessFormBaselineReady = true;
}

function captureBusinessFormMediaState(region) {
	return [...region.querySelectorAll('.business-media-grid img')]
		.map(image => image.currentSrc || image.getAttribute('src') || '')
		.join('\n');
}

function saveBusinessScrollPosition() {
	if(!history.state?.businessShell) return;
	history.replaceState({ ...history.state, businessScrollTop: window.scrollY }, '', window.location.href);
}

async function navigateBusinessShell(path, {
	historyMode = 'push',
	historyState = null,
	preferredLabel = '',
	scrollTop = 0,
	editorEntry = null,
} = {}) {
	const navigationStartedAt = performance.now();
	const key = getBusinessCacheKey(path);
	const currentKey = getBusinessCacheKey(`${window.location.pathname}${window.location.search}`);
	if(key === currentKey && historyMode === 'push') return;

	const editor = editorEntry || historyState?.campaignEditorEntry || campaignEditorEntry(path, null, currentKey);

	if(historyMode === 'push') {
		saveBusinessScrollPosition();
		setBusinessHistoryEntry(path, businessHistoryIndex + 1, 0, false, editor);
	}
	else if(historyMode === 'pop' && historyState) {
		businessHistoryIndex = Number.isInteger(historyState.businessPageIndex)
			? historyState.businessPageIndex
			: businessHistoryIndex;
	}

	const sequence = ++businessNavigationSequence;
	cancelActiveBusinessNavigation(key);
	const cached = bypassBusinessPageCache(key) ? null : businessPageCache.get(key);
	const label = cached?.page.label || getBusinessPageLabel(path, document, preferredLabel);

	if(cached) {
		const renderStartedAt = performance.now();
		const applied = applyBusinessShellPage(cached.page, path, {
			scrollTop,
			focusEditor: Boolean(editor),
			metric: {
				path: key,
				source: cached.oneShot ? 'prefetch' : (cached.fresh ? 'cache' : 'stale-cache'),
				requestMs: 0,
				clickToRenderMs: renderStartedAt - navigationStartedAt,
				renderStartedAt,
				...(editor ? { editorStartedAt: navigationStartedAt } : {}),
			},
		});

		if(!applied) {
			showBusinessShellFallback(path);
			return;
		}

		if((!cached.fresh || isCampaignList(key)) && !cached.oneShot) {
			const restoreScroll = historyMode === 'pop' && window.scrollY < scrollTop
				? { requested: scrollTop, applied: window.scrollY } : null;
			void revalidateBusinessPage(key, sequence, { restoreScroll });
		}
		return;
	}

	const pending = editor ? showCampaignEditorPending(path, label, editor, sequence, navigationStartedAt, scrollTop) : null;
	if(!pending) showBusinessNavigationPending(path, label);

	try {
		const page = await requestBusinessPage(key, { priority: true });
		if(sequence !== businessNavigationSequence) return;

		if(!isBusinessOneShotPath(key) && !bypassBusinessPageCache(key)) {
			businessPageCache.set(key, page);
		}
		else {
			businessPageCache.delete(key);
		}

		const renderStartedAt = performance.now();
		const finalPath = editor && page.path !== key ? page.path : path;
		if(finalPath !== path) setBusinessHistoryEntry(finalPath, businessHistoryIndex, scrollTop, true, editor);
		const applied = applyBusinessShellPage(page, finalPath, {
			scrollTop,
			focusEditor: Boolean(editor),
			metric: {
				path: key,
				source: 'network',
				requestMs: page.requestMs,
				downloadMs: page.downloadMs,
				parseMs: page.parseMs,
				serverTiming: page.serverTiming,
				clickToRenderMs: renderStartedAt - navigationStartedAt,
				renderStartedAt,
				...(editor ? { editorStartedAt: navigationStartedAt, editorHadPlaceholder: Boolean(pending) } : {}),
			},
		});

		if(!applied) showBusinessShellFallback(path);
	}
	catch(error) {
		if(sequence !== businessNavigationSequence || error?.name === 'AbortError') return;
		if(error.redirect || [401, 419].includes(error.status)) {
			showBusinessShellFallback(error.redirect || path);
			return;
		}
		if(pending?.isConnected) {
			showCampaignEditorError(pending, error, path, editor);
			return;
		}
		console.warn('Business shell navigation failed; using a full page request.', error);
		showBusinessShellFallback(path);
	}
}

async function revalidateBusinessPage(path, sequence, { fresh = false, restoreScroll = null } = {}) {
	try {
		const page = await requestBusinessPage(path, { priority: true, fresh });
		businessPageCache.set(path, page);

		if(sequence !== businessNavigationSequence || getBusinessCacheKey(`${location.pathname}${location.search}`) !== path || businessFormHasUnsavedChanges()
            || (!fresh && document.querySelector('[data-campaign-list-action][data-submitting]'))
            || (isCampaignList(path) && document.querySelector(`${CAMPAIGN_OPEN_DIALOGS}, .campaign-search :focus`))) {
			return;
		}

		// The cached list can be shorter until the fresh HTML arrives.
		const scrollTop = restoreScroll?.applied === window.scrollY ? restoreScroll.requested : window.scrollY;
		applyBusinessShellPage(page, path, { scrollTop });
	}
	catch(error) {
		if(error?.name !== 'AbortError') {
			console.debug('Business page background refresh failed.', error);
		}
	}
}

function initBusinessShellNavigation() {
	const initialRegion = document.querySelector('[data-business-refresh-region]');
	if(!initialRegion) return;
	let clickedCampaignEditor = false;

	businessPageTitleBase = document.title;
	activeBusinessPagePathname = window.location.pathname;
	history.scrollRestoration = 'manual';
	initialRegion.style.overflowAnchor = 'none';
	const initialPath = `${window.location.pathname}${window.location.search}${window.location.hash}`;
	const initialIndex = Number.isInteger(history.state?.businessPageIndex) ? history.state.businessPageIndex : 0;
	setBusinessHistoryEntry(initialPath, initialIndex, window.scrollY, true);

	const initialPage = captureCurrentBusinessPage(initialPath);
	afterBusinessLivewireInitialization(document, window.Livewire, () => {
		const region = document.querySelector('[data-business-refresh-region]');
		if(region) captureBusinessFormBaseline(region);
	});
	if(initialPage && !isBusinessOneShotPath(initialPath) && !bypassBusinessPageCache(initialPath)) {
		businessPageCache.set(getBusinessCacheKey(initialPath), initialPage);
	}

	document.addEventListener('click', event => {
		// After the layout moves, the next click of the same gesture can land on another control.
		if(clickedCampaignEditor && event.detail > 1) {
			event.preventDefault();
			event.stopPropagation();
			return;
		}
		clickedCampaignEditor = false;
	}, true);

	document.addEventListener('click', event => {
		const trigger = event.target instanceof Element ? event.target.closest('[data-campaign-status-trigger]') : null;
		if(trigger) {
			const dialog = document.getElementById(trigger.getAttribute('aria-controls'));
			if(!dialog) return;

			event.preventDefault();
			if(dialog.open) {
				if(dialog.dataset.mode === 'popover') {
					dialog.dataset.restoreFocus = 'false';
					dialog.close();
				}
				return;
			}

			if(dialog.dataset.closeWired !== 'true') {
				dialog.addEventListener('close', () => {
					if(!dialog.isConnected) return;
					const currentTrigger = document.querySelector('[data-campaign-status-trigger][aria-controls="' + dialog.id + '"]');
					currentTrigger?.setAttribute('aria-expanded', 'false');
					if(dialog.dataset.restoreFocus !== 'false' && currentTrigger?.isConnected) {
						currentTrigger.focus({ preventScroll: true });
					}
					dialog.dataset.restoreFocus = '';
				});
				dialog.dataset.closeWired = 'true';
			}

			const useSheet = window.matchMedia('(max-width: 680px)').matches;
			dialog.dataset.mode = useSheet ? 'sheet' : 'popover';
			dialog.dataset.restoreFocus = 'true';
			trigger.setAttribute('aria-expanded', 'true');
			if(useSheet) {
				dialog.showModal();
			}
			else {
				dialog.show();
			}
			const option = dialog.querySelector('.campaign-status-option[aria-current="page"]') || dialog.querySelector('.campaign-status-option');
			option?.focus({ preventScroll: true });
			return;
		}

		const closeButton = event.target instanceof Element ? event.target.closest('[data-campaign-status-close]') : null;
		if(closeButton) {
			closeButton.closest('dialog[data-campaign-status-dialog]')?.close();
			return;
		}

		const openDialog = document.querySelector('dialog[data-campaign-status-dialog][open]');
		if(!openDialog) return;
		if(openDialog.dataset.mode === 'sheet' && event.target === openDialog) {
			openDialog.close();
		}
		else if(openDialog.dataset.mode === 'popover' && !openDialog.contains(event.target)) {
			openDialog.dataset.restoreFocus = 'false';
			openDialog.close();
		}
	});
	document.addEventListener('keydown', event => {
		if(event.key !== 'Escape') return;
		const openDialog = document.querySelector('dialog[data-campaign-status-dialog][open]');
		if(openDialog?.dataset.mode !== 'popover') return;
		event.preventDefault();
		openDialog.close();
	});

	document.addEventListener('click', event => {
		const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
		if(!anchor) return;
		if(anchor.matches('[data-editor-return]') && history.state?.campaignEditorEntry?.returnViaHistory
			&& shouldInterceptBusinessClick(event, anchor)) {
			event.preventDefault();
			history.back();
			return;
		}

		const href = anchor.href;
		let path = getBusinessNavigationTarget(href, window.location.origin);
		const currentPath = `${window.location.pathname}${window.location.search}${window.location.hash}`;
		const nextUrl = path ? new URL(path, window.location.origin) : null;
		const currentUrl = new URL(currentPath, window.location.origin);
		if(path && nextUrl && isCampaignList(path) && isCampaignList(currentPath) && !anchor.hasAttribute('data-campaign-clear-search')
			&& currentUrl.searchParams.has('q') && !nextUrl.searchParams.has('q')) {
			nextUrl.searchParams.set('q', currentUrl.searchParams.get('q'));
			path = `${nextUrl.pathname}${nextUrl.search}${nextUrl.hash}`;
		}
		const isSamePage = nextUrl && nextUrl.pathname === currentUrl.pathname && nextUrl.search === currentUrl.search;
		if(!shouldInterceptBusinessClick(event, anchor)) return;
		const statusDialog = anchor.closest('[data-campaign-status-dialog][open]');
		if(statusDialog) {
			statusDialog.close();
			document.querySelector('[data-campaign-status-trigger]')?.focus({ preventScroll: true });
		}

		if(isSamePage) {
			if(nextUrl.hash === currentUrl.hash) event.preventDefault();
			return;
		}

		if(businessFormHasUnsavedChanges()) {
			const adBuilder = document.querySelector('[data-ad-builder][data-draft-recovery]');
			if(adBuilder) {
				event.preventDefault();
				if(campaignNavigationPending) return;
				campaignNavigationPending = true;
				const label = anchor.getAttribute('aria-label') || anchor.textContent.trim().replace(/\s+/g, ' ');
				const campaignFilterScroll = path && isCampaignList(path) && isCampaignList(currentPath) ? window.scrollY : 0;
				const editorEntry = path ? campaignEditorEntry(path, anchor, currentPath) : null;
				clickedCampaignEditor = Boolean(editorEntry) && event.detail === 1;
				void prepareCampaignForBusinessNavigation(adBuilder).then(prepared => {
					if(!prepared) return;
					if(path) {
						void navigateBusinessShell(path, {
							preferredLabel: label,
							scrollTop: campaignFilterScroll,
							editorEntry,
						});
					}
					else {
						window.location.assign(href);
					}
				}).catch(error => {
					console.warn('Campaign changes could not be prepared for navigation.', error);
					const state = window.Alpine?.$data(adBuilder);
					if(state) state.preserveEditorUrl = false;
					showCampaignNavigationError(adBuilder);
				}).finally(() => {
					campaignNavigationPending = false;
				});
				return;
			}

			if(!askToLeaveDirtyBusinessForm()) {
				event.preventDefault();
				return;
			}
		}

		if(!path) return;

		event.preventDefault();
		const label = anchor.getAttribute('aria-label') || anchor.textContent.trim().replace(/\s+/g, ' ');
		const campaignFilterScroll = isCampaignList(path) && isCampaignList(currentPath) ? window.scrollY : 0;
		const editorEntry = campaignEditorEntry(path, anchor, currentPath);
		clickedCampaignEditor = Boolean(editorEntry) && event.detail === 1;
		void navigateBusinessShell(path, {
			preferredLabel: label,
			scrollTop: campaignFilterScroll,
			editorEntry,
		});
	});

	document.addEventListener('mouseover', event => {
		const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
		const path = anchor ? getBusinessNavigationTarget(anchor.getAttribute('href'), window.location.origin) : null;
		if(path) prefetchBusinessPage(path);
	});

	document.addEventListener('focusin', event => {
		const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
		const path = anchor ? getBusinessNavigationTarget(anchor.getAttribute('href'), window.location.origin) : null;
		if(path) prefetchBusinessPage(path);
	});

	document.addEventListener('change', event => {
		if(event.target?.matches?.('#business-more-toggle') && event.target.checked) {
			prefetchBusinessTargets('.business-mobile-more-list a[href]', ['campaign', 'settings', 'help']);
		}

	});

	window.addEventListener('popstate', event => {
		const path = `${window.location.pathname}${window.location.search}${window.location.hash}`;
		const targetIndex = Number.isInteger(event.state?.businessPageIndex)
			? event.state.businessPageIndex
			: businessHistoryIndex;

		if(revertingCancelledBusinessPop) {
			revertingCancelledBusinessPop = false;
			businessHistoryIndex = targetIndex;
			return;
		}

		if(businessFormHasUnsavedChanges()) {
			const adBuilder = document.querySelector('[data-ad-builder][data-draft-recovery]');
			if(adBuilder) {
				void prepareCampaignForBusinessNavigation(adBuilder, true).then(prepared => {
					if(!prepared) {
						const delta = businessHistoryIndex - targetIndex;
						if(delta !== 0) {
							revertingCancelledBusinessPop = true;
							history.go(delta);
						}
						return;
					}

					void navigateBusinessShell(path, {
						historyMode: 'pop',
						historyState: event.state,
						scrollTop: Number(event.state?.businessScrollTop) || 0,
					});
				}).catch(error => {
					console.warn('Campaign changes could not be prepared for browser navigation.', error);
					const state = window.Alpine?.$data(adBuilder);
					if(state) state.preserveEditorUrl = false;
					showCampaignNavigationError(adBuilder);
				});
				return;
			}

			if(!askToLeaveDirtyBusinessForm()) {
				const delta = businessHistoryIndex - targetIndex;
				if(delta !== 0) {
					revertingCancelledBusinessPop = true;
					history.go(delta);
				}
				return;
			}
		}

		void navigateBusinessShell(path, {
			historyMode: 'pop',
			historyState: event.state,
			scrollTop: Number(event.state?.businessScrollTop) || 0,
		});
	});

	document.addEventListener('submit', event => {
		const form = event.target.closest?.('form.campaign-search');
		if(! form || event.defaultPrevented) return;
		event.preventDefault();

		const target = new URL(form.action, window.location.origin);
		const query = new URLSearchParams(new FormData(form));
		for(const [key, value] of [...query.entries()]) {
			if(!String(value).trim()) query.delete(key);
		}
		target.search = query.toString();
		const label = form.querySelector('[name="q"]')?.value.trim() ? 'Campaign search' : 'Campaigns';
		void navigateBusinessShell(`${target.pathname}${target.search}`, { preferredLabel: label });
	});
	document.addEventListener('submit', event => {
		if (event.target.closest?.('[data-ad-discard]')) {
            businessPageCache.clear();
        }
    }, true);
    document.addEventListener('submit', async event => {
        const form = event.target.closest?.('[data-campaign-list-action]');
        if (!form || event.defaultPrevented) return;
        event.preventDefault();
        if (form.dataset.submitting) return;

        const path = getBusinessCacheKey(location.pathname + location.search);
        const button = event.submitter ?? form.querySelector('[type="submit"]');
        const feedback = document.querySelector('[data-campaign-action-feedback]');
        const dialog = form.closest('dialog');
        const sequence = businessNavigationSequence;
        const status = document.createElement('p');
        status.setAttribute('role', 'alert');
        form.querySelector('[role="alert"]')?.remove();
        form.dataset.submitting = 'true';
        if (button) button.disabled = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message);
            if (sequence !== businessNavigationSequence || getBusinessCacheKey(location.pathname + location.search) !== path) return;

            dialog?.close();
            businessPageCache.clear();
            await revalidateBusinessPage(path, sequence, { fresh: true });
            const updatedFeedback = document.querySelector('[data-campaign-action-feedback]') ?? feedback;
            if (sequence === businessNavigationSequence && updatedFeedback) {
                updatedFeedback.textContent = result.message;
                updatedFeedback.hidden = false;
            }
        } catch (error) {
            status.textContent = error.message || 'Could not update the campaign. Try again.';
            if (form.isConnected) form.append(status);
        } finally {
            delete form.dataset.submitting;
            if (button) button.disabled = false;
        }
    });
    window.addEventListener('ad-builder-saved', () => businessPageCache.clear());
    document.addEventListener('ad-editor-exit', event => {
        void navigateBusinessShell(event.detail);
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted && isCampaignList(location.pathname)) {
            businessPageCache.clear();
            void revalidateBusinessPage(getBusinessCacheKey(location.pathname + location.search), businessNavigationSequence);
        }
    });

    window.addEventListener('scroll', saveBusinessScrollPosition, { passive: true });
	window.addEventListener('business:content-refreshed', () => {
		const path = `${window.location.pathname}${window.location.search}${window.location.hash}`;
		const page = captureCurrentBusinessPage(path);
		if(page && !isBusinessOneShotPath(path) && !bypassBusinessPageCache(path)) businessPageCache.set(getBusinessCacheKey(path), page);
	});

	prefetchContextualBusinessPage(initialPath);
	scheduleBusinessPrefetch(
		[...document.querySelectorAll('.business-mobile-bottomnav a[data-business-tab]')]
			.filter(anchor => ['overview', 'marketplace', 'jobs', 'wallet'].includes(anchor.dataset.businessTab))
			.map(anchor => getBusinessNavigationTarget(anchor.getAttribute('href'), window.location.origin))
			.filter(Boolean),
	);
}

function initBusinessNativeBridge() {
	const root = document.documentElement;
	const uiBridge = window.ZulorsBusinessBridge || {};
	const nativeBack = window.ZulorsNativeBack;
	window.ZulorsNativeBack = {
		handle() {
			const dialog = [...document.querySelectorAll('dialog[open]:not(.ad-review-preview), .ad-review-preview:modal')].at(-1);
			if (dialog) {
				dialog.close();
				return true;
			}
			return Boolean(nativeBack?.handle());
		},
	};

	const syncInsets = () => {
		const safeTop = window.innerHeight > 0 ? 'max(env(safe-area-inset-top, 0px), var(--zulors-android-safe-top, 0px))' : '0px';
		const safeRight = 'max(env(safe-area-inset-right, 0px), var(--zulors-android-safe-right, 0px))';
		const safeBottom = 'max(env(safe-area-inset-bottom, 0px), var(--zulors-android-safe-bottom, 0px))';
		const safeLeft = 'max(env(safe-area-inset-left, 0px), var(--zulors-android-safe-left, 0px))';

		root.style.setProperty('--business-safe-top', safeTop);
		root.style.setProperty('--business-safe-right', safeRight);
		root.style.setProperty('--business-safe-bottom', safeBottom);
		root.style.setProperty('--business-safe-left', safeLeft);

		if(typeof uiBridge.applyInsets === 'function') {
			uiBridge.applyInsets({
				top: safeTop,
				right: safeRight,
				bottom: safeBottom,
				left: safeLeft
			});
		}
	};

	window.addEventListener('resize', syncInsets, { passive: true });
	window.addEventListener('orientationchange', syncInsets, { passive: true });
	window.addEventListener('load', syncInsets, { passive: true });
	syncInsets();

	window.ZulorsBusinessBridge = {
		...uiBridge,
		applyInsets: (insets = {}) => {
			if(insets.top) {
				root.style.setProperty('--business-safe-top', insets.top);
			}
			if(insets.right) {
				root.style.setProperty('--business-safe-right', insets.right);
			}
			if(insets.bottom) {
				root.style.setProperty('--business-safe-bottom', insets.bottom);
			}
			if(insets.left) {
				root.style.setProperty('--business-safe-left', insets.left);
			}
		}
	};
}

function initBusinessInstantRefresh() {
	const body = document.body;
	if(!body) return;

	const refreshRegionSelector = '[data-business-refresh-region]';
	let refreshInProgress = false;
	let lastRefreshAt = 0;
	let deferredRefreshId = null;

	const isEditingField = () => {
		const activeElement = document.activeElement;

		if(! activeElement) {
			return false;
		}

		return ['INPUT', 'TEXTAREA', 'SELECT'].includes(activeElement.tagName) || activeElement.isContentEditable;
	};

	const isConfirmModalOpen = () => {
		try {
			return Boolean(window.Alpine?.store('confirmModal')?.isOpen);
		}
		catch(error) {
			return false;
		}
	};

	const shouldSkipRefresh = () => {
		return document.hidden || body.dataset.businessAutoRefresh !== 'on' || body.hasAttribute('data-business-nav-pending')
            || isEditingField() || isConfirmModalOpen()
            || Boolean(document.querySelector(`${CAMPAIGN_OPEN_DIALOGS}, [data-campaign-list-action][data-submitting]`));
	};

	const refreshPage = async (reason = 'manual', force = false) => {
		if(refreshInProgress || shouldSkipRefresh()) {
			return false;
		}

		const elapsed = Date.now() - lastRefreshAt;

		if(! force && elapsed < 1500) {
			window.clearTimeout(deferredRefreshId);

			deferredRefreshId = window.setTimeout(() => {
				refreshPage(reason, true);
			}, Math.max(1500 - elapsed, 0));

			return false;
		}

		const currentRegion = document.querySelector(refreshRegionSelector);

		if(! currentRegion) {
			return false;
		}

		refreshInProgress = true;
		lastRefreshAt = Date.now();
		const refreshUrl = window.location.href;
		const refreshSequence = businessNavigationSequence;

		try {
			const response = await fetch(refreshUrl, {
				cache: 'no-store',
				credentials: 'same-origin',
				headers: {
					'Accept': 'text/html',
					'X-Requested-With': 'XMLHttpRequest',
					'X-Business-Instant-Refresh': reason
				}
			});

			if(! response.ok) {
				return false;
			}

			const responseUrl = new URL(response.url);

			if(responseUrl.origin !== window.location.origin || responseUrl.pathname.includes('/auth/')) {
				return false;
			}

			const html = await response.text();
			const parsedDocument = new DOMParser().parseFromString(html, 'text/html');
			const nextRegion = parsedDocument.querySelector(refreshRegionSelector);

			if(! nextRegion || shouldSkipRefresh() || window.location.href !== refreshUrl
                || businessNavigationSequence !== refreshSequence || !currentRegion.isConnected) {
				return false;
			}

			const scrollTop = window.scrollY;
			currentRegion.replaceWith(nextRegion);

			if(window.Alpine?.initTree) {
				window.Alpine.initTree(nextRegion);
			}

			window.dispatchEvent(new CustomEvent('business:content-refreshed', {
				detail: {
					reason: reason
				}
			}));

			window.scrollTo({
				top: scrollTop,
				behavior: 'auto'
			});
		}
		catch(error) {
			console.log(error);
		}
		finally {
			refreshInProgress = false;
		}
	};

	document.addEventListener('visibilitychange', () => {
		if(! document.hidden) {
			refreshPage('visibility');
		}
	});

	window.addEventListener('focus', () => {
		refreshPage('focus');
	});

	window.addEventListener('pageshow', () => {
		refreshPage('pageshow');
	});

	window.addEventListener('online', () => {
		refreshPage('online');
	});

	window.addEventListener('business:refresh', () => {
		refreshPage('event', true);
	});

	const campaignChannel = document.querySelector('meta[name="campaign-realtime"]')?.dataset.channel;
	void listenForCampaignStatus(campaignChannel, () => refreshPage('campaign-status'));

	window.setInterval(() => {
		refreshPage('interval');
	}, 15000);
}

initBusinessNativeBridge();
initBusinessShellNavigation();

if(document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initBusinessInstantRefresh);
}
else {
	initBusinessInstantRefresh();
}

window.addEventListener('beforeunload', event => {
    const adBuilder = document.querySelector('[data-ad-builder][data-ad-dirty="true"]');
    if(adBuilder) {
		const state = window.Alpine?.$data(adBuilder);
		state?.queueAutosave(true);
		if(adBuilder.dataset.draftRecovery && state?.recoveryAvailable && !state.uploadNeedsPage) return;
        event.preventDefault();
        event.returnValue = '';
    }
});
