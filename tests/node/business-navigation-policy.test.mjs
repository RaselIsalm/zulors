import test from 'node:test';
import assert from 'node:assert/strict';

import {
  BusinessPageCache,
  canPrefetchBusinessPage,
  getCampaignEditorKind,
  getBusinessNavigationTarget,
  isBusinessUnsavedFormPath,
  isOneShotBusinessPath,
  prioritizeBusinessPrefetchTargets,
  shouldInterceptBusinessClick,
} from '../../resources/js/business/navigation-policy.js';

test('business navigation accepts only same-origin business pages and the in-app help center', () => {
  const origin = 'https://zulors.example';

  assert.equal(getBusinessNavigationTarget('/business/market?status=active', origin), '/business/market?status=active');
  assert.equal(getBusinessNavigationTarget('/document/help-center', origin), '/document/help-center');
  assert.equal(getBusinessNavigationTarget('https://zulors.example/business/jobs/create', origin), '/business/jobs/create');
  assert.equal(getBusinessNavigationTarget('/businesses', origin), null);
  assert.equal(getBusinessNavigationTarget('/logout', origin), null);
  assert.equal(getBusinessNavigationTarget('https://guide.example/account', origin), null);
});

test('campaign navigation prefetches lists and a blank create form, but never a saved draft editor', () => {
  assert.equal(canPrefetchBusinessPage('/business/ads?type=active'), true);
  assert.equal(canPrefetchBusinessPage('/business/ads/create'), true);
  assert.equal(canPrefetchBusinessPage('/business/ads/create?draft_session=opaque'), false);
  assert.equal(canPrefetchBusinessPage('/business/ads/42/edit'), false);
  assert.equal(canPrefetchBusinessPage('/business/ads/42/show'), false);
  assert.equal(canPrefetchBusinessPage('/business/market/create'), true);
});

test('only campaign editor routes receive the immediate editor layout', () => {
  assert.equal(getCampaignEditorKind('/business/ads/create'), 'create');
  assert.equal(getCampaignEditorKind('/business/ads/42/edit'), 'edit');
  assert.equal(getCampaignEditorKind('/business/ads/42/show'), null);
  assert.equal(getCampaignEditorKind('/business/ads'), null);
  assert.equal(getCampaignEditorKind('/business/jobs/create'), null);
});

test('campaign create prefetch is ordered ahead of ordinary navigation targets', () => {
  assert.deepEqual(prioritizeBusinessPrefetchTargets([
    '/business/ads?type=active',
    '/business/ads/create',
    '/business/ads?type=draft',
    '/business/ads/create',
  ], ['/business/ads/create']), [
    '/business/ads/create',
    '/business/ads?type=active',
    '/business/ads?type=draft',
  ]);
});

test('business navigation leaves modified, download, external-target and non-primary clicks to the browser', () => {
  const anchor = {
    getAttribute(name) {
      return ({ target: '_self', rel: '' })[name] ?? null;
    },
    hasAttribute() {
      return false;
    },
  };

  assert.equal(shouldInterceptBusinessClick({ button: 0 }, anchor), true);
  assert.equal(shouldInterceptBusinessClick({ button: 1 }, anchor), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0, metaKey: true }, anchor), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0, ctrlKey: true }, anchor), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0, shiftKey: true }, anchor), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0, altKey: true }, anchor), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0 }, { ...anchor, getAttribute: name => name === 'target' ? '_blank' : '' }), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0 }, { ...anchor, hasAttribute: name => name === 'download' }), false);
  assert.equal(shouldInterceptBusinessClick({ button: 0 }, { ...anchor, getAttribute: name => name === 'rel' ? 'external' : '_self' }), false);
});

test('create and edit forms are one-use cache entries while read pages can be stale-revalidated', () => {
  assert.equal(isOneShotBusinessPath('/business/market/create'), true);
  assert.equal(isOneShotBusinessPath('/business/jobs/create'), true);
  assert.equal(isOneShotBusinessPath('/business/market/42/edit'), true);
  assert.equal(isOneShotBusinessPath('/business/jobs/42/show'), false);
  assert.equal(isOneShotBusinessPath('/business/wallet/cashouts/new'), true);
  assert.equal(isOneShotBusinessPath('/business/settings/edit'), true);

  const cache = new BusinessPageCache({ freshTtl: 100, staleTtl: 500 });
  cache.set('/business/market', { content: 'products' }, { now: 0 });
  cache.set('/business/market/create', { content: 'form' }, { oneShot: true, now: 0 });

  assert.equal(cache.get('/business/market', 50).fresh, true);
  assert.equal(cache.get('/business/market', 200).fresh, false);
  assert.equal(cache.get('/business/market', 600), null);
  assert.equal(cache.get('/business/market/create', 50).page.content, 'form');
  assert.equal(cache.get('/business/market/create', 50), null);
});

test('one-use campaign forms remain available long enough for an intentional click', () => {
  const cache = new BusinessPageCache({ freshTtl: 10, oneShotTtl: 50 });
  cache.set('/business/ads/create', { content: 'form' }, { oneShot: true, now: 0 });

  assert.equal(cache.hasFresh('/business/ads/create', 25), true);
  assert.deepEqual(cache.get('/business/ads/create', 25), {
    page: { content: 'form' }, fresh: false, oneShot: true,
  });
  assert.equal(cache.get('/business/ads/create', 26), null);

  cache.set('/business/ads/create', { content: 'expired' }, { oneShot: true, now: 0 });
  assert.equal(cache.hasFresh('/business/ads/create', 51), false);
});

test('unsaved-form confirmation covers every business create and edit form route', () => {
  for (const pathname of [
    '/business/market/create',
    '/business/market/42/edit',
    '/business/jobs/create',
    '/business/jobs/42/edit',
    '/business/ads/create',
    '/business/ads/42/edit',
    '/business/wallet/cashouts/new',
    '/business/settings/edit',
  ]) {
    assert.equal(isBusinessUnsavedFormPath(pathname), true, pathname);
  }

  for (const pathname of [
    '/business/market',
    '/business/market/42/show',
    '/business/jobs',
    '/business/jobs/42/show',
    '/business/ads',
    '/business/ads/42/show',
    '/business/wallet',
    '/business/settings',
  ]) {
    assert.equal(isBusinessUnsavedFormPath(pathname), false, pathname);
  }
});
