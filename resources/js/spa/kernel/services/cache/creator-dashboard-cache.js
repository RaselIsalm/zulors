const snapshots = new Map();
const maxSnapshots = 64;

const scopedKey = (userId, key) => `zulors.creator.v1.${String(userId || 'guest')}:${key}`;

export function readCreatorSnapshot(userId, key) {
    return snapshots.get(scopedKey(userId, key))?.data ?? null;
}

export function writeCreatorSnapshot(userId, key, data) {
    const cacheKey = scopedKey(userId, key);
    snapshots.delete(cacheKey);
    snapshots.set(cacheKey, { data, updatedAt: Date.now() });

    while(snapshots.size > maxSnapshots) {
        snapshots.delete(snapshots.keys().next().value);
    }
}

export function clearCreatorSnapshots(userId) {
    const prefix = `zulors.creator.v1.${String(userId || 'guest')}:`;

    for(const key of snapshots.keys()) {
        if(key.startsWith(prefix)) snapshots.delete(key);
    }
}
