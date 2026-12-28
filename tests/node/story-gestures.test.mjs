import assert from 'node:assert/strict';
import test from 'node:test';
import {
	STORY_DISMISS_DISTANCE,
	isInteractiveStoryGestureTarget,
	resolveStoryGesture,
	storyTapDirection,
} from '../../resources/js/spa/kernel/services/stories/story-gestures.js';

const gesture = (values) => resolveStoryGesture({ width: 400, height: 800, elapsedMs: 400, ...values });

test('story tap zones use the left 30 percent for previous and right 70 percent for next', () => {
	assert.equal(storyTapDirection(119, 0, 400), 'previous');
	assert.equal(storyTapDirection(121, 0, 400), 'next');
	assert.equal(storyTapDirection(399, 0, 400), 'next');
	assert.equal(storyTapDirection(10, 0, 0), null);
});

test('horizontal story gestures switch creator groups after the swipe threshold', () => {
	assert.equal(gesture({ dx: -61, dy: 6 }).action, 'next-group');
	assert.equal(gesture({ dx: 61, dy: 6 }).action, 'previous-group');
	assert.equal(gesture({ dx: -36, dy: 1, elapsedMs: 50, velocityX: -0.72 }).action, 'next-group');
	assert.equal(gesture({ dx: -35, dy: 1, elapsedMs: 100, velocityX: -0.35 }).action, 'snapback');
});

test('downward drags snap back below threshold and dismiss at distance or flick threshold', () => {
	assert.equal(gesture({ dx: 5, dy: 100 }).action, 'snapback');
	assert.equal(gesture({ dx: 8, dy: STORY_DISMISS_DISTANCE }).action, 'dismiss');
	assert.equal(gesture({ dx: 3, dy: 42, elapsedMs: 50, velocityY: 0.9 }).action, 'dismiss');
	assert.equal(gesture({ dx: 4, dy: -180, velocityY: -1.1 }).action, 'snapback');
});

test('axis lock remains authoritative through diagonal movement after lock', () => {
	assert.equal(gesture({ dx: -65, dy: -60, axisOverride: 'horizontal' }).action, 'next-group');
	assert.equal(gesture({ dx: 100, dy: 20, axisOverride: 'vertical' }).action, 'snapback');
});

test('small diagonal movement and interactive targets do not navigate stories', () => {
	assert.equal(gesture({ dx: 15, dy: 14 }).action, 'none');
	const replyTarget = { matches: (selector) => selector.includes('[data-story-interactive]'), closest: () => null };
	assert.equal(isInteractiveStoryGestureTarget(replyTarget), true);
	assert.equal(isInteractiveStoryGestureTarget({ matches: () => false, closest: () => null }), false);
});
