#!/usr/bin/env python3
"""Measure the installed build. Does not install, clear data, or send messages."""
import argparse, json, re, statistics, subprocess, time
from pathlib import Path

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--serial', required=True)
parser.add_argument('--package', default='com.zulors.app')
parser.add_argument('--runs', type=int, default=30)
parser.add_argument('--settle-seconds', type=float, default=12)
parser.add_argument('--output', required=True)
args = parser.parse_args()
if not 1 <= args.runs <= 100: parser.error('--runs must be between 1 and 100')

def adb(*command):
    result = subprocess.run(['adb', '-s', args.serial, *command], capture_output=True, text=True, timeout=45)
    if result.returncode: raise RuntimeError(result.stderr or result.stdout)
    return result.stdout

package = adb('shell', 'dumpsys', 'package', args.package)
if 'versionName=' not in package: raise RuntimeError('Target package is not installed')
report = {'model': adb('shell', 'getprop', 'ro.product.model').strip(),
          'android': adb('shell', 'getprop', 'ro.build.version.release').strip(),
          'package': args.package,
          'version': re.search(r'versionName=(.+)', package).group(1).strip(),
          'version_code': int(re.search(r'versionCode=(\d+)', package).group(1)),
          'clock_note': 'Activity marks start in onCreate. Use the Macrobenchmark trace for process-start to interactive timing.',
          'cold': [], 'resume': []}
output = Path(args.output)
output.parent.mkdir(parents=True, exist_ok=True)
def save(): output.write_text(json.dumps(report, indent=2) + '\n')

def launch():
    text = adb('shell', 'am', 'start', '-W', '-n', args.package+'/.MainActivity')
    if 'Error:' in text: raise RuntimeError(text)
    return {key: int(value) for key, value in re.findall(r'^(TotalTime|WaitTime): (\d+)', text, re.M)}

for index in range(args.runs):
    adb('shell', 'am', 'force-stop', args.package)
    time.sleep(1)
    # Stream this launch's markers before starting it: busy release devices can
    # rotate early startup lines out of logcat during the settling interval.
    logger = subprocess.Popen(['adb', '-s', args.serial, 'logcat', '-T', '1',
                               'ZulorsApp:D', '*:S'], stdout=subprocess.PIPE,
                              stderr=subprocess.PIPE, text=True)
    try:
        initial = launch()
        time.sleep(args.settle_seconds)
        pid = adb('shell', 'pidof', args.package).strip()
    finally:
        logger.terminate()
        try:
            captured, _ = logger.communicate(timeout=5)
        except subprocess.TimeoutExpired:
            logger.kill()
            captured, _ = logger.communicate(timeout=5)
    markers = {}
    fallback_reason = None
    if pid:
        for line in captured.splitlines():
            if not re.search(r'\s'+re.escape(pid)+r'\s', line): continue
            match = re.search(r'startup:(\w+) @(\d+)ms', line)
            if match: markers.setdefault(match.group(1), int(match.group(2)))
            reason = re.search(r'startup:packaged_shell_fallback @\d+ms \[([^\]]+)\]', line)
            if reason: fallback_reason = reason.group(1)
    row = {'run': index+1, 'am_ms': initial, 'activity_marks_ms': markers,
           'process_alive': bool(pid), 'interactive_observed': 'home_interactive_ready' in markers,
           'home_content_observed': 'home_content_ready' in markers,
           'packaged_fallback_observed': 'packaged_shell_fallback' in markers,
           'packaged_fallback_reason': fallback_reason}
    report['cold'].append(row); save(); print(json.dumps(row), flush=True)

for index in range(args.runs):
    before = adb('shell', 'pidof', args.package).strip()
    adb('shell', 'am', 'start', '-W', '-a', 'android.intent.action.MAIN', '-c', 'android.intent.category.HOME')
    time.sleep(2)
    initial = launch()
    row = {'run': index+1, 'am_ms': initial, 'same_process': before == adb('shell', 'pidof', args.package).strip()}
    report['resume'].append(row); save(); print(json.dumps(row), flush=True)

def percentile(values, p):
    values = sorted(values)
    return values[max(0, min(len(values)-1, __import__('math').ceil(len(values)*p)-1))] if values else None
values = [row['activity_marks_ms']['home_interactive_ready'] for row in report['cold'] if row['interactive_observed']]
report['interactive_activity_summary_ms'] = {'samples': len(values), 'p50': statistics.median(values) if values else None,
                                          'p75': percentile(values, .75), 'p95': percentile(values, .95)}
report['physical_acceptance_passed'] = False  # Process-start Macrobenchmark and tap verification are separate release gates.
save()
