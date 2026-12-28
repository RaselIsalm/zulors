export const STORY_GESTURE_SLOP = 10;
export const STORY_HOLD_DELAY_MS = 250;
export const STORY_GROUP_SWIPE_DISTANCE = 60;
export const STORY_GROUP_FLICK_DISTANCE = 30;
export const STORY_GROUP_FLICK_VELOCITY = 0.5;
export const STORY_DISMISS_DISTANCE = 140;
export const STORY_DISMISS_FLICK_DISTANCE = 40;
export const STORY_DISMISS_FLICK_VELOCITY = 0.65;

const interactiveSelector = [
	'[data-story-interactive]',
	'button',
	'a[href]',
	'input',
	'textarea',
	'select',
	'[contenteditable="true"]',
	'[role="button"]',
	'[role="menuitem"]',
].join(',');

export function isInteractiveStoryGestureTarget(target, path = []) {
	const candidates = path.length ? path : [target];

	return candidates.some((candidate) => {
		if (!candidate || typeof candidate !== 'object') return false;
		if (candidate.matches?.(interactiveSelector)) return true;
		return candidate.closest?.(interactiveSelector) != null;
	});
}

export function resolveStoryGesture({ dx, dy, elapsedMs, velocityX = 0, velocityY = 0, width = 0, height = 0, axisOverride = null }) {
	const distanceX = Math.abs(dx);
	const distanceY = Math.abs(dy);
	const axis = axisOverride || (distanceX >= distanceY * 1.25 ? 'horizontal'
		: distanceY >= distanceX * 1.25 ? 'vertical'
			: 'ambiguous');

	if (axis === 'ambiguous' || Math.max(distanceX, distanceY) < STORY_GESTURE_SLOP) {
		return { axis, action: 'none' };
	}

	if (axis === 'vertical') {
		const threshold = Math.min(STORY_DISMISS_DISTANCE, Math.max(96, height * 0.25));
		const distanceDismiss = dy >= threshold;
		const flickDismiss = dy >= STORY_DISMISS_FLICK_DISTANCE && velocityY >= STORY_DISMISS_FLICK_VELOCITY;

		return { axis, action: distanceDismiss || flickDismiss ? 'dismiss' : 'snapback' };
	}

	const distanceSwipe = distanceX >= STORY_GROUP_SWIPE_DISTANCE;
	const flickSwipe = distanceX >= STORY_GROUP_FLICK_DISTANCE && Math.abs(velocityX) >= STORY_GROUP_FLICK_VELOCITY;

	if (distanceSwipe || flickSwipe) {
		return { axis, action: dx < 0 ? 'next-group' : 'previous-group' };
	}

	return { axis, action: 'snapback' };
}

export function storyTapDirection(clientX, left, width) {
	if (!Number.isFinite(width) || width <= 0) return null;
	return clientX - left <= width * 0.3 ? 'previous' : 'next';
}
