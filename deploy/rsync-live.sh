#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
LIVE_HOST="${LIVE_HOST:-5.189.168.13}"
LIVE_USER="${LIVE_USER:-zulors}"
LIVE_PORT="${LIVE_PORT:-22}"
LIVE_PATH="${LIVE_PATH:-/var/www/zulors/data/www/zulors.com}"
LIVE_SSH_KEY="${LIVE_SSH_KEY:-$HOME/.ssh/zulors_live_deploy}"
LIVE_URL="${LIVE_URL:-https://zulors.com}"
LIVE_URL_HOST="${LIVE_URL#*://}"
LIVE_URL_HOST="${LIVE_URL_HOST%%/*}"
LIVE_URL_HOST="${LIVE_URL_HOST%%:*}"
HEALTH_CHECK_CONNECT_ARGS=(--connect-to "${LIVE_URL_HOST}:443:${LIVE_HOST}:443")
DEPLOY_APP_ENV="${DEPLOY_APP_ENV:-production}"
SHARED_STORAGE_PUBLIC="${SHARED_STORAGE_PUBLIC:-${LIVE_PATH}.shared/storage/app/public}"
SHARED_STORAGE_PRIVATE="${SHARED_STORAGE_PRIVATE:-${LIVE_PATH}.shared/storage/app/private}"
SHARED_STORAGE_SESSIONS="${SHARED_STORAGE_SESSIONS:-${LIVE_PATH}.shared/storage/framework/sessions}"
DEPLOY_PREBUILT_ASSETS="${DEPLOY_PREBUILT_ASSETS:-0}"
SSH_CONTROL_DIR="${SSH_CONTROL_DIR:-/tmp/zulors-deploy-ssh}"
DEPLOY_LOCK_WAIT_SECONDS="${DEPLOY_LOCK_WAIT_SECONDS:-900}"

# Values supplied by GitHub Actions environment blocks are not subject to a
# second shell expansion.  Normalize a conventional ~/ key path before the
# existence check below, so LIVE_SSH_KEY=~/.ssh/key works in CI too.
if [[ "$LIVE_SSH_KEY" == '~/'* ]]; then
	# Remove the leading "~/" explicitly. Parameter-expansion patterns do not
	# expand a tilde, so ${value#~/} would leave the prefix intact.
	LIVE_SSH_KEY="$HOME/${LIVE_SSH_KEY:2}"
fi

case "$DEPLOY_PREBUILT_ASSETS" in
	0|1) ;;
	*)
		echo "Unsupported DEPLOY_PREBUILT_ASSETS: $DEPLOY_PREBUILT_ASSETS. Use 0 or 1." >&2
		exit 1
		;;
esac

case "$DEPLOY_APP_ENV" in
	production)
		if [ "$LIVE_URL" = "https://testing.zulors.com" ] || [ "$LIVE_PATH" = "/var/www/zulors/data/www/testing.zulors.com" ]; then
			echo "Testing host/path requires DEPLOY_APP_ENV=staging." >&2
			exit 1
		fi
		;;
	staging)
		if [ "$LIVE_HOST" != "5.189.168.13" ] || [ "$LIVE_USER" != "zulors" ] \
			|| [ "$LIVE_PATH" != "/var/www/zulors/data/www/testing.zulors.com" ] \
			|| [ "$LIVE_URL" != "https://testing.zulors.com" ]; then
			echo "Staging deployment is restricted to the verified testing.zulors.com host and webroot." >&2
			exit 1
		fi
		;;
	*)
		echo "Unsupported DEPLOY_APP_ENV: $DEPLOY_APP_ENV. Use production or staging." >&2
		exit 1
		;;
esac

if [ ! -f "$LIVE_SSH_KEY" ]; then
	echo "Missing SSH key: $LIVE_SSH_KEY"
	echo "Set LIVE_SSH_KEY or create the deploy key first."
	exit 1
fi

mkdir -p "$SSH_CONTROL_DIR"
chmod 700 "$SSH_CONTROL_DIR"

echo "Running local $DEPLOY_APP_ENV deployment preflight..."
git -C "$ROOT_DIR" diff --check
if [ "${ALLOW_DIRTY_DEPLOY:-0}" != "1" ] && [ -n "$(git -C "$ROOT_DIR" status --porcelain --untracked-files=normal)" ]; then
	echo "Live deployment refused: the workspace has uncommitted changes."
	echo "Commit and push the intended changes first, or set ALLOW_DIRTY_DEPLOY=1 only for an emergency deployment."
	exit 1
