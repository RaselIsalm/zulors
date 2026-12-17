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
