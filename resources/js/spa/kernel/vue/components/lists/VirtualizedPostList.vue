<template>
	<div ref="listElement" v-bind="$attrs">
		<div aria-hidden="true" v-bind:style="{ height: `${windowRange.top}px` }"></div>
		<div
			v-for="entry in visibleItems"
			v-bind:key="entry.key"
			v-bind:ref="(element) => setItemElement(entry.key, element)"
			v-bind:data-virtualized-item-key="entry.key"
		class="virtualized-post-list-item">
			<slot v-bind:item="entry.item" v-bind:index="entry.index"></slot>
		</div>
		<div aria-hidden="true" v-bind:style="{ height: `${windowRange.bottom}px` }"></div>
	</div>
</template>

<script>
	import { computed, defineComponent, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
	import { calculateVirtualPostWindow } from '@/kernel/services/virtual-posts/index.js';

	export default defineComponent({
		inheritAttrs: false,
		props: {
			items: {
				type: Array,
				default: () => []
			},
			getKey: {
				type: Function,
				default: (item, index) => item?.hash_id || item?.id || index
			},
			estimatedItemHeight: {
				type: Number,
				default: 680
			},
			threshold: {
				type: Number,
				default: 30
			},
			overscan: {
				type: Number,
				default: 3
			}
		},
		setup(props, { expose }) {
			const listElement = ref(null);
			const initialCount = props.items.length;
			const initialVisibleCount = typeof window !== 'undefined'
				? Math.ceil(window.innerHeight / Math.max(1, props.estimatedItemHeight)) + props.overscan * 2 + 1
				: 9;
			const initialEnd = initialCount <= props.threshold
				? initialCount - 1
				: Math.min(initialCount - 1, initialVisibleCount - 1);
			const initialEstimate = Math.max(1, Number(props.estimatedItemHeight) || 680);
			const initialVirtualized = initialCount > props.threshold;
			const windowRange = ref({
				start: 0,
				end: initialEnd,
				top: 0,
				bottom: initialVirtualized ? Math.max(0, (initialCount - initialEnd - 1) * initialEstimate) : 0,
				total: initialCount * initialEstimate
			});
			const heightByKey = new Map();
			const elementByKey = new Map();
			const keyByElement = new WeakMap();
			const scrollAnchorRestoreTolerancePx = 64;
			const heightVersion = ref(0);
			let resizeObserver = null;
			let scrollFrame = 0;
			let isRestoringAnchor = false;

			const rows = computed(() => props.items.map((item, index) => ({
				item,
				index,
				key: String(props.getKey(item, index))
			})));

			const averageItemHeight = computed(() => {
				heightVersion.value;
				const heights = Array.from(heightByKey.values()).filter((height) => height > 0);

				if(! heights.length) {
					return Math.max(1, Number(props.estimatedItemHeight) || 680);
				}

				const recentHeights = heights.slice(-30);

				return recentHeights.reduce((total, height) => total + height, 0) / recentHeights.length;
			});

			const visibleItems = computed(() => rows.value.slice(windowRange.value.start, windowRange.value.end + 1));

			const measure = (element, key) => {
				if(! element?.getBoundingClientRect) {
					return;
				}

				const height = Math.max(1, Math.round(element.getBoundingClientRect().height));

				if(heightByKey.get(key) !== height) {
					heightByKey.set(key, height);
					heightVersion.value++;
				}
			};

			const setItemElement = (key, element) => {
				const previousElement = elementByKey.get(key);

				if(! element) {
					if(previousElement) {
						resizeObserver?.unobserve(previousElement);
						elementByKey.delete(key);
					}

					return;
				}

				const node = element.$el || element;

				if(previousElement && previousElement !== node) {
					resizeObserver?.unobserve(previousElement);
				}

				elementByKey.set(key, node);
				keyByElement.set(node, key);
				resizeObserver?.observe(node);
				measure(node, key);
			};

			const updateWindow = () => {
				if(isRestoringAnchor || ! listElement.value || typeof window === 'undefined') {
					return;
				}

				const rowsNow = rows.value;
				const estimatedHeight = averageItemHeight.value;
				const heights = rowsNow.map((row) => heightByKey.get(row.key) || estimatedHeight);
				const listTop = listElement.value.getBoundingClientRect().top + window.scrollY;
				const range = calculateVirtualPostWindow(
					heights,
					Math.max(0, window.scrollY - listTop),
					window.innerHeight,
					{ threshold: props.threshold, overscan: props.overscan }
				);

				windowRange.value = range;
			};

			const scheduleWindowUpdate = () => {
				if(scrollFrame || typeof window === 'undefined') {
					return;
				}

				const update = () => {
					scrollFrame = 0;
					updateWindow();
				};

				scrollFrame = typeof window.requestAnimationFrame === 'function'
					? window.requestAnimationFrame(update)
					: window.setTimeout(update, 16);
			};

			const captureScrollAnchor = () => {
				if(typeof window === 'undefined') return null;

				const viewportHeight = window.innerHeight || 0;
				const visible = Array.from(elementByKey.entries())
					.map(([key, element]) => ({ key, rect: element.getBoundingClientRect() }))
					.filter(({ rect }) => rect.bottom > 0 && rect.top < viewportHeight)
					.sort((left, right) => left.rect.top - right.rect.top)[0];

				return visible ? { key: visible.key, top: visible.rect.top } : null;
			};

			const getScrollContainer = () => {
				let element = listElement.value;

				while(element && element !== document.documentElement) {
					const style = window.getComputedStyle(element);
					if(element.scrollHeight > element.clientHeight + 1 && ['auto', 'scroll'].includes(style.overflowY)) {
						return element;
					}
					element = element.parentElement;
				}

				return document.scrollingElement || document.documentElement;
			};

			const scrollToTop = () => {
				if(typeof window === 'undefined') return false;

				const scrollElement = getScrollContainer();
				const previousScrollBehavior = scrollElement.style.scrollBehavior;
				scrollElement.style.scrollBehavior = 'auto';
				scrollElement.scrollTo({ top: 0, left: 0, behavior: 'instant' });
				scrollElement.style.scrollBehavior = previousScrollBehavior;
				scheduleWindowUpdate();

				return true;
			};

			const restoreScrollAnchor = async (anchor) => {
				if(!anchor || !listElement.value || typeof window === 'undefined') return false;

				isRestoringAnchor = true;
				try {
					await nextTick();

					const currentRows = rows.value;
					const index = currentRows.findIndex((row) => row.key === String(anchor.key));
					if(index < 0) return false;

					const estimatedHeight = averageItemHeight.value;
					const heights = currentRows.map((row) => heightByKey.get(row.key) || estimatedHeight);
					const start = Math.max(0, index - props.overscan);
					const end = Math.min(currentRows.length - 1, index + props.overscan);
					const total = heights.reduce((sum, height) => sum + height, 0);
					const top = heights.slice(0, start).reduce((sum, height) => sum + height, 0);
					const bottom = heights.slice(end + 1).reduce((sum, height) => sum + height, 0);
					windowRange.value = { start, end, top, bottom, total };

					for(let attempt = 0; attempt < 12; attempt++) {
						await nextTick();
						await new Promise((resolve) => window.setTimeout(resolve, 16));

						const element = elementByKey.get(String(anchor.key));
						if(!element) continue;

						const currentTop = element.getBoundingClientRect().top;
						const correction = currentTop - anchor.top;
						if(Math.abs(correction) <= 1) continue;

						const scrollElement = getScrollContainer();
						const currentScrollTop = scrollElement === document.scrollingElement
							? window.scrollY
							: scrollElement.scrollTop;
						const previousScrollBehavior = scrollElement.style.scrollBehavior;
						scrollElement.style.scrollBehavior = 'auto';
						scrollElement.scrollTo({ top: Math.max(0, currentScrollTop + correction), left: 0, behavior: 'instant' });
						scrollElement.style.scrollBehavior = previousScrollBehavior;
					}

					const restoredElement = elementByKey.get(String(anchor.key));
					if(!restoredElement) return false;

					const finalTop = restoredElement.getBoundingClientRect().top;
					if(Math.abs(finalTop - anchor.top) > 1) {
						const scrollElement = getScrollContainer();
						const currentScrollTop = scrollElement === document.scrollingElement
							? window.scrollY
							: scrollElement.scrollTop;
						const maxScrollTop = Math.max(0, scrollElement.scrollHeight - scrollElement.clientHeight);
						const targetScrollTop = Math.max(0, Math.min(maxScrollTop, currentScrollTop + finalTop - anchor.top));
						const previousScrollBehavior = scrollElement.style.scrollBehavior;
						scrollElement.style.scrollBehavior = 'auto';
						scrollElement.scrollTo({ top: targetScrollTop, left: 0, behavior: 'instant' });
						scrollElement.style.scrollBehavior = previousScrollBehavior;
						await nextTick();
						await new Promise((resolve) => window.setTimeout(resolve, 16));
					}

					const restoredTop = restoredElement.getBoundingClientRect().top;
					const scrollElement = getScrollContainer();
					const currentScrollTop = scrollElement === document.scrollingElement
						? window.scrollY
						: scrollElement.scrollTop;
					const maxScrollTop = Math.max(0, scrollElement.scrollHeight - scrollElement.clientHeight);
					const isAtScrollBoundary = currentScrollTop <= 1 || currentScrollTop >= maxScrollTop - 1;
					return Math.abs(restoredTop - anchor.top) <= scrollAnchorRestoreTolerancePx
						|| (isAtScrollBoundary && restoredTop >= 0 && restoredTop < window.innerHeight);
				}
				finally {
					isRestoringAnchor = false;
					scheduleWindowUpdate();
				}
			};

			expose({ captureScrollAnchor, restoreScrollAnchor, scrollToTop });

			watch(() => props.items.map((item, index) => String(props.getKey(item, index))).join('|'), () => {
				const currentKeys = new Set(rows.value.map((row) => row.key));

				heightByKey.forEach((_, key) => {
					if(! currentKeys.has(key)) {
						heightByKey.delete(key);
						heightVersion.value++;
					}
				});

				nextTick(scheduleWindowUpdate);
			}, { flush: 'post' });

			watch(heightVersion, () => nextTick(scheduleWindowUpdate));

			onMounted(() => {
				if(typeof ResizeObserver !== 'undefined') {
					resizeObserver = new ResizeObserver((entries) => {
						entries.forEach((entry) => {
							const key = keyByElement.get(entry.target);
							const height = Math.max(1, Math.round(entry.contentRect.height));

							if(key !== undefined && heightByKey.get(key) !== height) {
								heightByKey.set(key, height);
								heightVersion.value++;
							}
						});
					});

					elementByKey.forEach((element) => resizeObserver.observe(element));
				}

				window.addEventListener('scroll', scheduleWindowUpdate, { passive: true });
				window.addEventListener('resize', scheduleWindowUpdate, { passive: true });
				scheduleWindowUpdate();
			});

			onUnmounted(() => {
				if(typeof window !== 'undefined') {
					window.removeEventListener('scroll', scheduleWindowUpdate);
					window.removeEventListener('resize', scheduleWindowUpdate);
					if(scrollFrame && typeof window.cancelAnimationFrame === 'function') {
						window.cancelAnimationFrame(scrollFrame);
					}
					else if(scrollFrame) {
						window.clearTimeout(scrollFrame);
					}
				}

				resizeObserver?.disconnect();
				resizeObserver = null;
			});

			return {
				listElement,
				visibleItems,
				windowRange,
				setItemElement,
				captureScrollAnchor,
				restoreScrollAnchor,
				scrollToTop
			};
		}
	});
</script>