fi
if command -v php >/dev/null 2>&1; then
	find "$ROOT_DIR/app" "$ROOT_DIR/bootstrap" "$ROOT_DIR/config" "$ROOT_DIR/database" "$ROOT_DIR/routes" "$ROOT_DIR/public" \
		-type f -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
else
	echo "PHP is not installed locally; remote PHP preflight remains mandatory."
fi

if [ "$DEPLOY_PREBUILT_ASSETS" = "1" ]; then
	php "$ROOT_DIR/deploy/check-frontend-build.php"
fi

SSH_OPTS=(
	-i "$LIVE_SSH_KEY"
	-p "$LIVE_PORT"
	-o BatchMode=yes
	-o StrictHostKeyChecking=no
	-o UserKnownHostsFile=/dev/null
	-o ConnectionAttempts=5
	-o ServerAliveInterval=15
	-o ServerAliveCountMax=3
	-o ControlMaster=auto
	-o ControlPersist=120
	-o ControlPath="${SSH_CONTROL_DIR}/%C"
)

DEPLOY_ID="${GITHUB_SHA:-$(git -C "$ROOT_DIR" rev-parse --short HEAD 2>/dev/null || date +%s)}-$(date +%Y%m%d%H%M%S)"
REMOTE_RELEASE="${LIVE_PATH}.release-${DEPLOY_ID}"
REMOTE_BACKUP="${LIVE_PATH}.backup-${DEPLOY_ID}"

RSYNC_EXCLUDES=(
	--exclude='.git/'
	--exclude='.github/'
	--exclude='.local/'
	--exclude='.vscode/'
	--exclude='.codex-worktrees/'
	--exclude='.worktrees/'
	--exclude='.phpunit.result.cache'
	--exclude='.workspace-role'
	--exclude='LocalAndroidPreview/'
	--exclude='android/'
	--exclude='certificates/'
	--exclude='*.key'
	--exclude='*.pem'
	--exclude='*.p12'
	--exclude='*.pfx'
	--exclude='*.jks'
	--exclude='*.keystore'
	--exclude='.env'
	--exclude='.env.*'
	--exclude='/.htaccess'
	--exclude='auth.json'
	--exclude='node_modules/'
	--exclude='vendor/'
	--exclude='android/**/build/'
	--exclude='android/**/.gradle/'
	--exclude='android/**/captures/'
	--exclude='public/build/'
	--exclude='public/hot'
	--exclude='public/storage/'
	--exclude='database/*.sqlite'
	--exclude='testing'
	--exclude='storage/app/'
	--exclude='storage/app/public/'
	--exclude='storage/app/private/'
	--exclude='storage/app/tmp/'
	--exclude='storage/app/bin/'
	--exclude='storage/app/testing/'
	--exclude='storage/frontend/build.num'
	--exclude='storage/logs/'
	--exclude='storage/framework/down'
	--exclude='storage/framework/cache/'
	--exclude='storage/framework/testing/'
	--exclude='storage/framework/sessions/'
	--exclude='storage/framework/views/'
	--exclude='bootstrap/cache/*.php'
	--exclude='deploy/backups/'
	--exclude='.DS_Store'
	--exclude='**/.DS_Store'
)

RSYNC_PERMISSIONS=(
	--no-owner
	--no-group
	--no-perms
	--no-times
	--delay-updates
	--chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r
)

