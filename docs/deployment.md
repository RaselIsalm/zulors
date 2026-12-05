# Zulors Deployment

This project is deployed from the `main` branch.

## Push Changes Without Publishing Live

Run this from the project root:

```bash
bash scripts/commit-and-push.sh "Your commit message"
```

The script:

- stages all safe project changes;
- blocks local environment files, Firebase config, signing keys, and runtime database files from being committed;
- commits and pushes to GitHub.

Pushing to `main` starts the `Zulors CI` build and checks. It does not deploy to the live server. You can push several changes and publish them together later.

## Publish The Latest `main` Commit

When the pushed changes are ready for production, run:

```bash
bash scripts/deploy-live.sh
```

The script verifies that the local `main` branch is clean and matches `origin/main`, dispatches the workflow with live deployment enabled, and waits for the build and deployment to finish. The workflow checks the selected `main` commit again before deploying it. All commits already pushed to `main` are included in that release.

## GitHub Actions

The `Zulors CI` workflow runs on every push to `main`. It installs PHP and Node dependencies, builds assets, runs migrations on SQLite, and checks that Laravel boots. The live deploy job only runs from a manual workflow dispatch when `deploy_live` is set to `true`; it is `false` by default.

The deploy job uses these repository Actions secrets:

- `LIVE_HOST`
- `LIVE_USER`
- `LIVE_PORT`
- `LIVE_PATH`
- `LIVE_SSH_PRIVATE_KEY`

The SSH user must be allowed to write to `LIVE_PATH` and run the deployment commands. Use a dedicated SSH key: add its public key to that server account's `authorized_keys`, then save the private key as `LIVE_SSH_PRIVATE_KEY`. Do not use a server password in GitHub Actions or commit passwords, `.env`, database dumps, SQLite files, private keys, Firebase configuration, or uploaded user media.

`deploy/rsync-live.sh` remains an internal workflow step. Use `scripts/deploy-live.sh` for a manual live release so CI and deployment checks run in GitHub Actions.

This workflow deploys the Laravel/Vue website. Android Play releases are separate: a native app change needs a signed AAB build and Play Console upload as described in [the Android release guide](../android/LocalAndroidPreview/PLAY_RELEASE_GUIDE_BN.md). A website-only change served by the web app reaches the webview when that site deploys.

## Testing host deployment

The verified `testing.zulors.com` host uses `APP_ENV=staging` and a separate webroot/shared-storage path. After pushing the `testing` branch and passing local checks, deploy only that host with `DEPLOY_APP_ENV=staging` and `DEPLOY_PREBUILT_ASSETS=1` using `deploy/rsync-live.sh`. Staging mode is locked to the verified testing URL and webroot; it refuses other hosts and paths. Production-only media rollout settings are not applied to staging; the staging preflight checks its own HTTPS media host and separate R2 buckets. The default remains production mode, and the production deployment workflow still accepts only `main`.

Build frontend assets from a checkout whose sources are visible to Tailwind. A snapshot inside a Git-ignored directory can produce a manifest and valid CSS while omitting layout utilities. `php deploy/check-frontend-build.php` checks the manifest assets and generated layout rules in CI and before deployment.

The staging Apache document root relies on its server-managed root `.htaccess` to route requests into `public/` and proxy `/app` to Reverb. The deploy script copies this file from the current release and protects it from `rsync --delete`; keep it in place on the server. If promotion health checks fail, rollback restores the previous prepared release and clears its maintenance marker without rerunning release setup.

## Live Media Storage Lock

Uploaded user files must live outside disposable release folders. The live deploy script stores public uploads in:

```bash
/var/www/zulors/data/www/zulors.com.shared/storage/app/public
```

Every deploy links `storage/app/public` to that shared folder before the release is promoted. The deploy also refuses to continue if the shared media guard would reduce the number of existing user avatar/cover files.

Do not manually delete, replace, or rsync `storage/app/public` with `--delete`. User uploads, profile photos, cover photos, post images, and videos are runtime data, not source code.

## Direct R2 Upload Release Gate

The direct R2 upload implementation and the pre-PHP Nginx guards are documented in [the upload audit](upload-flow-audit.md). The live deploy script runs additive database migrations, but it does not update an externally managed VPS Nginx virtual host or enable R2 credentials. Before publishing this upload change, apply the new Nginx guard to the actual host, verify it with `nginx -t`, configure separate R2 temp/final buckets and CORS, apply the temp lifecycle rule, and validate a full upload/resume flow in staging. Keep `R2_DIRECT_UPLOAD_ENABLED=false` until those checks pass.

The website deploy does not exercise a real Android WebView, network interruption, or live R2. Video re-encoding on a user device is intentionally disabled. Those checks must pass in staging before enabling a new release for users. No production deploy was performed as part of this change.
