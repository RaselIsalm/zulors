import { createApp, h, onMounted, reactive, ref } from 'vue';
import { useStoryViewerGestures } from '../../resources/js/spa/kernel/vue/composables/stories/use-story-viewer-gestures.js';

createApp({
	setup() {
		const viewerRef = ref(null);
		const stageRef = ref(null);
		const state = reactive({ group: 1, frame: 1, paused: false, dismissed: false });
		const playerRef = ref(null);
		const pauses = new Set();
		const navigateToGroup = (group, frame) => {
			if (group < 0 || group > 2) return false;
			state.group = group;
			state.frame = frame;
			state.paused = false;
			return true;
		};
		const navigatePreviousStory = () => {
			if (state.frame > 0) state.frame -= 1;
			else if (state.group > 0) navigateToGroup(state.group - 1, 2);
		};
		const navigateNextStory = () => {
			if (state.frame < 2) state.frame += 1;
			else if (state.group < 2) navigateToGroup(state.group + 1, 0);
			else state.dismissed = true;
		};
		const gestures = useStoryViewerGestures({
			viewerRef,
			playerRef,
			adRef: ref(null),
			getGroupIndex: () => state.group,
			getGroupCount: () => 3,
			navigateToGroup,
			navigatePreviousStory,
			navigateNextStory,
			dismiss: () => { state.dismissed = true; },
		});
		onMounted(() => {
			playerRef.value = {
				$el: stageRef.value,
				playerState: state,
				get hasNextItems() { return state.frame < 2; },
				showPrevItem() { if (state.frame <= 0) return false; state.frame -= 1; return true; },
				showNextItem() { if (state.frame >= 2) return false; state.frame += 1; return true; },
				pauseForGesture(reason) {
					const shouldResume = !state.paused;
					if (shouldResume) { pauses.add(reason); state.paused = true; }
					return shouldResume;
				},
				resumeAfterGesture(reason, shouldResume) {
					if (shouldResume) { pauses.delete(reason); state.paused = pauses.size > 0; }
				},
			};
		});
		return () => h('main', {
			ref: viewerRef,
			class: 'viewer',
			style: gestures.viewerStyle.value,
			onPointerdown: gestures.pointerDown,
			onPointermove: gestures.pointerMove,
			onPointerup: gestures.pointerUp,
			onPointercancel: gestures.pointerCancel,
			onTouchstartPassive: gestures.onTouchStart,
			onTouchmove: gestures.onTouchMove,
			onTouchend: gestures.onTouchEnd,
			onTouchcancel: gestures.onTouchCancel,
		}, [h('section', { ref: stageRef, class: 'stage story-gesture-surface' }, [
			h('output', { id: 'state' }, `group=${state.group};frame=${state.frame};paused=${state.paused};dismissed=${state.dismissed}`),
			h('button', { class: 'reply', 'data-story-interactive': '' }, 'Reply'),
		])]);
	},
}).mount('#app');