echo "Preparing remote release ${REMOTE_RELEASE}"
	ssh "${SSH_OPTS[@]}" "${LIVE_USER}@${LIVE_HOST}" "set -e && \
		mkdir -p '$REMOTE_RELEASE' && \
		mkdir -p '$SHARED_STORAGE_PUBLIC' && \
		mkdir -p '$SHARED_STORAGE_PRIVATE' && \
		mkdir -p '$SHARED_STORAGE_SESSIONS' && \
		if [ -d '$LIVE_PATH/storage/app/public' ] && [ \"\$(readlink -f '$LIVE_PATH/storage/app/public' 2>/dev/null || true)\" != \"\$(readlink -f '$SHARED_STORAGE_PUBLIC' 2>/dev/null || true)\" ]; then \
			rsync -a '$LIVE_PATH/storage/app/public/' '$SHARED_STORAGE_PUBLIC/'; \
		fi && \
		if [ -d '$LIVE_PATH/storage/app/private' ] && [ \"\$(readlink -f '$LIVE_PATH/storage/app/private' 2>/dev/null || true)\" != \"\$(readlink -f '$SHARED_STORAGE_PRIVATE' 2>/dev/null || true)\" ]; then \
			rsync -a '$LIVE_PATH/storage/app/private/' '$SHARED_STORAGE_PRIVATE/'; \
		fi && \
		if [ -d '$LIVE_PATH/storage/framework/sessions' ] && [ \"\$(readlink -f '$LIVE_PATH/storage/framework/sessions' 2>/dev/null || true)\" != \"\$(readlink -f '$SHARED_STORAGE_SESSIONS' 2>/dev/null || true)\" ]; then \
			rsync -a '$LIVE_PATH/storage/framework/sessions/' '$SHARED_STORAGE_SESSIONS/'; \
		fi && \
		chmod 755 '$REMOTE_RELEASE' && \
		test -f '$LIVE_PATH/.env' && \
		cp '$LIVE_PATH/.env' '$REMOTE_RELEASE/.env' && \
		if [ -f '$LIVE_PATH/.htaccess' ]; then cp -p '$LIVE_PATH/.htaccess' '$REMOTE_RELEASE/.htaccess'; fi"

echo "Syncing source to staged release..."
rsync -az --delete \
	"${RSYNC_PERMISSIONS[@]}" \
	-e "ssh ${SSH_OPTS[*]}" \
	"${RSYNC_EXCLUDES[@]}" \
	"$ROOT_DIR/" "${LIVE_USER}@${LIVE_HOST}:${REMOTE_RELEASE}/"

echo "Building staged release..."
if [ "$DEPLOY_PREBUILT_ASSETS" = "1" ]; then
	echo "Uploading locally verified production assets..."
	rsync -az "${RSYNC_PERMISSIONS[@]}" -e "ssh ${SSH_OPTS[*]}" "$ROOT_DIR/public/build/" "${LIVE_USER}@${LIVE_HOST}:${REMOTE_RELEASE}/public/build/"
	ssh "${SSH_OPTS[@]}" "${LIVE_USER}@${LIVE_HOST}" "if [ -d '$LIVE_PATH/public/build/assets' ]; then rsync -a --ignore-existing '$LIVE_PATH/public/build/assets/' '$REMOTE_RELEASE/public/build/assets/'; fi"
fi
ssh "${SSH_OPTS[@]}" "${LIVE_USER}@${LIVE_HOST}" "set -e && \
	cp '$LIVE_PATH/.env' '$REMOTE_RELEASE/.env' && \
	cd '$REMOTE_RELEASE' && \
	grep -q '^APP_ENV=${DEPLOY_APP_ENV}' .env && \
	grep -q '^APP_KEY=' .env && \
	INSTALL_DEPS='$((1 - DEPLOY_PREBUILT_ASSETS))' BUILD_ASSETS='$((1 - DEPLOY_PREBUILT_ASSETS))' RUN_MIGRATIONS=0 RESTART_HORIZON=0 SHARED_STORAGE_PUBLIC_PATH='$SHARED_STORAGE_PUBLIC' SHARED_STORAGE_SESSIONS_PATH='$SHARED_STORAGE_SESSIONS' bash deploy/live-deploy.sh && \
	php artisan config:clear >/dev/null && \
		php deploy/preflight-live-connections.php && \
	php deploy/check-r2-playback-cors.php && \
	php artisan route:list --no-ansi >/dev/null && \
	php artisan about --only=environment --no-ansi >/dev/null"

echo "Promoting staged release to live..."
ssh "${SSH_OPTS[@]}" "${LIVE_USER}@${LIVE_HOST}" "bash -s" -- "$LIVE_PATH" "$REMOTE_RELEASE" "$REMOTE_BACKUP" "$LIVE_URL" "$SHARED_STORAGE_PUBLIC" "$SHARED_STORAGE_PRIVATE" "$SHARED_STORAGE_SESSIONS" "$DEPLOY_LOCK_WAIT_SECONDS" "$LIVE_HOST" <<'REMOTE'
set -euo pipefail

