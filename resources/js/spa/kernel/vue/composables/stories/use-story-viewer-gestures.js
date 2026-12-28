import { computed, onBeforeUnmount, ref } from 'vue';
import {
	STORY_GESTURE_SLOP,
	STORY_HOLD_DELAY_MS,
	isInteractiveStoryGestureTarget,
	resolveStoryGesture,
	storyTapDirection,
} from '@/kernel/services/stories/story-gestures.js';

const now = () => (typeof performance !== 'undefined' ? performance.now() : Date.now());

export function useStoryViewerGestures({ viewerRef, playerRef, adRef, getGroupIndex, getGroupCount, navigateToGroup, navigatePreviousStory, navigateNextStory, dismiss }) {
	const dragY = ref(0);
	const settling = ref(false);
	const opacity = ref(1);
	let activePointer = null;
	let holdTimer = null;
	let settleTimer = null;
	let closeTimer = null;
	let pausedByGesture = false;
	let pauseReason = null;
	const reducedMotion = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
	const settleDuration = () => reducedMotion() ? 0 : 200;

	const viewerStyle = computed(() => ({
		transform: dragY.value > 0 ? `translate3d(0, ${dragY.value}px, 0) scale(${Math.max(0.96, 1 - dragY.value / 5000)})` : undefined,
		transition: settling.value ? `transform ${settleDuration()}ms cubic-bezier(.2,.75,.25,1), opacity ${settleDuration()}ms ease` : 'none',
		opacity: opacity.value,
		willChange: dragY.value > 0 || settling.value ? 'transform, opacity' : undefined,
	}));

	const setGesturePause = (reason) => {
		pauseReason = reason;
		const player = playerRef.value;
		if (player?.pauseForGesture) {
			pausedByGesture = player.pauseForGesture(reason);
			return;
		}
		pausedByGesture = adRef.value?.pauseForGesture?.(reason) === true;
	};

	const resumeGesturePause = () => {
		if (!pauseReason) return;
		if (playerRef.value?.resumeAfterGesture) playerRef.value.resumeAfterGesture(pauseReason, pausedByGesture);
		else adRef.value?.resumeAfterGesture?.(pauseReason, pausedByGesture);
		pauseReason = null;
		pausedByGesture = false;
	};

	const clearHoldTimer = () => {
		if (holdTimer) clearTimeout(holdTimer);
		holdTimer = null;
	};

	const resetMotion = () => {
		settling.value = true;
		dragY.value = 0;
		opacity.value = 1;
		if (settleTimer) clearTimeout(settleTimer);
		settleTimer = setTimeout(() => {
			settling.value = false;
			settleTimer = null;
		}, settleDuration() + 10);
	};

	const pointerPath = (event) => typeof event.composedPath === 'function' ? event.composedPath() : [];
	const isGestureSurface = (event) => {
		const path = pointerPath(event);
		return path.some((node) => node?.matches?.('.story-gesture-surface, [data-story-group-card]'))
			|| event.target?.closest?.('.story-gesture-surface, [data-story-group-card]') != null;
	};

	const pointerDown = (event) => {
		if (activePointer || event.isPrimary === false || (event.pointerType === 'mouse' && event.button !== 0)) return;
		if (isInteractiveStoryGestureTarget(event.target, pointerPath(event)) || !isGestureSurface(event)) return;

		clearHoldTimer();
		if (settleTimer) clearTimeout(settleTimer);
		settling.value = false;
		activePointer = {
			id: event.pointerId ?? 'legacy-touch',
			startX: event.clientX,
			startY: event.clientY,
			lastX: event.clientX,
			lastY: event.clientY,
			startedAt: now(),
			lastAt: now(),
			axis: null,
			phase: 'pending',
			samples: [{ x: event.clientX, y: event.clientY, at: now() }],
			target: event.target,
			path: pointerPath(event),
		};

		try { event.currentTarget?.setPointerCapture?.(activePointer.id); } catch (_) {}
		holdTimer = setTimeout(() => {
			if (!activePointer || activePointer.phase !== 'pending') return;
			activePointer.phase = 'hold';
			setGesturePause('gesture-hold');
		}, STORY_HOLD_DELAY_MS);
	};

	const pointerMove = (event) => {
		if (!activePointer || (event.pointerId != null && event.pointerId !== activePointer.id)) return;
		const pointer = activePointer;
		const at = now();
		const dx = event.clientX - pointer.startX;
		const dy = event.clientY - pointer.startY;
		const distanceX = Math.abs(dx);
		const distanceY = Math.abs(dy);
		pointer.lastX = event.clientX;
		pointer.lastY = event.clientY;
		pointer.lastAt = at;
		pointer.samples.push({ x: event.clientX, y: event.clientY, at });
		pointer.samples = pointer.samples.filter((sample) => at - sample.at <= 120);

		if (pointer.phase === 'pending' && Math.max(distanceX, distanceY) >= STORY_GESTURE_SLOP) {
			clearHoldTimer();
			if (distanceX >= distanceY * 1.25) {
				pointer.axis = 'horizontal';
				pointer.phase = 'horizontal';
				setGesturePause('gesture-swipe');
			} else if (distanceY >= distanceX * 1.25) {
				pointer.axis = 'vertical';
				pointer.phase = 'vertical';
				setGesturePause('gesture-drag');
			} else if (Math.max(distanceX, distanceY) >= STORY_GESTURE_SLOP * 2) {
				pointer.axis = 'ambiguous';
				pointer.phase = 'ambiguous';
			}
		}

		if (pointer.phase === 'hold' && Math.max(distanceX, distanceY) >= STORY_GESTURE_SLOP) {
			if (distanceX >= distanceY * 1.25) {
				pointer.axis = 'horizontal';
				pointer.phase = 'horizontal';
			} else if (distanceY >= distanceX * 1.25) {
				pointer.axis = 'vertical';
				pointer.phase = 'vertical';
			}
		}

		if (pointer.phase === 'vertical') {
			dragY.value = Math.max(0, dy);
			opacity.value = Math.max(0.7, 1 - dragY.value / Math.max(600, window.innerHeight * 1.5));
		}

		if (pointer.phase === 'horizontal' || pointer.phase === 'vertical' || pointer.phase === 'ambiguous') {
			event.preventDefault?.();
		}
	};

	const velocityFromSamples = (pointer) => {
		const latest = pointer.samples[pointer.samples.length - 1];
		const earliest = pointer.samples.find((sample) => latest.at - sample.at >= 35) || pointer.samples[0];
		const elapsed = Math.max(1, latest.at - earliest.at);
		return { x: (latest.x - earliest.x) / elapsed, y: (latest.y - earliest.y) / elapsed };
	};

	const activeSlideRect = () => {
		const playerElement = playerRef.value?.$el;
		const activeSlide = viewerRef.value?.querySelector?.('.is-active-story-slide');
		return playerElement?.getBoundingClientRect?.() || activeSlide?.getBoundingClientRect?.() || null;
	};

	const navigateGroup = (direction, initialFrameIndex = 0) => {
		const nextIndex = getGroupIndex() + direction;
		if (nextIndex < 0 || nextIndex >= getGroupCount()) return false;
		return navigateToGroup(nextIndex, initialFrameIndex) !== false;
	};

	const finishPointer = (event, cancelled = false) => {
		if (!activePointer || (event.pointerId != null && event.pointerId !== activePointer.id)) return;
		clearHoldTimer();
		const pointer = activePointer;
		const elapsedMs = now() - pointer.startedAt;
		const dx = event.clientX - pointer.startX;
		const dy = event.clientY - pointer.startY;
		pointer.samples.push({ x: event.clientX, y: event.clientY, at: now() });
		pointer.samples = pointer.samples.filter((sample) => now() - sample.at <= 120);
		const velocity = velocityFromSamples(pointer);
		activePointer = null;

		if (cancelled) {
			resetMotion();
			resumeGesturePause();
			return;
		}

		if (pointer.phase === 'hold') {
			resumeGesturePause();
			return;
		}

		if (pointer.phase === 'vertical') {
			const result = resolveStoryGesture({ dx, dy, elapsedMs, velocityX: velocity.x, velocityY: velocity.y, height: window.innerHeight, axisOverride: 'vertical' });
			if (result.action === 'dismiss') {
				settling.value = true;
				dragY.value = window.innerHeight;
				opacity.value = 0.75;
				if (closeTimer) clearTimeout(closeTimer);
				closeTimer = setTimeout(() => {
					closeTimer = null;
					dismiss();
				}, settleDuration() + 20);
				return;
			}
			resetMotion();
			resumeGesturePause();
			return;
		}

		if (pointer.phase === 'horizontal') {
			const result = resolveStoryGesture({ dx, dy, elapsedMs, velocityX: velocity.x, velocityY: velocity.y, width: window.innerWidth, height: window.innerHeight, axisOverride: 'horizontal' });
			const moved = result.action === 'next-group' ? navigateGroup(1) : result.action === 'previous-group' ? navigateGroup(-1) : false;
			resetMotion();
			if (!moved) resumeGesturePause();
			return;
		}

		if (pointer.phase !== 'pending' || elapsedMs >= STORY_HOLD_DELAY_MS || Math.max(Math.abs(dx), Math.abs(dy)) >= STORY_GESTURE_SLOP) {
			resumeGesturePause();
			return;
		}

		const clickedCard = pointer.path.some((node) => node?.matches?.('[data-story-group-card]'))
			|| pointer.target?.closest?.('[data-story-group-card]');
		const card = clickedCard && (pointer.path.find((node) => node?.matches?.('[data-story-group-index]'))
			|| pointer.target?.closest?.('[data-story-group-index]'));
		if (card) {
			const cardIndex = Number(card.dataset.storyGroupIndex);
			if (Number.isInteger(cardIndex) && cardIndex !== getGroupIndex()) navigateToGroup(cardIndex, 0);
			return;
		}

		const rect = activeSlideRect();
		if (!rect || event.clientX < rect.left || event.clientX > rect.right) return;
		const direction = storyTapDirection(event.clientX, rect.left, rect.width);
		if (direction === 'previous') navigatePreviousStory();
		else if (direction === 'next') navigateNextStory();
	};

	const pointerUp = (event) => finishPointer(event, false);
	const pointerCancel = (event) => finishPointer(event, true);

	const touchPoint = (event, identifier = null) => {
		const points = event.changedTouches || event.touches;
		return Array.from(points || []).find((point) => identifier == null || point.identifier === identifier) || null;
	};
	const normalizedTouch = (touch, pointerId) => ({
		clientX: touch.clientX,
		clientY: touch.clientY,
		pointerId,
		pointerType: 'touch',
		isPrimary: true,
		button: 0,
	});
	const onTouchStart = (event) => {
		if (typeof window !== 'undefined' && 'PointerEvent' in window) return;
		if (event.touches?.length > 1) {
			if (activePointer) finishPointer({ pointerId: activePointer.id }, true);
			return;
		}
		const touch = touchPoint(event);
		if (!touch) return;
		pointerDown({ ...normalizedTouch(touch, 'legacy-touch'), target: event.target, currentTarget: event.currentTarget, composedPath: () => event.composedPath?.() || [], preventDefault: () => event.preventDefault() });
		if (activePointer) activePointer.id = touch.identifier;
	};
	const onTouchMove = (event) => {
		if (typeof window !== 'undefined' && 'PointerEvent' in window) return;
		if (event.touches?.length > 1) {
			if (activePointer) finishPointer({ pointerId: activePointer.id }, true);
			return;
		}
		const touch = touchPoint(event, activePointer?.id);
		if (!touch) return;
		pointerMove({ ...normalizedTouch(touch, activePointer.id), target: event.target, currentTarget: event.currentTarget, preventDefault: () => event.preventDefault() });
	};
	const onTouchEnd = (event) => {
		if (typeof window !== 'undefined' && 'PointerEvent' in window) return;
		const touch = touchPoint(event, activePointer?.id);
		if (!touch) return;
		finishPointer(normalizedTouch(touch, activePointer.id));
	};
	const onTouchCancel = (event) => {
		if (typeof window !== 'undefined' && 'PointerEvent' in window) return;
		const touch = touchPoint(event, activePointer?.id);
		if (!touch) return;
		finishPointer(normalizedTouch(touch, activePointer.id), true);
	};

	onBeforeUnmount(() => {
		clearHoldTimer();
		if (settleTimer) clearTimeout(settleTimer);
		if (closeTimer) clearTimeout(closeTimer);
		resumeGesturePause();
	});

	return {
		viewerStyle,
		pointerDown,
		pointerMove,
		pointerUp,
		pointerCancel,
		onTouchStart,
		onTouchMove,
		onTouchEnd,
		onTouchCancel,
	};
}
