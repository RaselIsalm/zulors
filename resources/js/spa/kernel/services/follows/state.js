import { reactive } from 'vue';
import { colibriFollow } from '@/kernel/services/follows/index.js';

const followStates = reactive(new Map());
const pendingFollowIds = reactive(new Set());
const followVersions = new Map();

const normalizeId = (id) => String(Number(id || 0));
const viewerScope = () => String(typeof window !== 'undefined'
    ? window.__zulorsBoot?.authUserId ?? window.__zulorsBoot?.serverAuthUserId ?? 'guest'
    : 'guest');
const stateKey = (id) => `${viewerScope()}:${normalizeId(id)}`;

if(typeof window !== 'undefined') {
    window.addEventListener('zulors:account-scope-changed', () => {
        followStates.clear();
        pendingFollowIds.clear();
        followVersions.clear();
    });
}

const getFollowState = (id, initial = {}) => {
    const key = stateKey(id);

	if (normalizeId(id) === '0') {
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
    const incomingVersion = Number(initial.observed_at || 0);
    const currentVersion = followVersions.get(key) || 0;
    if(!pendingFollowIds.has(key) && (currentVersion === 0 || incomingVersion > currentVersion)) {
        for(const field of ['following', 'requested']) {
            if(Object.prototype.hasOwnProperty.call(initial, field)) state[field] = Boolean(initial[field]);
        }
        followVersions.set(key, incomingVersion);
    }
	if (Object.prototype.hasOwnProperty.call(initial, 'can_follow')) {
		state.can_follow = Boolean(initial.can_follow);
	}
	if (Object.prototype.hasOwnProperty.call(initial, 'requires_approval')) {
		state.requires_approval = Boolean(initial.requires_approval);
	}

	return state;
};

const isFollowPending = (id) => pendingFollowIds.has(stateKey(id));

const toggleFollow = async (id, initial = {}) => {
	const key = stateKey(id);
    const scope = viewerScope();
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
        if(scope !== viewerScope()) return false;
		const confirmed = response?.relationship?.follow;

		if (confirmed && typeof confirmed === 'object') {
            followVersions.set(key, Number(confirmed.observed_at || Date.now()));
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
