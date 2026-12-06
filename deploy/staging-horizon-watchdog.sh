#!/usr/bin/env bash
set -euo pipefail

APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_ROOT"

# This worker belongs only to the isolated staging host. The explicit guard
# keeps a mistaken cron entry from starting staging workers in another app.
grep -qx 'APP_ENV=staging' .env || exit 0

has_staging_horizon() {
	ps -eo args= | awk '
		$1 ~ /(^|\/)php([0-9]+([.][0-9]+)*)?$/ && $2 == "artisan" && $3 == "horizon" && $4 == "--environment=staging" { found = 1 }
		END { exit !found }
	'
}

# Inspect process arguments from ps output instead of using pgrep -f with the
# Horizon command as its pattern. The latter also matches the cron command
# itself because the command line contains both the check and launch command.
if has_staging_horizon; then
	exit 0
fi

mkdir -p storage/logs
nohup php artisan horizon --environment=staging >> storage/logs/horizon-staging.log 2>&1 < /dev/null &

for attempt in {1..10}; do
	if has_staging_horizon; then
		exit 0
	fi
	sleep 1
done

echo "Staging Horizon did not start; see storage/logs/horizon-staging.log." >&2
exit 1
