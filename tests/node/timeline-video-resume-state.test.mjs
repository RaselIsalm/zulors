import test from 'node:test';
import assert from 'node:assert/strict';
import {
	clearTimelineVideoResumePosition,
	getTimelineVideoResumePosition,
	rememberTimelineVideoPosition,
} from '../../resources/js/spa/kernel/services/media/timeline-video-resume-state.js';

test('timeline video resume survives route remounts per viewer and expires safely', () => {
	globalThis.window = { __zulorsBoot: { authUserId: 31 } };
	clearTimelineVideoResumePosition(7001);

	assert.equal(rememberTimelineVideoPosition(7001, 18.25, 1000), true);
	assert.equal(getTimelineVideoResumePosition(7001, 60, 1001), 18.25);

	window.__zulorsBoot.authUserId = 32;
	assert.equal(getTimelineVideoResumePosition(7001, 60, 1002), 0, 'positions never cross account scope');

	window.__zulorsBoot.authUserId = 31;
	assert.equal(getTimelineVideoResumePosition(7001, 60, 1000 + 15 * 60 * 1000 + 1), 0, 'stale route positions expire');
	assert.equal(rememberTimelineVideoPosition(7001, 59.8, 1003), true);
	assert.equal(getTimelineVideoResumePosition(7001, 60, 1004), 0, 'a position at the end restarts cleanly');

	delete globalThis.window;
});
