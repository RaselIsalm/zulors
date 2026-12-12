export function resolveReelTouchAction({
	startIndex = 0,
	deltaX = 0,
	deltaY = 0,
	scrollTop = 0,
	refreshThreshold = 80,
	swipeThreshold = 35,
	horizontalTolerance = 40,
} = {}) {
	const x = Number(deltaX || 0);
	const y = Number(deltaY || 0);
	const index = Math.max(0, Math.trunc(Number(startIndex) || 0));

	if(Math.abs(x) >= horizontalTolerance && Math.abs(x) >= Math.abs(y) * 0.8) {
		return null;
	}

	if(y >= refreshThreshold && index === 0 && Number(scrollTop || 0) <= 2) {
		return 'refresh';
	}

	if(y <= -swipeThreshold) {
		return 'next';
	}

	if(y >= swipeThreshold && index > 0) {
		return 'previous';
	}

	return null;
}
