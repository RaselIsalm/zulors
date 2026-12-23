import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

for(const platform of ['mobile', 'desktop']) {
    test(`${platform} Home startup shares an in-flight first page and supports recovery`, async () => {
        const store = await readFile(new URL(`../../resources/js/spa/apps/${platform}/store/timeline/timeline.store.js`, import.meta.url), 'utf8');
        const home = await readFile(new URL(`../../resources/js/spa/apps/${platform}/views/home/HomeIndex.vue`, import.meta.url), 'utf8');

        assert.match(store, /firstPagePromise\)\s*\{\s*(?:await )?(?:(?:state|this)\.)?firstPagePromise/);
        assert.match(store, /coalesceFirstPageRequest\(this/);
        assert.match(store, /retryInitialLoad:\s*function\(\)/);
        assert.match(home, /loadInitialFeed/);
        assert.match(home, /isFeedCancellationError/);
        assert.match(home, /home_feed_first_post/);
        assert.match(home, /timelineStore\.abortFeedRequest\(\)/);
        assert.doesNotMatch(home, /New posts/, 'fresh posts no longer wait behind a Home button');
        assert.match(home, /refreshOnAppVisible\(\{[\s\S]*?minIntervalMs:\s*0/,
            'cached Home entry always revalidates without the old interval guard');
        assert.match(home, /onBeforeRouteLeave\(\(\)\s*=>\s*\{[\s\S]*?savedHomeScrollAnchor\s*=\s*anchor/,
            'Home saves its visible post anchor before router scroll transitions');
        assert.match(home, /if\(preserveHomeAnchorOnEntry\)\s*\{\s*await refreshHomeAfterActivation\(\)/,
            'route return fetches incremental posts and keeps the prior reading anchor');
        assert.match(home, /savedHomePosts\s*=\s*anchor[\s\S]*?timelineStore\.posts\.filter\(\(postData\)\s*=>\s*postData\.type !== 'ad'/,
            'route return retains the currently displayed batch if a fresh snapshot omits the anchor');
        assert.match(home, /savedHomeViewerScopeGeneration === timelineStore\.viewerScopeGeneration/,
            'retained Home posts are restored only for the same viewer session');
        assert.match(home, /const inFlightRequest = timelineStore\.firstPagePromise \|\| timelineStore\.warmPromise/);
        assert.match(home, /const updateHomeFeed = async \(\) =>\s*\{\s*if\(homeFeedUpdatePromise\) return homeFeedUpdatePromise/,
            'route return shares an in-flight incremental update');
        assert.match(home, /if\(inFlightRequest\)\s*\{\s*await inFlightRequest;\s*await applyFetchedTimelineUpdates\(\{\s*preserveAnchor:\s*true\s*\}\);\s*\}\s*await updateHomeFeed\(\)/,
            'route return applies an in-flight first page, then fetches fresh incremental posts');
        assert.match(home, /if\(isHomeRouteActive\)\s*\{\s*await applyFetchedTimelineUpdates\(\{\s*preserveAnchor:\s*true\s*\}\)/,
            'a background response does not move the reader after leaving Home');
        assert.match(home, /applyFetchedTimelineUpdates\(\{\s*preserveAnchor:\s*true\s*\}\)/,
            'background feed updates apply without moving the reader');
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
        assert.match(store, /const incrementalPosts = \[\][\s\S]*?this\.update\.forEach[\s\S]*?incrementalPosts\.concat\(snapshot\.posts\)/,
            'a pending first-page response cannot erase newer incremental Home posts');
        assert.match(store, /const snapshotUpdates = [\s\S]*?const incrementalUpdates = this\.update\.filter[\s\S]*?this\.update = incrementalUpdates\.concat\(snapshotUpdates\)/,
            'a warm response merges pending incremental updates instead of replacing them');
        assert.match(store, /refreshFirstPage\(\{[\s\S]*?refreshReason:\s*options\.refreshReason\s*\|\|\s*'open'/,
            'Home entry refresh creates a fresh first-page snapshot');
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
