import test from 'node:test';
import assert from 'node:assert/strict';
import { retryRealtime } from '../../resources/js/spa/kernel/websockets/brd/connection.js';

test('recovery keeps the client and restarts a stalled transport once', () => {
    const calls = [];
    const pusher = {
        connection: { state: 'unavailable' },
        disconnect() { calls.push('disconnect'); this.connection.state = 'disconnected'; },
        connect() { calls.push('connect'); this.connection.state = 'connecting'; },
    };
    assert.equal(retryRealtime(pusher, false), false);
    assert.equal(retryRealtime(pusher, true), true);
    assert.equal(retryRealtime(pusher, true), false);
    assert.deepEqual(calls, ['disconnect', 'connect']);
    pusher.connection.state = 'disconnected';
    assert.equal(retryRealtime(pusher, true), true);
    assert.deepEqual(calls, ['disconnect', 'connect', 'connect']);
});

test('no extra connection is created when online, disabled or starting', () => {
    for (const state of ['connected', 'disabled', 'connecting', 'initializing']) {
        assert.equal(retryRealtime({ connection: { state } }, true), false);
    }
    assert.equal(retryRealtime(null, true), false);
});
