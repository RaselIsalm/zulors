# Reels rollout and capacity checks

## Release order

1. Verify the Home → Reel → next Reel path with the three rollout flags off. Existing 30-item clients use stable continuation when they send a session ID. Set `REELS_SESSION_CACHE_STORE=redis` for production Reels session snapshots and check the Redis cache connection before promotion. Record the version, browser, network profile and whether the next video already had buffered media.
2. Enable `reels_home_handoff` for the pilot cohort and verify that the selected video starts near the Home playback position, sound follows the app's mute preference and a blocked autoplay exposes a Play button. Compare HLS, native HLS and direct MP4.
3. Enable `reels_compact_feed` and `reels_smooth_playback` in the same deterministic user cohort. It serves six organic results first and up to twelve on continuation. Cursors are scoped to the viewer, session and feed version. Expired cursors recover with up to 10,000 viewed or delivered organic IDs excluded. Larger lists use the JSON body of `POST /api/timeline/feed/reels/resume`. Recommendations include videos of up to three minutes when duration is known. Direct Reel links still support longer videos. The sponsored slot follows the existing organic position and page interval. The main feed and legacy Reels client use their existing API formats.
4. Run each cohort at 1%, 10%, 50% and 100%. Include a full traffic cycle at each step, compare equivalent device and network cohorts, and pause when a primary p95 rises 20% or the terminal error rate rises 0.3 percentage points. All three flags share the compact-feed cohort key and support independent rollback. Keep the prior frontend release available for a rollback of gesture or layout changes.

After the release has been approved, use the existing rollout command on the target environment.

```sh
php artisan features:rollout reels_home_handoff --percentage=1
php artisan features:rollout reels_compact_feed --percentage=1
php artisan features:rollout reels_smooth_playback --percentage=1
php artisan features:rollout reels_compact_feed --disable
php artisan features:rollout reels_home_handoff --disable
```

## Release targets

| Signal | Target | Measurement |
| --- | --- | --- |
| Home tap to Reels UI | p95 ≤150ms for prepared entries | `reel_entry_ui_ms` |
| Home tap to first decoded frame | p95 ≤1s warm, ≤2.5s cold | `reel_entry_first_frame_ms` and `reel_handoff_first_frame`, separated by initial buffer and network in controlled runs |
| Next Reel activation to first decoded frame | p95 ≤500ms for prewarmed Reels, ≥99.5% ready on completed swipes | `reel_swipe_first_frame` and `reel_swipe_playback_ready`, plus end-to-end gesture timing in device traces |
| Reels feed API | p95 ≤400ms and ≥99.9% availability | Server request timing and status, split by first and continuation requests |
| Visible stalls and terminal playback errors | Stall time ≤1% of play time, terminal errors <0.5% of starts | Existing sampled playback events, stall duration and aggregate play time. Compare by transport, device and network. |

Client performance events use the existing sampled, batched endpoint. `reel_feed_page_ms` includes client retries and may include more than one response when returned IDs were already seen. `reel_feed_page_error` measures the outcome of that load attempt. `reel_tail_wait` counts actual navigation into an unfilled slot, `reel_next_slot_wait_ms` measures the wait, and `reel_prefetch_hit` tracks prepared session reuse. For server SLOs use server timing and status counts. For next-slide readiness, separately inspect rapid navigation, early exits and 10-second timeouts, which can all precede a first frame.

Reels events record browser family and feature cohort and use an additional 15% session sample. Check queue age, Redis memory, host available memory, and swap input and output during peak viewing and encoding before increasing the backfill rate.

## Verification matrix

- Signed Android production WebView on Samsung SC-51C, Android Chrome, iPhone Safari, desktop Chrome and Safari.
- Open an active Home video, wait for playback, tap, then check post identity, poster, position and sound. Swipe up and down, try a short diagonal swipe and a fast fling, open comments, rotate and return with Back. Pull-to-refresh should start only at the first slide.
- Hold the first feed response while the seed plays, swipe once before the response arrives and check that the next slot opens immediately, remains selected when the page arrives, and plays. Return to the first video before releasing the response and verify there is no late jump. Repeat with a failed page, offline and reconnect, expired cursor, final page, an empty feed and hidden or blocked content.
- Test 9:16, square and 16:9 video at 320px, in landscape and with enlarged text. Check that actions remain reachable and long captions can expand. The optional CC button uses same-origin WebVTT when video metadata includes published caption tracks, selecting the device language when available.
- Run the isolated Home path regression with `node tests/browser/reels-home.mjs` after building frontend assets. It needs Google Chrome and FFmpeg, with `REELS_TEST_FFMPEG` available for a custom executable path. Set `REELS_TEST_WEBKIT=1` and `REELS_TEST_FIREFOX=1` to add adaptive playback and reload checks in the iPhone WebKit profile and Firefox. On an older macOS host, `REELS_TEST_BROWSER_CORE` can point to the entry point of an installed compatible Playwright core with matching browsers.
- Set `REELS_TEST_RESPONSIVE=1` for three video aspect ratios across nine viewport sizes per browser profile, enlarged text, long captions and safe-area checks. Set `REELS_TEST_LONG_SESSION=1` for 100 consecutive touch swipes, unique Reel IDs, the three-player limit and checkpoint reload. On the Android shell, rotate from portrait to landscape and back while playing a noninitial Reel and verify the same Reel, viewport scale, stage height and system-bar contrast. Leave Reels and verify portrait orientation returns.

## Capacity and playback

- Run staging load tests at twice the observed peak request rate and peak concurrent viewing. Include first pages, repeated cursors, exhausted sessions and viewer filtering. Measure database time, Redis hit rates and memory, PHP worker saturation, CDN cache-hit rates and origin egress.
- Apply the `2026_12_21_000002_add_reels_media_lookup_index` migration through the normal release process before traffic promotion. Confirm the index is present and inspect query plans for the correlated video eligibility lookup. The isolated 10,005-item suite verifies pagination and recovery after the migration.
- Check direct Reel HTML and API responses use compression while preserving private cache policy, and verify immutable caching of hashed assets. Repeat same-Reel reload and forward/backward swipes at 400 Kbps and 800 Kbps, recording the full end-to-end timing and playback errors. Use physical iPhone, iPad and representative low-memory Android hardware for release acceptance.
- Home prepares one seeded request after visible playback begins and keeps up to two responses for 60 seconds. Compact continuation uses 36 eligible candidates per indexed ID scan and caches the emitted ranking. Compact first pages reuse briefly cached regional/language and global discovery pools of post IDs. Eligibility is applied per viewer, with followed creators, interests and fresh posts as inputs. If candidate retrieval uses the ranking budget, the first page uses the eligible candidate order. Sample cold-region latency before adding scheduled prewarming or a larger regional index.
- Use existing R2/CDN delivery and the priority HLS processing queues. Monitor queue age, playable-output delay, FFmpeg failures and origin misses. Increase worker capacity if queue age remains elevated at peak. Run the reconciliation and tiering checks in [Reels HLS processing](reels-hls-processing.md).
- Consider an AV1 trial only after measuring device decode support, time to first frame and net bytes saved. Evaluate Android Media3 only if tuned WebView still misses the playback targets in representative Samsung and low-memory cohorts. Compare both against the existing H.264/MP4 fallback and include rollback in each trial.
