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
        assert.match(home, /const inFlightRequest = timelineStore\.firstPagePromise \|\| timelineStore\.warmPromise/);
        assert.match(home, /const updateHomeFeed = async \(\) =>\s*\{\s*if\(homeFeedUpdatePromise\) return homeFeedUpdatePromise/,
            'route return shares an in-flight incremental update');
        assert.match(home, /else await updateHomeFeed\(\)/,
            'route return fetches only new posts when no update is in flight');
        assert.match(home, /if\(isHomeRouteActive\)\s*\{\s*await applyFetchedTimelineUpdates\(\{\s*preserveAnchor:\s*true\s*\}\)/,
            'a background response does not move the reader after leaving Home');
        assert.match(home, /applyFetchedTimelineUpdates\(\{\s*preserveAnchor:\s*true\s*\}\)/,
            'background feed updates apply without moving the reader');
        assert.match(home, /refreshReason:\s*'pull'[\s\S]*?applyFetchedTimelineUpdates\(\)/,
            'pull-to-refresh immediately applies the response snapshot');

        assert.match(store, /refreshOnAppVisible:\s*async function/);
        assert.match(store, /await inFlightRequest/);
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