LIVE_PATH="$1"
REMOTE_RELEASE="$2"
REMOTE_BACKUP="$3"
LIVE_URL="$4"
SHARED_STORAGE_PUBLIC="$5"
SHARED_STORAGE_PRIVATE="$6"
SHARED_STORAGE_SESSIONS="$7"
DEPLOY_LOCK_WAIT_SECONDS="$8"
LIVE_HOST="$9"
LIVE_URL_HOST="${LIVE_URL#*://}"
LIVE_URL_HOST="${LIVE_URL_HOST%%/*}"
LIVE_URL_HOST="${LIVE_URL_HOST%%:*}"
HEALTH_CHECK_CONNECT_ARGS=(--connect-to "${LIVE_URL_HOST}:443:${LIVE_HOST}:443")

exec 9>"${LIVE_PATH}.deploy.lock"
echo "Waiting for any active live deployment to finish (up to ${DEPLOY_LOCK_WAIT_SECONDS}s)..."
if ! flock -w "$DEPLOY_LOCK_WAIT_SECONDS" 9; then
	echo "Another live deployment is still running after ${DEPLOY_LOCK_WAIT_SECONDS}s. Stopping safely."
	exit 1
fi
echo "Live deployment lock acquired."

rsync_excludes=(
	--exclude='.env'
	--exclude='.env.*'
	--exclude='auth.json'
	--exclude='public/hot'
	--exclude='public/storage/'
	--exclude='database/*.sqlite'
	--exclude='testing'
	--exclude='storage/app/'
	--exclude='storage/logs/'
	--exclude='storage/framework/down'
	--exclude='storage/framework/cache/'
	--exclude='storage/framework/sessions/'
	--exclude='storage/framework/views/'
	--exclude='bootstrap/cache/*.php'
	--exclude='deploy/backups/'
	--exclude='.DS_Store'
	--exclude='**/.DS_Store'
)

rsync_permissions=(
	--no-owner
	--no-group
	--no-perms
	--no-times
	--delay-updates
	--chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r
)

deployment_down=0

count_user_media_files() {
	local media_root="$1"

	if [ ! -d "$media_root" ]; then
		echo 0
		return
	fi

	{
		find "$media_root/uploads/users/avatars" "$media_root/uploads/users/covers" -type f 2>/dev/null || true
	} | wc -l | tr -d ' '
}

sync_live_public_storage_to_shared() {
	mkdir -p "$(dirname "$SHARED_STORAGE_PUBLIC")" "$SHARED_STORAGE_PUBLIC"

	if [ -d "$LIVE_PATH/storage/app/public" ] && [ "$(readlink -f "$LIVE_PATH/storage/app/public" 2>/dev/null || true)" != "$(readlink -f "$SHARED_STORAGE_PUBLIC" 2>/dev/null || true)" ]; then
		echo "Preserving live public uploads in shared media storage..."
		rsync -a "$LIVE_PATH/storage/app/public/" "$SHARED_STORAGE_PUBLIC/"
	fi
}

sync_live_private_storage_to_shared() {
	mkdir -p "$(dirname "$SHARED_STORAGE_PRIVATE")" "$SHARED_STORAGE_PRIVATE"

	if [ -d "$LIVE_PATH/storage/app/private" ] && [ "$(readlink -f "$LIVE_PATH/storage/app/private" 2>/dev/null || true)" != "$(readlink -f "$SHARED_STORAGE_PRIVATE" 2>/dev/null || true)" ]; then
		echo "Preserving live private app storage in shared storage..."
		rsync -a "$LIVE_PATH/storage/app/private/" "$SHARED_STORAGE_PRIVATE/"
	fi
}

sync_live_sessions_to_shared() {
	mkdir -p "$(dirname "$SHARED_STORAGE_SESSIONS")" "$SHARED_STORAGE_SESSIONS"

	if [ -d "$LIVE_PATH/storage/framework/sessions" ] && [ "$(readlink -f "$LIVE_PATH/storage/framework/sessions" 2>/dev/null || true)" != "$(readlink -f "$SHARED_STORAGE_SESSIONS" 2>/dev/null || true)" ]; then
		echo "Preserving active login sessions in shared session storage..."
		rsync -a "$LIVE_PATH/storage/framework/sessions/" "$SHARED_STORAGE_SESSIONS/"
	fi
}

