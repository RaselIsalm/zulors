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

### Test reactions on individual posts

On staging, verify that access is restricted to testers and that the app uses its own database and queue. After the migrations and frontend build are in place, set `STAGING_POST_TEST_REACTIONS_ENABLED=true` in the staging environment, reload the app configuration, and restart the workers. The staging `default` queue and Laravel scheduler handle submissions and recovery. An active root account can open **Admin → Publications → Publication Overview** and submit a test reaction target. Setting the flag to `false` pauses the feature and restores the test reaction label.

### Campaign release checks

Use a test advertiser and viewer for upload, approval, delivery, and analytics checks. Verify the previous release manifest and record the deployed commit before changing the staging app. Apply the campaign migrations without removing legacy columns. Run `npm run test:campaign`, the frontend build verifier, and logged-in browser checks against the release candidate.

Enable `ADS_CAMPAIGN_MEDIA_LIBRARY` after verifying that the staging Redis worker consumes `media-campaign-library` and that both original cleanup and lost-job reconciliation run. Enable `ADS_CAMPAIGN_CREATIVE_DELIVERY` after verifying preview and delivery parity. For safety when rolling back to a release that has no placement rotation, pause campaigns whose approved creative manifest has `placement_rotation` set before restoring that release.

Use `ADS_CAMPAIGN_RANKING_PILOT_USERS` for approved staging viewer IDs. Start with `ADS_CAMPAIGN_RANKING_SHADOW=true` and `ADS_CAMPAIGN_RANKING_V2=false`. Check eligibility, latency, spend, and negative feedback before enabling the fixed 10% pilot. Turn the V2 flag off to restore the existing selector. The pilot flags only run on staging and test environments.

### Search and engagement relevance pilot

Apply the relevance migration, then run `php artisan ads:index-relevance-topics` to index existing approved campaigns. Set `ADS_CAMPAIGN_RELEVANCE_SIGNALS=true`, `ADS_CAMPAIGN_DELIVERY_DIAGNOSTICS=true`, and `ADS_CAMPAIGN_RELEVANCE_MODE=shadow` on staging with the viewer allowlist above. Verify the delivery funnel in `storage/logs/ad-delivery-*.log`. Run `CAMPAIGN_RELEVANCE_ONLY=1 npm run test:campaign` against the local frontend build to verify public Explore search submission with Enter on desktop and mobile. Verify eligible hosting and fashion campaigns rank as expected on staging. Test Feed, Reels, and Sidebar with the same signed-in identity on desktop, mobile web, and Android WebView.

Set `ADS_CAMPAIGN_RELEVANCE_MODE=pilot` for the stable 10% experiment. Compare arms with `php artisan ads:report-relevance --days=7` and verify billing with `php artisan ads:audit-fixed-view-spend`. Observe at least seven days, 1,000 eligible slots per arm, and 100 qualified views per arm in each placement being evaluated. Review objective outcomes in campaign analytics. Turn relevance mode back to `off` for any audience or accounting violation, or if qualified-view rate or unique reach falls by more than 5%, hide/report rate rises by more than 0.5 percentage points, or p95 selection time rises by more than 50 ms. Switch the separate signals flag off to stop collecting experiment signals.

For the fixed rate pilot, apply the ad event receipts migration before enabling any flags. Set `ADS_CAMPAIGN_FIXED_VIEW_BUILDER=true` to issue the new policy on new submissions and `ADS_CAMPAIGN_FIXED_VIEW_ENABLED=true` to deliver those campaigns. Use a USD test wallet. Run `php artisan ads:audit-fixed-view-spend` after charge, pause, resume, and settlement checks. Disable delivery for an accounting incident and leave the policy and recorded amounts on each existing campaign. Disable the builder separately to stop new submissions on the new policy. Verify a staging deposit leaves a funds-blocked campaign paused until Resume. Enable `ADS_CAMPAIGN_TOPIC_MATCHING` separately after confirming Bengali and English matches and opt-out behavior.

For the partial funding pilot, apply the funding allocation and campaign deposit settings migrations, then enable `ADS_CAMPAIGN_PARTIAL_FUNDING=true` on testing with fixed rate delivery enabled. Use a USD test wallet and Stripe test credentials. A $1 campaign deposit should return to the same campaign, require a separate Resume action, and pause when the reserved funds can no longer pay for delivery. Verify repeated payment notifications credit the wallet once and run `php artisan ads:audit-fixed-view-spend`. Turning off the partial funding flag stops new adoption. Turn off fixed rate delivery to stop delivery on previously enrolled campaigns during an accounting incident.

The latency probe is `node tests/browser/campaign-staging-latency.mjs`. Supply a private JSON file with the test account's `login` and `password` through `CAMPAIGN_QA_ACCOUNT`. The account needs a saved draft named `QA editor latency`. Keep its credentials outside Git. Use `CAMPAIGN_QA_DELAY_MS=4000` for the delayed response check at 320, 390, and 1440 pixels.

After the web checks pass, build the Android staging APK with `APP_MODE=local ARTIFACT_TYPE=apk BUILD_TYPE=debug APP_ID=com.zulors.campaignstaging APP_LABEL='Zulors Campaign Staging' APP_URL=https://testing.zulors.com/ TRUSTED_HOST=testing.zulors.com USES_CLEARTEXT=false ALLOW_HTTP_APP_URL=false ALLOW_MIXED_CONTENT=false bash android/LocalAndroidPreview/build-local.sh`. Use the same staging advertiser in Chrome and WebView to verify the full campaign flow and foreground upload recovery.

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
