<template>
	<div
		class="zulors-pull-refresh-indicator"
		v-bind:class="{
			'zulors-pull-refresh-indicator--visible': isVisible,
			'zulors-pull-refresh-indicator--pulling': pulling,
			'zulors-pull-refresh-indicator--refreshing': refreshing,
			'zulors-pull-refresh-indicator--dark': surface === 'dark'
		}"
		v-bind:style="indicatorStyle"
		v-bind:aria-hidden="!isVisible"
		v-bind:role="isVisible ? 'status' : null"
		v-bind:aria-label="isVisible ? $t('labels.refreshing') : null"
	>
		<span class="zulors-pull-refresh-indicator__icon" v-bind:style="iconStyle">
			<img v-bind:src="$embedder('links.assets_url') + 'assets/logos/favicon.png'" width="24" height="24" alt="" draggable="false">
		</span>
	</div>
</template>

<script>
import { computed, defineComponent } from 'vue';

export default defineComponent({
	props: {
		distance: { type: Number, default: 0 },
		pulling: { type: Boolean, default: false },
		refreshing: { type: Boolean, default: false },
		surface: { type: String, default: 'light' }
	},
	setup: function(props) {
		const isVisible = computed(() => props.distance > 0 || props.refreshing);
		const indicatorStyle = computed(() => ({
			transform: `translate3d(-50%, ${isVisible.value ? Math.max(0, props.distance) : -14}px, 0)`,
			opacity: isVisible.value ? Math.min(1, Math.max(0.24, props.distance / 10)) : 0
		}));
		const iconStyle = computed(() => ({
			transform: `rotate(${Math.min(300, Math.max(0, props.distance * 4))}deg)`
		}));

		return { isVisible, indicatorStyle, iconStyle };
	}
});
</script>

<style scoped>
.zulors-pull-refresh-indicator {
	position: fixed;
	top: calc(var(--mobile-safe-top, env(safe-area-inset-top, 0px)) + 8px);
	left: 50%;
	z-index: 1200;
	width: 38px;
	height: 38px;
	display: grid;
	place-items: center;
	border: 1px solid rgba(20, 26, 36, 0.08);
	border-radius: 9999px;
	background: rgba(255, 255, 255, 0.96);
	box-shadow: 0 5px 18px rgba(16, 24, 40, 0.18);
	pointer-events: none;
	will-change: transform, opacity;
	transition: transform 180ms cubic-bezier(0.2, 0.75, 0.25, 1), opacity 120ms linear;
}

.zulors-pull-refresh-indicator--pulling {
	transition: none;
}

.zulors-pull-refresh-indicator--dark {
	border-color: rgba(255, 255, 255, 0.22);
	background: rgba(11, 13, 18, 0.88);
	box-shadow: 0 5px 20px rgba(0, 0, 0, 0.38);
}

.zulors-pull-refresh-indicator__icon,
.zulors-pull-refresh-indicator__icon img {
	width: 24px;
	height: 24px;
}

.zulors-pull-refresh-indicator__icon {
	display: block;
	will-change: transform;
}

.zulors-pull-refresh-indicator__icon img {
	display: block;
	user-select: none;
}

.zulors-pull-refresh-indicator--refreshing .zulors-pull-refresh-indicator__icon {
	animation: zulors-pull-refresh-spin 720ms linear infinite;
}

@keyframes zulors-pull-refresh-spin {
	to { transform: rotate(360deg); }
}

@media (prefers-reduced-motion: reduce) {
	.zulors-pull-refresh-indicator {
		transition-duration: 80ms;
	}

	.zulors-pull-refresh-indicator--refreshing .zulors-pull-refresh-indicator__icon {
		animation-duration: 1600ms;
	}
}
</style>
