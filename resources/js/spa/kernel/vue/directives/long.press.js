// Shared long-press directive for touch, pen and mouse input.
// Movement cancels the gesture so normal scrolling remains unaffected.
const longpress = {
	mounted(el, binding) {
		if (typeof binding.value !== 'function') {
			console.warn('v-longpress expects a function as the value');
			return;
		}

		const duration = parseInt(binding.arg, 10) || 400;
		const movementTolerance = 8;
		let timer = null;
		let active = false;
		let triggered = false;
		let suppressClick = false;
		let suppressClickTimer = null;
		let startX = 0;
		let startY = 0;

		const cancel = () => {
			if (timer !== null) {
				clearTimeout(timer);
				timer = null;
			}
			active = false;
		};

		const pointerdown = (event) => {
			if (binding.modifiers?.message && !event.target.closest?.('.chat-bubble-lane, .chat-message-avatar')) return;
			const interactiveSelector = binding.modifiers?.media
				? 'button:not(.chat-media-card), a, input, textarea, select, [contenteditable="true"]'
				: 'button, a, input, textarea, select, video, [contenteditable="true"]';
			const interactiveTarget = event.target.closest?.(interactiveSelector);
			if (interactiveTarget && interactiveTarget !== el) return;
			if (event.isPrimary === false) return;
			if (event.button !== undefined && event.button !== 0) return;

			cancel();
			active = true;
			triggered = false;
			startX = event.clientX;
			startY = event.clientY;
			timer = setTimeout(() => {
				if (! active) return;

				triggered = true;
				binding.value(event);
			}, duration);
		};

		const pointermove = (event) => {
			if (! active) return;

			if (Math.hypot(event.clientX - startX, event.clientY - startY) > movementTolerance) {
				cancel();
			}
		};

		const pointerup = (event) => {
			const wasTriggered = triggered;
			cancel();
			triggered = false;

			if (wasTriggered) {
				suppressClick = true;
				event.preventDefault();

				if (suppressClickTimer !== null) clearTimeout(suppressClickTimer);
				suppressClickTimer = setTimeout(() => {
					suppressClick = false;
					suppressClickTimer = null;
				}, 500);
			}
		};

		const pointercancel = () => {
			cancel();
			triggered = false;
		};

		const pointerleave = () => {
			if (! triggered) cancel();
		};

		const click = (event) => {
			if (! suppressClick) return;

			suppressClick = false;
			event.preventDefault();
			event.stopPropagation();
		};

		const contextmenu = (event) => {
			if (! triggered && ! suppressClick) return;

			event.preventDefault();
			event.stopPropagation();
		};

		const clearSuppressClick = () => {
			if (suppressClickTimer !== null) clearTimeout(suppressClickTimer);
			suppressClickTimer = null;
			suppressClick = false;
		};

		el._longpress = {
			pointerdown,
			pointermove,
			pointerup,
			pointercancel,
			pointerleave,
			click,
			contextmenu,
			clearSuppressClick
		};

		el.addEventListener('pointerdown', pointerdown, { passive: true });
		el.addEventListener('pointermove', pointermove, { passive: true });
		el.addEventListener('pointerup', pointerup, { passive: false });
		el.addEventListener('pointercancel', pointercancel);
		el.addEventListener('pointerleave', pointerleave);
		el.addEventListener('click', click, true);
		el.addEventListener('contextmenu', contextmenu);
	},

	beforeUnmount(el) {
		const listeners = el._longpress;
		if (! listeners) return;

		el.removeEventListener('pointerdown', listeners.pointerdown);
		el.removeEventListener('pointermove', listeners.pointermove);
		el.removeEventListener('pointerup', listeners.pointerup);
		el.removeEventListener('pointercancel', listeners.pointercancel);
		el.removeEventListener('pointerleave', listeners.pointerleave);
		el.removeEventListener('click', listeners.click, true);
		el.removeEventListener('contextmenu', listeners.contextmenu);
		listeners.clearSuppressClick();
		delete el._longpress;
	}
};

export default longpress;