attach_shared_public_storage() {
	local app_path="$1"

	mkdir -p "$app_path/storage/app" "$SHARED_STORAGE_PUBLIC"
	rm -rf "$app_path/storage/app/public"
	ln -s "$SHARED_STORAGE_PUBLIC" "$app_path/storage/app/public"
}

attach_shared_private_storage() {
	local app_path="$1"

	mkdir -p "$app_path/storage/app" "$SHARED_STORAGE_PRIVATE"
	rm -rf "$app_path/storage/app/private"
	ln -s "$SHARED_STORAGE_PRIVATE" "$app_path/storage/app/private"
}

attach_shared_sessions_storage() {
	local app_path="$1"

	mkdir -p "$app_path/storage/framework" "$SHARED_STORAGE_SESSIONS"
	# The deploy user and PHP-FPM user are different accounts on the panel host.
	# Keep the shared session directory writable across release promotions.
	chmod 1777 "$SHARED_STORAGE_SESSIONS"
	rm -rf "$app_path/storage/framework/sessions"
	ln -s "$SHARED_STORAGE_SESSIONS" "$app_path/storage/framework/sessions"
}

assert_shared_media_ready() {
	local expected_min="$1"
	local actual_count

	actual_count="$(count_user_media_files "$SHARED_STORAGE_PUBLIC")"

	if [ "$expected_min" -gt 0 ] && [ "$actual_count" -lt "$expected_min" ]; then
		echo "Live deployment refused: shared media storage has ${actual_count} user media files, expected at least ${expected_min}."
		exit 1
	fi
}

assert_deploy_parent_writable() {
	live_parent="$(dirname "$LIVE_PATH")"

	if [ ! -w "$live_parent" ]; then
		echo "Live deployment refused: deploy user cannot write to ${live_parent}."
		echo "Fix ownership of ${live_parent} before deploying again."
		exit 1
	fi

	touch "$live_parent/.deploy-write-test"
	rm -f "$live_parent/.deploy-write-test"
}

put_live_down() {
	cd "$LIVE_PATH"
	php artisan down --retry=30 --no-ansi
	deployment_down=1
}

put_live_up() {
	if [ "$deployment_down" = "1" ]; then
		cd "$LIVE_PATH"
		if ! php artisan up --no-ansi; then
			echo "Artisan could not clear maintenance mode; removing the file-based maintenance marker."
			rm -f storage/framework/down
		fi
		deployment_down=0
	fi
}

restore_live() {
	status=$?
	set +e

	echo "Promotion failed. Restoring previous live copy..."

	if [ -d "$REMOTE_BACKUP" ]; then
		if [ -e "$LIVE_PATH" ] || [ -L "$LIVE_PATH" ]; then
			failed_release="${REMOTE_RELEASE}.failed"
			if [ -e "$failed_release" ] || [ -L "$failed_release" ]; then
				failed_release="${failed_release}-$(date +%s)"
			fi
			mv "$LIVE_PATH" "$failed_release"
		fi
		mv "$REMOTE_BACKUP" "$LIVE_PATH"
		attach_shared_public_storage "$LIVE_PATH"
		attach_shared_private_storage "$LIVE_PATH"
		attach_shared_sessions_storage "$LIVE_PATH"
		# Restoring an already-prepared release needs only its maintenance marker
		# cleared. Re-running the old release's deployment script can apply
		# release-specific setup that is incompatible with the current staging env.
		deployment_down=1
	fi

	put_live_up

	exit "$status"
}

trap restore_live ERR

test -d "$LIVE_PATH"
test -d "$REMOTE_RELEASE"
assert_deploy_parent_writable
pre_media_count="$(count_user_media_files "$LIVE_PATH/storage/app/public")"
sync_live_public_storage_to_shared
sync_live_private_storage_to_shared
sync_live_sessions_to_shared
assert_shared_media_ready "$pre_media_count"
attach_shared_public_storage "$REMOTE_RELEASE"
attach_shared_private_storage "$REMOTE_RELEASE"
attach_shared_sessions_storage "$REMOTE_RELEASE"

rm -rf "$REMOTE_BACKUP"

