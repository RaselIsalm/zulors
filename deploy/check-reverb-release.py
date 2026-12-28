#!/usr/bin/env python3
"""Read-only Linux deployment check: existing Reverb workers must use this release."""
import os
import pathlib
import sys
import time

expected = pathlib.Path(sys.argv[1]).resolve()
deadline = time.monotonic() + 20
while True:
    found = 0
    stale = []
    for proc in pathlib.Path('/proc').glob('[0-9]*'):
        try:
            command = (proc / 'cmdline').read_bytes().split(b'\0')
            if b'reverb:start' not in command:
                continue
            cwd = (proc / 'cwd').resolve(strict=True)
            if cwd.parent != expected.parent or not (cwd.name == expected.name or cwd.name.startswith(expected.name + '.')):
                continue
            found += 1
            if cwd != expected:
                stale.append({'pid': proc.name, 'cwd': str(cwd)})
        except (OSError, PermissionError):
            continue
    if (found and not stale) or time.monotonic() >= deadline:
        break
    time.sleep(1)
if stale:
    print('Reverb uses an old release. Set its process manager to the stable live directory:', stale)
    sys.exit(1)
if not found:
    print('No Reverb worker for this application could be verified; check its process manager and permissions.')
    sys.exit(1)
print('Reverb release check:', found, 'local worker(s) matched.')
