import test from 'node:test';
import assert from 'node:assert/strict';

import { resolveReelTouchAction } from '../../resources/js/spa/kernel/services/feed-session/reels-touch-navigation.js';

test('an upward gesture advances exactly one reel regardless of swipe distance', () => {
	assert.equal(resolveReelTouchAction({ startIndex: 2, deltaY: -640 }), 'next');
});

test('a downward gesture goes back from a middle reel and refreshes at the first reel', () => {
	assert.equal(resolveReelTouchAction({ startIndex: 3, deltaY: 120 }), 'previous');
	assert.equal(resolveReelTouchAction({ startIndex: 0, deltaY: 120, scrollTop: 0 }), 'refresh');
	assert.equal(resolveReelTouchAction({ startIndex: 0, deltaY: 50, scrollTop: 0 }), null);
});

test('horizontal tab gestures and pull gestures below the scroll top do not trigger reel navigation', () => {
	assert.equal(resolveReelTouchAction({ startIndex: 0, deltaX: 150, deltaY: 20 }), null);
	assert.equal(resolveReelTouchAction({ startIndex: 0, deltaY: 120, scrollTop: 16 }), null);
});
