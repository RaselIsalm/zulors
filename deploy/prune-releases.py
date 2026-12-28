#!/usr/bin/env python3
"""Prune old deploy directories without removing recent or in-use releases."""

import argparse
import os
from pathlib import Path
import shutil
import time


def prune(live_path, dry_run=False):
    requested = Path(live_path)
    if requested.is_symlink():
        raise ValueError('Release cleanup requires a real live directory, not a symlink.')
    live = requested.resolve(strict=True)
    parent = live.parent
    backups = []
    staged = []
    for entry in parent.iterdir():
        if entry.is_symlink() or not entry.is_dir():
            continue
        if entry.name.startswith(live.name + '.backup-'):
            backups.append(entry)
        elif entry.name.startswith(live.name + '.release-'):
            staged.append(entry)

    # Directory names start with a commit hash, so alphabetical sorting cannot
    # identify the newest rollback copies.
    backups.sort(key=lambda entry: entry.stat().st_mtime_ns, reverse=True)
    active_directories = []
    proc = Path('/proc')
    if proc.is_dir():
        for process in proc.iterdir():
            if process.name.isdigit():
                try:
                    active_directories.append(os.readlink(process / 'cwd'))
                except OSError:
                    pass

    cutoff = time.time() - 24 * 3600
    for entry in backups[3:] + staged:
        # Horizon can finish a six-hour encode after a release is promoted.
        # Staged builds may also still be running during another deployment.
        if entry.stat().st_mtime >= cutoff:
            continue
        if any(cwd == str(entry) or cwd.startswith(str(entry) + os.sep)
               for cwd in active_directories):
            print('Retaining active release: ' + entry.name)
            continue
        print(('Would remove: ' if dry_run else 'Removing: ') + entry.name)
        if not dry_run:
            try:
                shutil.rmtree(entry)
            except OSError as error:
                print(f'Could not remove {entry.name}: {error.strerror}. Retaining it; continuing cleanup.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('live_path')
    parser.add_argument('--dry-run', action='store_true')
    arguments = parser.parse_args()
    prune(arguments.live_path, arguments.dry_run)
