import { reactive } from 'vue';
import { colibriFollow } from '@/kernel/services/follows/index.js';

const followStates = reactive(new Map());
const pendingFollowIds = reactive(new Set());

const normalizeId = (id) => String(Number(id || 0));

const getFollowState = (id, initial = {}) => {
	const key = normalizeId(id);

	if (key === '0') {
		return reactive({ following: false, requested: false, can_follow: false, requires_approval: false });
	}

	if (!followStates.has(key)) {
		followStates.set(key, reactive({
			following: Boolean(initial.following),
			requested: Boolean(initial.requested),
			can_follow: initial.can_follow,
			requires_approval: Boolean(initial.requires_approval)
		}));
	}

	const state = followStates.get(key);
	if (Object.prototype.hasOwnProperty.call(initial, 'can_follow')) {
		state.can_follow = Boolean(initial.can_follow);
	}
	if (Object.prototype.hasOwnProperty.call(initial, 'requires_approval')) {
		state.requires_approval = Boolean(initial.requires_approval);
	}

	return state;
};

const isFollowPending = (id) => pendingFollowIds.has(normalizeId(id));

const toggleFollow = async (id, initial = {}) => {
	const key = normalizeId(id);
	const followableId = Number(id || 0);

	if (!followableId || isFollowPending(followableId)) {
		return false;
	}

	const state = getFollowState(followableId, initial);
	const previous = {
		following: state.following,
		requested: state.requested
	};
	const isRemovingFollow = state.following || state.requested;

	if (isRemovingFollow) {
		state.following = false;
		state.requested = false;
	}
	else if (state.requires_approval) {
		state.following = false;
		state.requested = true;
	}
	else {
		state.following = true;
		state.requested = false;
	}

	pendingFollowIds.add(key);

	try {
		const response = await colibriFollow().user(followableId).follow();
		const confirmed = response?.relationship?.follow;

		if (confirmed && typeof confirmed === 'object') {
			state.following = Boolean(confirmed.following);
			state.requested = Boolean(confirmed.requested);

			if(typeof window !== 'undefined') {
				window.dispatchEvent(new CustomEvent('zulors:follow-state-changed', {
					detail: {
						userId: followableId,
						following: state.following,
						requested: state.requested
					}
				}));
			}

			return true;
		}

		state.following = previous.following;
		state.requested = previous.requested;
		return false;
	}
	catch (error) {
		state.following = previous.following;
		state.requested = previous.requested;
		return false;
	}
	finally {
		pendingFollowIds.delete(key);
	}
};

export { getFollowState, isFollowPending, toggleFollow };