put_live_down
# Temporary HLS workspaces belong to the worker that owns the current release.
# Copying them while FFmpeg is writing segments makes rsync fail with code 24
# and can roll back an otherwise valid deployment. Persistent app binaries are
# still carried forward.
for runtime_directory in bin; do
	if [ -d "$LIVE_PATH/storage/app/$runtime_directory" ]; then
		mkdir -p "$REMOTE_RELEASE/storage/app/$runtime_directory"
		rsync -a "$LIVE_PATH/storage/app/$runtime_directory/" "$REMOTE_RELEASE/storage/app/$runtime_directory/"
	fi
done
mv "$LIVE_PATH" "$REMOTE_BACKUP"
mv "$REMOTE_RELEASE" "$LIVE_PATH"

cd "$LIVE_PATH"
attach_shared_public_storage "$LIVE_PATH"
attach_shared_private_storage "$LIVE_PATH"
attach_shared_sessions_storage "$LIVE_PATH"
SHARED_STORAGE_PUBLIC_PATH="$SHARED_STORAGE_PUBLIC" SHARED_STORAGE_SESSIONS_PATH="$SHARED_STORAGE_SESSIONS" MEDIA_GUARD_MIN_USER_FILES="$pre_media_count" INSTALL_DEPS=0 BUILD_ASSETS=0 RUN_MIGRATIONS=1 bash deploy/live-deploy.sh
# live-deploy may recreate Laravel runtime directories; restore the shared
# session directory mode after all framework tasks have completed.
chmod 1777 "$SHARED_STORAGE_SESSIONS"
put_live_up
# Check the application origin directly so edge bot rules do not reject this
# server-to-server health check. Keep the public host for TLS and routing.
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-redirs 0 --max-time 20 "$LIVE_URL/" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/admin/login" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/auth/login" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/auth/signup" -o /dev/null

trap - ERR

if ! rm -rf "$REMOTE_RELEASE"; then
	echo "Staged release folder could not be removed by the deploy user. Continuing because live promotion and health checks passed."
fi
if ! find "$(dirname "$LIVE_PATH")" -maxdepth 1 -type d -name "$(basename "$LIVE_PATH").backup-*" | sort | head -n -3 | xargs -r rm -rf; then
	echo "Some stale backup folders could not be removed by the deploy user. Continuing because live promotion and health checks passed."
fi
# Failed or interrupted staged releases are never live, but leaving them on
# the volume slowly consumes disk and makes later deployments less predictable.
# Keep the current release and recent backups; remove only old release folders.
if ! find "$(dirname "$LIVE_PATH")" -maxdepth 1 -type d -name "$(basename "$LIVE_PATH").release-*" -mmin +60 -exec rm -rf {} +; then
	echo "Some stale staged release folders could not be removed by the deploy user. Continuing because the live release is healthy."
fi
REMOTE

echo "Checking live site..."
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-redirs 0 --max-time 20 "$LIVE_URL/" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/admin/login" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/auth/login" -o /dev/null
curl "${HEALTH_CHECK_CONNECT_ARGS[@]}" -fsS --max-time 20 "$LIVE_URL/auth/signup" -o /dev/null

if [ "$DEPLOY_APP_ENV" = "staging" ]; then
	echo "Ensuring the staging Horizon worker watchdog is installed..."
	ssh "${SSH_OPTS[@]}" "${LIVE_USER}@${LIVE_HOST}" "bash -s" -- "$LIVE_PATH" <<'REMOTE'
set -euo pipefail

APP_PATH="$1"
CRON_MARKER="# zulors-testing-horizon-watchdog"
CRON_LINE="* * * * * cd '$APP_PATH' && bash deploy/staging-horizon-watchdog.sh $CRON_MARKER"
CRON_FILE="$(mktemp)"
CRON_FILTERED="$(mktemp)"
trap 'rm -f "$CRON_FILE" "$CRON_FILTERED"' EXIT

if ! crontab -l > "$CRON_FILE" 2>/dev/null; then
	echo "Could not read the deploy user's existing crontab; staging worker watchdog was not changed." >&2
	exit 1
fi
grep -Fv "$CRON_MARKER" "$CRON_FILE" > "$CRON_FILTERED" || true
printf '%s\n' "$CRON_LINE" >> "$CRON_FILTERED"
crontab "$CRON_FILTERED"

cd "$APP_PATH"
bash deploy/staging-horizon-watchdog.sh
REMOTE
fi

echo "Deploy OK ($DEPLOY_APP_ENV): $LIVE_URL"
