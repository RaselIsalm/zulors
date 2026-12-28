# Campaign post engagement rollout

All changes are developed in `zulors-testing` on `testing`. Production promotion requires separate approval.

## Invariants

- Each campaign uses one real linked post. Deleting that post pauses delivery and retains its ID, media, comments, reactions and reports. Restoring it never resumes delivery automatically.
- Mutations accept optional `mutation_id` or `X-Post-Mutation-Id` UUID. Replays by the same actor return the original response; changed payload with the same ID returns 409. Legacy callers without an ID keep their old request semantics.
- Campaign context (`campaign_id`, `delivery_id`, optional `ad_placement`) is authorized against the actor, linked post and delivery. Invalid context is logged and ignored without blocking a valid post interaction. Accepted attribution is committed to a recoverable outbox alongside the mutation and cannot charge money.
- Qualified views need 50% visibility for 3 continuous seconds; videos also require active playback and 3 seconds of advancing playback time. The server uses one authenticated viewer identity across devices and serializes the rolling 24-hour window. QA accounts do not count. Browser assertions cannot independently prove human attention.
- Historical counts are preserved as a baseline. Paid reach, billable impressions and creator monetization retain their existing rules. Insight breakdowns use verified receipts; public viewers receive no viewer identities or owner-only aggregates.
- Shares represent successful share actions in Zulors, not confirmed delivery to external recipients.

## API additions

- `GET /api/timeline/posts/engagements?ids[]=ID` — at most 50 authorized snapshots; monotonically increasing `engagement_version`, counts, viewer reaction/bookmark state and unavailable IDs. Private, no-store.
- `GET /api/timeline/post/HASH/insights?days=7|14|30` — public totals/definition; owner-only verified daily and placement aggregates, historical baseline and cutover timestamp.
- `POST /api/timeline/post/ID/restore` — owner only; same post ID, campaign remains paused. Owners also have a restore form in the business campaign page.
- When retirement is enabled, old ad-only engagement routes and client-side social analytics routes return 410 with `update_required`. New clients attribute successful post actions on the server.

## Staging sequence

1. Deploy additive migrations with flags disabled. Record DB/queue health, baseline counts, and the read-only `posts:engagement-audit` output. Keep a database backup in addition to the three retained code releases.
2. Run `php artisan posts:engagement-rollout lifecycle`; verify delete, pause, save/backfill and explicit restore/resume using disposable staging fixtures.
3. Run `php artisan posts:engagement-rollout reliability`; verify lost responses/replays, comment saves, old endpoint retirement and outbox processing/recovery.
4. Run `php artisan posts:engagement-rollout shadow`; qualify a controlled fixture view and confirm a receipt exists with no change to the public counter or funds.
5. Run `php artisan posts:engagement-rollout verified`; the command captures historical baselines idempotently before enabling qualified counters and insights.
6. Run `php artisan posts:engagement-rollout realtime`; verify two tabs/devices, blocked viewers, focus/reconnect and WebSocket invalidation. Bounded visible-post polling is a fallback, not a guarantee during an outage.
7. Restart only staging Reverb on the deployed release after changing flags; verify Horizon, health, frontend manifest and `posts:engagement-audit` in fresh processes. The rollout command is restricted to `https://testing.zulors.com` with `APP_ENV=staging` and does not print credentials.

## Monitoring and recovery

`posts:engagement-audit` reports missing initialized post relations, pending outbox rows and exhausted attribution retries. The scheduler recovers due rows every minute, and logs backlog warnings every 15 minutes. Inspect `post_campaign_outbox.last_error` before manually requeuing exhausted rows; preserve their event IDs. Old ad API usage/rejections are logged.

Use `posts:engagement-rollout reliability` to disable new view/insights/realtime behavior while retaining safe lifecycle and mutation receipts. Use `off` only for a complete compatibility rollback. Do not roll migrations back or erase historical receipts. A previous code release is a separate emergency rollback; it does not provide the new lifecycle guarantees.

Cleanup must be run in dry-run mode first. It keeps live/shared directories, symlinks, recent releases, three rollback copies and process cwd references. Permission-denied candidates are logged and skipped; it never changes ownership or recursively follows symlinks. Any ownership repair requires inspection of that exact obsolete testing folder.

## Verification

- `npm run test:ws`
- `APP_URL=http://localhost php -d memory_limit=1G vendor/bin/phpunit tests/Feature/PostEngagementIntegrityTest.php` plus campaign/budget, event-ingestion, media/comment and creator regressions.
- `npm run test:campaign-posts` for disabled-flag compatibility.
- `npm run test:campaign-integrity` for enabled flags, CTA/no CTA, mobile/desktop feed/Reels/sidebar, lost-response replay, comment save and tab refresh. Supply FFmpeg/FFprobe on PATH for local fixtures.
- MySQL concurrency tests are required before production promotion; SQLite tests alone do not establish database-lock behavior at production scale.
