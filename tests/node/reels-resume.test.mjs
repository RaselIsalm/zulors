import assert from 'node:assert/strict';
import test from 'node:test';
import { canResumeReelRoute, readReelCheckpoint, rememberReel } from '../../resources/js/spa/kernel/services/feed-session/reels-resume.js';
import { clearReelLifecyclePosition, getReelLifecyclePosition, rememberReelLifecyclePosition } from '../../resources/js/spa/kernel/services/media/reel-resume-state.js';

test('a same-tab Reel route restores its checkpoint when navigation timing reports navigate', () => {
    const storage = () => {
        const values = new Map();
        return {
            getItem: key => values.get(key) ?? null,
            setItem: (key, value) => values.set(key, value),
            removeItem: key => values.delete(key),
        };
    };
    const history = { state: { position: 2 }, replaceState(state) { this.state = state; } };
    globalThis.window = { localStorage: storage(), sessionStorage: storage(), history, location: { pathname: '/explore/reels/seed' } };
    try {
        const post = { id: 20, hash_id: 'current', type: 'video' };
        rememberReel('user:1', 'seed', post);
        assert.deepEqual(readReelCheckpoint('user:1', 'seed').post, post);
        assert.equal(history.state.position, 2);
        history.state = null;
        assert.equal(canResumeReelRoute('user:1', 'seed'), true);
        assert.equal(canResumeReelRoute('user:2', 'seed'), false);
        assert.equal(canResumeReelRoute('user:1', 'other'), false);
        window.location.pathname = '/explore/reels/other';
        assert.equal(canResumeReelRoute('user:1', 'seed'), false);
        window.__zulorsBoot = { authUserId: 1 };
        rememberReelLifecyclePosition(20, 2.125);
        assert.equal(getReelLifecyclePosition(20), 2.125);
        assert.equal(getReelLifecyclePosition(21), 0);
        window.__zulorsBoot.authUserId = 2;
        assert.equal(getReelLifecyclePosition(20), 0);
        window.__zulorsBoot.authUserId = 1;
        clearReelLifecyclePosition(20);
        assert.equal(getReelLifecyclePosition(20), 0);
    } finally {
        delete globalThis.window;
    }
});
