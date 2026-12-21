import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, mkdir, utimes, rm, symlink, access } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const script = new URL('../../deploy/prune-releases.py', import.meta.url).pathname;
const exists = entry => access(entry).then(() => true, () => false);

test('release cleanup keeps recent folders, live uploads, symlinks and the three newest rollback copies', async () => {
    const root = await mkdtemp(path.join(tmpdir(), 'zulors-release-retention-'));
    const live = path.join(root, 'zulors.com');
    const make = async (name, days) => {
        const entry = path.join(root, name);
        await mkdir(entry);
        const age = new Date(Date.now() - days * 86400000);
        await utimes(entry, age, age);
        return entry;
    };
    let child;
    try {
        await mkdir(live);
        const shared = await make('zulors.com.shared', 30);
        const oldest = await make('zulors.com.backup-zzzz', 8);
        const keep = [];
        for (const [hash, days] of [['aaaa', 7], ['bbbb', 6], ['cccc', 5]]) {
            keep.push(await make(`zulors.com.backup-${hash}`, days));
        }
        const recent = await make('zulors.com.release-recent', 0.01);
        const stale = await make('zulors.com.release-stale.failed', 3);
        const active = await make('zulors.com.release-active', 3);
        const linked = path.join(root, 'zulors.com.release-link');
        await symlink(shared, linked);
        if (process.platform === 'linux') {
            child = spawn(process.execPath, ['-e', 'setInterval(() => {}, 1000)'], { cwd: active, stdio: 'ignore' });
            await once(child, 'spawn');
        }

        execFileSync('python3', [script, live, '--dry-run']);
        assert.equal(await exists(stale), true, 'dry run leaves directories intact');
        execFileSync('python3', [script, live]);
        for (const entry of [live, shared, recent, linked, ...keep]) assert.equal(await exists(entry), true);
        assert.equal(await exists(oldest), false, 'old hash-sorted backup is removed');
        assert.equal(await exists(stale), false);
        if (child) assert.equal(await exists(active), true, 'a running worker retains its release');
    } finally {
        if (child) {
            child.kill();
            await once(child, 'exit');
        }
        await rm(root, { recursive: true, force: true });
    }
});
