import test from 'node:test';
import assert from 'node:assert/strict';
import { reconcileHistoryWindow } from '../../resources/js/spa/kernel/helpers/chat/history-window.js';
const message = id => ({ id, content: 'Message ' + id });
const ids = rows => rows.map(row => row.id);

test('latest snapshot reconciles hidden and hard-deleted rows without discarding older history', () => {
    const existing = [1, 2, 3, 4, 5, 6].map(message);
    assert.deepEqual(ids(reconcileHistoryWindow(existing, [message(4), message(6)], { hasMore: true })), [1, 2, 3, 4, 6]);
    assert.deepEqual(ids(reconcileHistoryWindow(existing, [], { hasMore: false })), []);
});
test('a late snapshot cannot resurrect a viewer tombstone or overwrite a newer reaction', () => {
    const existing = [message(1), { ...message(3), content: 'New revision' }];
    const changes = { 2: 11, 3: 12 };
    const result = reconcileHistoryWindow(existing, [1, 2, 3].map(message), { changes, version: 10 });
    assert.deepEqual(ids(result), [1, 3]);
    assert.equal(result[1].content, 'New revision');
});
test('messages received after a request starts survive an overlapping latest page', () => {
    const result = reconcileHistoryWindow([1, 2, 3, 4].map(message), [message(2), message(3)], { knownIds: new Set(['1', '2', '3']) });
    assert.deepEqual(ids(result), [1, 2, 3, 4]);
});
test('jumping around and back to latest replaces disjoint windows; older paging stays continuous', () => {
    const prior = Array.from({ length: 150 }, (_, n) => message(n + 1));
    const target = Array.from({ length: 30 }, (_, n) => message(n + 61));
    assert.deepEqual(ids(reconcileHistoryWindow(prior, target, { replace: true })), ids(target));
    const latest = Array.from({ length: 30 }, (_, n) => message(n + 121));
    const fresh = reconcileHistoryWindow(target, latest, { replace: true });
    const older = Array.from({ length: 30 }, (_, n) => message(n + 91));
    assert.deepEqual(ids(reconcileHistoryWindow(fresh, older, { beforeId: 121 })), Array.from({ length: 60 }, (_, n) => n + 91));
});
