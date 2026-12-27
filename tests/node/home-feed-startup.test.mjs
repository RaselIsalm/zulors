import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

for(const platform of ['mobile', 'desktop']) {
    test(`${platform} Home startup shares an in-flight first page and supports recovery`, async () => {
        const store = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8');
        const home = await readFile(new URL(`../../resources/js/spa/apps/${platform}/views/home/HomeIndex.vue`, import.meta.url), 'utf8');
        const router = await readFile(new URL(`../../resources/js/spa/apps/${platform}/router/index.js`, import.meta.url), 'utf8');

        assert.match(store, /firstPagePromise\)\s*\{\s*(?:await )?(?:(?:state|this)\.)?firstPagePromise/);
        assert.match(store, /coalesceFirstPageRequest\(this/);
        assert.match(store, /retryInitialLoad:\s*function\(\)/);
        assert.match(home, /loadInitialFeed/);
        assert.match(home, /isFeedCancellationError/);
        assert.match(home, /home_feed_first_post/);
        if(platform === 'mobile') {
            assert.doesNotMatch(home, /withFeedTimeout|feedLoadTimeoutMs|timelineStore\.abortFeedRequest\(\)/,
                'a slow first page must not be aborted by a local startup deadline');
            assert.match(home, /window\.addEventListener\('online', recoverInitialFeed\)/,
                'Home retries a failed first page when connectivity returns');
            assert.match(home, /document\.addEventListener\('visibilitychange', recoverInitialFeed\)/,
                'Home retries a failed first page when the app is reopened');
        }
        else {
            assert.match(home, /timelineStore\.abortFeedRequest\(\)/);
        }
        assert.doesNotMatch(home, /New posts/, 'fresh posts no longer wait behind a Home button');
        assert.match(home, /refreshOnAppVisible\(\{[\s\S]*?minIntervalMs:\s*0/,
            'cached Home entry always revalidates without the old interval guard');
        assert.match(home, /if\(timelineStore\.pendingSnapshot\)\s*\{\s*await applyFetchedTimelineUpdates\(\);\s*\}\s*else if\(hasInstantPosts\)/,
            'Home applies a route-prefetched first page before starting another open refresh');
        assert.match(router, /Router\.beforeEach\(\(to, from\)\s*=>\s*\{[\s\S]*?from\.name !== 'home_index'[\s\S]*?refreshReason: 'return'/,
            'the router starts a fresh Home first-page fetch before the user leaves');
        assert.match(router, /if\s*\(to\.name === 'home_index' && from\.name !== 'home_index'\)\s*\{\s*return \{ top: 0 \};/,
            're-entering Home resets router-restored scroll to the new feed top');
        assert.match(home, /timelineListRef\.value\?\.scrollToTop\?\.\(\)/,
            'a fetched Home snapshot is displayed from the top on return');
        assert.match(home, /const inFlightRequest = timelineStore\.firstPagePromise \|\| timelineStore\.warmPromise/);
        assert.match(home, /if\(timelineStore\.pendingSnapshot\)[\s\S]*?await applyFetchedTimelineUpdates\(\)[\s\S]*?else await timelineStore\.refreshFirstPage\(\{\s*refreshReason:\s*'return'/,
            'route return applies its prefetched snapshot or starts a fresh request');
        assert.match(home, /if\(isHomeRouteActive\)\s*\{\s*await applyFetchedTimelineUpdates\(\)/,
            'active Home applies a completed fresh feed snapshot');
        assert.match(home, /refreshReason:\s*'pull'[\s\S]*?applyFetchedTimelineUpdates\(\)/,
            'pull-to-refresh immediately applies the response snapshot');
        assert.match(home, /state\.refreshFailed\s*=\s*timelinePosts\.value\.length\s*>\s*0/,
            'failed background/manual refreshes expose a retry while cached posts remain visible');
        assert.match(home, /home_feed_refresh_failed[\s\S]*?retryHomeRefresh/,
            'cached feed refresh errors render an accessible retry action');
        assert.match(store, new RegExp(`catch\\(error\\)\\s*\\{\\s*if\\(viewerScopeGeneration === (?:this|state)\\.viewerScopeGeneration\\)\\s*(?:this|state)\\.update = \\[\\];\\s*throw error;`),
            'incremental feed errors reach the view instead of being silently swallowed');

        assert.match(store, /refreshOnAppVisible:\s*async function/);
        assert.match(store, /await inFlightRequest/);
        assert.match(store, /const incrementalPosts = \[\][\s\S]*?this\.update\.forEach[\s\S]*?incrementalPosts\.concat\(filterSeenFeedPosts\(getFeedViewerKey\(\), snapshot\.posts\)\)/,
            'a pending first-page response cannot erase newer incremental Home posts');
        assert.match(store, /const snapshotUpdates = [\s\S]*?const incrementalUpdates = this\.update\.filter[\s\S]*?this\.update = incrementalUpdates\.concat\(snapshotUpdates\)/,
            'a warm response merges pending incremental updates instead of replacing them');
        assert.match(store, /refreshFirstPage\(\{[\s\S]*?refreshReason:\s*options\.refreshReason\s*\|\|\s*'open'/,
            'Home entry refresh creates a fresh first-page snapshot');
        assert.match(store, /filterSeenFeedPosts\(getFeedViewerKey\(\), response\.data\.data\)/,
            'server-selected rotation is passed through the compatibility normalizer without local seen denial');
    });

    test(`${platform} story suggestions expose independent loading and retry state`, async () => {
        const store = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/stories/stories.store.js`, import.meta.url), 'utf8');
        const stories = await readFile(new URL(`../../resources/js/spa/apps/${platform}/components/stories/feed/StoriesFeed.vue`, import.meta.url), 'utf8');

        assert.match(store, /isLoadingSuggestions/);
        assert.match(store, /storySuggestionsFailed/);
        assert.match(store, /story_suggestions_failure/);
        assert.match(stories, /story-suggestion-skeleton/);
        assert.match(stories, /retrySuggestions/);
    });
}
