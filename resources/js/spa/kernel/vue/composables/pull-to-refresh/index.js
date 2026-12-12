import { onUnmounted, ref } from 'vue';

const defaultBlockedTargets = 'button, a, input, textarea, select, [role="dialog"], [data-refresh-gesture-block], [data-reel-swipe-block], [data-no-pull-refresh]';

const usePullToRefresh = function({
	onRefresh,
	scrollTarget = () => window,
	canStart = () => true,
	enabled = () => true,
	thresholdPx = 80,
	maxPullPx = 64,
	blockedTargets = defaultBlockedTargets,
	onError = null
} = {}) {
	const pullDistance = ref(0);
	const isPulling = ref(false);
	const isRefreshing = ref(false);
	let gesture = null;
	let frameId = 0;
	let nextDistance = 0;

	const resolveScrollTarget = () => {
		let target = typeof scrollTarget === 'function' ? scrollTarget() : scrollTarget;
		if(target && typeof target === 'object' && 'value' in target) target = target.value;
		return target;
	};

	const readScrollTop = () => {
		const target = resolveScrollTarget();
		if(!target || target === window || target === document) {
			return window.scrollY || document.documentElement.scrollTop || document.body.scrollTop || 0;
		}
		return target.scrollTop || 0;
	};

	const isAtTop = () => readScrollTop() <= 2;

	const cancelFrame = () => {
		if(frameId) window.cancelAnimationFrame(frameId);
		frameId = 0;
	};

	const setPullDistance = (distance) => {
		nextDistance = Math.max(0, Math.min(maxPullPx, distance));
		if(frameId) return;
		frameId = window.requestAnimationFrame(() => {
			frameId = 0;
			pullDistance.value = nextDistance;
			isPulling.value = nextDistance > 0;
		});
	};

	const resetPull = () => {
		gesture = null;
		cancelFrame();
		nextDistance = 0;
		isPulling.value = false;
		pullDistance.value = 0;
	};

	const triggerRefresh = async () => {
		if(isRefreshing.value || !enabled()) {
			resetPull();
			return false;
		}

		cancelFrame();
		gesture = null;
		isPulling.value = false;
		pullDistance.value = Math.min(maxPullPx, thresholdPx * 0.72);
		isRefreshing.value = true;

		try {
			await onRefresh?.();
			return true;
		}
		catch(error) {
			onError?.(error);
			return false;
		}
		finally {
			isRefreshing.value = false;
			pullDistance.value = 0;
			nextDistance = 0;
		}
	};

	const handleTouchStart = (event) => {
		if(isRefreshing.value || !enabled() || event.touches?.length !== 1 || !isAtTop()) {
			gesture = null;
			return;
		}

		const target = event.target;
		if(target?.closest?.(blockedTargets) || !canStart({ event, scrollTop: readScrollTop() })) {
			gesture = null;
			return;
		}

		const touch = event.touches[0];
		gesture = {
			x: touch.clientX,
			y: touch.clientY,
			axis: null
		};
	};

	const handleTouchMove = (event) => {
		if(!gesture || event.touches?.length !== 1) return;

		const touch = event.touches[0];
		const deltaX = touch.clientX - gesture.x;
		const deltaY = touch.clientY - gesture.y;

		if(!gesture.axis && Math.max(Math.abs(deltaX), Math.abs(deltaY)) >= 6) {
			gesture.axis = Math.abs(deltaX) > Math.abs(deltaY) ? 'horizontal' : 'vertical';
		}

		if(gesture.axis === 'horizontal') {
			setPullDistance(0);
			return;
		}

		if(gesture.axis === 'vertical' && deltaY > 0 && isAtTop()) {
			if(event.cancelable) event.preventDefault();
			setPullDistance(deltaY * 0.72);
			return;
		}

		setPullDistance(0);
	};

	const handleTouchEnd = (event, { forceRefresh = null } = {}) => {
		if(!gesture || event.changedTouches?.length !== 1) {
			resetPull();
			return false;
		}

		const touch = event.changedTouches[0];
		const deltaX = touch.clientX - gesture.x;
		const deltaY = touch.clientY - gesture.y;
		const wasVertical = gesture.axis === 'vertical';
		const eligible = wasVertical && deltaY >= thresholdPx && Math.abs(deltaX) < 40 && isAtTop();
		const shouldRefresh = forceRefresh === null ? eligible : (forceRefresh && eligible);

		gesture = null;
		cancelFrame();
		nextDistance = 0;
		isPulling.value = false;

		if(shouldRefresh) {
			triggerRefresh();
			return true;
		}

		pullDistance.value = 0;
		return false;
	};

	const handleTouchCancel = () => resetPull();

	onUnmounted(resetPull);

	return {
		pullDistance,
		isPulling,
		isRefreshing,
		handleTouchStart,
		handleTouchMove,
		handleTouchEnd,
		handleTouchCancel,
		triggerRefresh,
		resetPull
	};
};

export { usePullToRefresh };
