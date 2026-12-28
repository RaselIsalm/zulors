# Home/Reels implementation ও release evidence — 2026-12-22

এটি implementation ledger; সব ৩৭টি finding সম্পূর্ণ বন্ধ হয়েছে—এমন দাবি নয়। Main project ও `zulors.com` ব্যবহৃত হয়েছে; testing project ব্যবহৃত হয়নি।

## অনুমোদিত policy

- Confirmed `.test` authors ও তাদের posts provenance দিয়ে চিহ্নিত হবে; কিছু delete নয়। General recommendation থেকে বাদ; explicit QA viewer allowlist-এ থাকবে।
- Home/Reels seen cooldown ২৪ ঘণ্টা। Raw events-এর পাশাপাশি deduplicated exposure receipts ও durable per-viewer/post summary; unseen শেষ হলে controlled refill।
- Cache-first reopen, background New posts, explicit snapshot apply; Following newest-first।
- Algorithm/data/ad policy default off; `FEED_PILOT_USER_IDS` দিয়ে canary। `FEED_SYNTHETIC_VIEWER_IDS` আলাদা; pilot হলেই synthetic access নয়।

## Finding ledger

| ID | বাস্তবায়ন/অবস্থা | Evidence/সীমা |
|---|---|---|
| 1 | API stage tracing যোগ | `Server-Timing`: feed-candidates, feed-ranking, feed-hydration; live percentile gate বাকি |
| 2 | Candidate relation set ছোট | comments/poll/quote hydration বাদ; সব feature ID-only নয়, query budget এখনও মাপতে হবে |
| 3 | Cached ranking page-only hydration | Slice ordered IDs before ORM hydration; candidate count দিয়ে পুরো page load নয় |
| 4 | Candidate ranking-এ topic writes বন্ধ | Existing topics বা transient extracted topics; publication/backfill pipeline-এর পূর্ণ audit বাকি |
| 5 | Payload budget খোলা | Full DTO redesign এই release-এ নেই; 100KB target অর্জিত দাবি নয় |
| 6 | Serial reopen refresh সরানো | One background prefetch; first-page coalescing tests |
| 7 | Saved session+cursor একসঙ্গে restore | Mobile/desktop VM regression |
| 8 | Expired-session POST resume | Recent 200 displayed IDs বাদ; retry fail-এ committed page ফেরত |
| 9 | Pagination failure/end আলাদা | Retry UI, metadata has_more, no permanent end on transient failure |
| 10 | Refresh-এ end/error reset | Home tap, manual refresh ও New posts apply |
| 11 | Home tap atomic apply | Actual mobile/desktop browser assertion |
| 12 | Background response pending snapshot | New posts button, reading list নিজে reorder নয় |
| 13 | Open-এ automatic snapshot replace বন্ধ | Cached content stays readable while refresh is held |
| 14 | Batch prepend order ঠিক | One concat, original server order retained |
| 15 | Fake refresh rotation বন্ধ | Failed network পুরোনো post ঘুরিয়ে সফল refresh দেখায় না |
| 16 | Pilot Home personalized path | Fast-start chronological bypass বন্ধ; global rollout এখনও gated |
| 17 | Legacy fast path unseen-first | Stable session order; new history summary after backfill |
| 18 | Home window ২৪ ঘণ্টা | Legacy fallback ও summary query দুটোতেই |
| 19 | Reels exclusion ২৪ ঘণ্টা | Direct links eligibility path আলাদা; compact refill-এর representative live gate বাকি |
| 20 | Exposure dedup + original timestamp | Summary count does not increment per progress event; >900 and boundary tests |
| 21 | Cached Following revalidates follow | Unfollowed author removed; resume fallback cannot introduce strangers |
| 22 | Fresh follow state + version ordering | Server observed_at; old cache cannot reverse acknowledged write; ETag ignores freshness timestamp |
| 23 | Viewer-scoped follow map | Account change clears state; late response ignored |
| 24 | Pilot Home author diversity | Alternate author when available; 60/25/15 slot preference relaxes for sparse inventory |
| 25 | Continuation past candidate window | Append eligible IDs before terminal page, keep earlier order; unique 105-item regression with 100-candidate window |
| 26 | Intermittent fallback এখনও পর্যবেক্ষণাধীন | Trace stages available; one successful run does not establish the old root cause |
| 27 | Provenance + policy + classification command | Dry run default, explicit --apply, no deletion; client/server cache policy namespaces |
| 28 | New confirmed QA events isolated | QA seen state retained, public metric/affinity/creator earning projection skipped; historical aggregate recompute এখনও বাকি |
| 29 | Playback metrics category corrected | Timeline metrics accepted; actual cold-frame/rebuffer percentile এখনও gate |
| 30 | Immediate durable event enqueue | Removed pre-outbox memory batching; recycled card attributes dwell to old exposure |
| 31 | Existing prefetch/arbiter retained | Intentional pause clears stall timer; CDN/ABR/long-video coverage এখনও অসম্পূর্ণ |
| 32 | Existing context/ranker available to pilot | Existing controls remain; global context matching off until evaluated |
| 33 | Production pilot ranker gate added | Existing ad pilot allowlist and mode still required; global ad strategy unchanged |
| 34 | Ad cooperative time budget | Stop scan and discard late winner at 100ms; does not interrupt an already-running SQL query |
| 35 | Ad exceptions reported + pilot diagnostics | No silent catch; logging failure does not alter charging |
| 36 | Legacy pilot served cooldown + atomic recheck | 30min cross-placement served cooldown; existing qualified-view caps retained |
| 37 | Spacing behavior preserved | Full campaign layout regression; eligible live ad spacing/accounting evidence still required |

## Commands ও rollback

`feed:classify-test-content` inventories by default; `--apply` marks approved provenance in batches of 200. `feed:backfill-seen --after-id=N --limit=10000` is resumable/idempotent and respects its batch limit. `feed:prune-seen` inventories; scheduled `--apply` prunes at most 10,000 expired receipts and summaries per run (7/30 day retention). No media, account, or post deletion.

Before deployment: complete build, Node/PHP/browser regressions, clean committed tree. Additive migrations remain on rollback; switch policy flags off rather than rolling schema down. Keep `.env` backup outside webroot. Existing release script supplies media/session guards and release rollback.

## Production baseline ও gates

Read-only inventory: HLS ready 204, queued 1,231, processing 5, unset 18; failed jobs 28. This is a point-in-time inventory, not proof of playable manifests. VPS swap full; sampled live swap-in/out zero, CPU idle ~60%, free/available RAM distinct. No DB restart or swap reset was performed.

Global rollout remains conditional on representative API/first-frame measurements, real Samsung cache/restart/scroll checks, synthetic exclusion, ad caps, and 24h observation. iPhone acceptance belongs to the user. Low-memory Android, 100–500 concurrent capacity, historical synthetic aggregate correction and HLS completion remain explicit gates. No millions-of-users or zero-lag guarantee is established.

Research principles were checked against [Instagram's multistage retrieval/ranking and caching](https://engineering.fb.com/2023/08/09/ml-applications/scaling-instagram-explore-recommendations-system/) and [Meta's Reels rendition/ABR engineering](https://engineering.fb.com/2023/02/21/video-engineering/av1-codec-facebook-instagram-reels/). Zulors uses bounded rules and its current inventory; it does not reproduce their private models or infrastructure.

Test results, live release identifier and canary evidence are appended after verification.

## Local release verification

- PHP full suite: 793 tests, 8,058 assertions, 0 failures/errors, 1 skipped; PHP 8.5.12, FFmpeg 6.1.1, MEDIA_QUEUE_CONNECTION=sync for the isolated local suite. No production Redis was used. Initial missing/old FFmpeg errors and ETag timestamp regressions were corrected before this final run.
- Node: 350/350 passed.
- Browser: mobile/desktop Chromium startup coalescing, cached reload, bounded 503 retry and Home tap passed. WebKit runtime unavailable; not counted as tested.
- Campaign browser: responsive 320/390/430/768/932/1440px, admin bulk actions and creative batching passed; that run skipped video-specific checks because FFmpeg was not on its PATH.
- Full `npm run build`, legacy CSS generation, `deploy/check-frontend-build.php` and `git diff --check` passed.
- Physical Samsung: production APK 1.0.27, Samsung SC-51C/API 36. Current post-deploy checks below were run after the user unlocked the device.

## Post-hotfix production verification

- Hotfix `90ef86d28609f8d4d29c1194beec6176e63caa68` was pushed to `main`; GitHub Actions run [51005462344](https://github.com/RaselIsalm/zulors/actions/runs/51005462344) completed successfully, including Build And Check and Deploy Live.
- Production `/up` returned HTTP 200 after promotion. Runtime config confirms global ranking is off, policy version is `home-reels-v3`, and the QA-only pilot/synthetic allowlists remain separate.
- Public seed smoke: 10/10 concurrent requests with a browser-like user agent returned HTTP 200 and 12 posts each (39,309-byte cached body). App-reported seed/server timing ranged 53–386ms; client wall time ranged 0.9–4.8s. A bare Python request without a browser user agent received 403; the browser-like request succeeded. This is a small smoke check, not a capacity test.
- The 12 post IDs returned by the live seed were checked read-only against production DB provenance: all 12 had `feed_origin=organic` and `is_feed_test_account=0`.
- Samsung restart check after the new policy-cache namespace: the first reopen showed splash at 0.7s, skeleton at 3s, and content by 7s while warming the new cache. A second force-stop/reopen showed splash at 0.7s and cached Home content by the 1.5s sample; “New posts” appeared by 3s. Thus repeat reopen works cache-first, but the first open after cache invalidation and the <=700ms target do not pass.
- Samsung Reels check: Explore → Reels rendered a playing video; a 1.5s-separated screen capture changed substantially, and one vertical swipe displayed the next Reel. No `FATAL EXCEPTION` or `ANR in` entry appeared in the checked logcat window. This is one device and a short interaction sample, not a broad device/network matrix.
- Refreshed production R2 video inventory (1,455 processed post videos): 293 `ready`, 1,139 `queued`, 8 `processing`, 15 `unset`, 0 `failed`. Encoding versions: v7 178, v6 101, v5 14, unset 1,162. A `ready` state alone does not prove every manifest and segment is playable; the current-version backlog remains large and was not requeued in this verification.
- Server swap remained fully used (2.0/2.0 GiB) despite about 3.8 GiB available RAM at the sampled moment. No swap reset, DB restart, or production stress test was performed.

## Remaining release gates

- Reduce and measure cold Home first-content time on cache miss; current observed samples exceed the proposed 700ms cached target and the first post-invalidation open took about 7s.
- Investigate the 0.9–4.8s client wall-time spread despite lower app-reported timing; collect a representative longer window before setting API p95.
- Complete HLS v7 coverage and verify manifests/segments; do not infer successful playback from queue state alone.
- Run an approved load test outside live production load, covering 100–500 concurrent users; this has not been performed.
- Test a low-memory Android device and iPhone Safari/iPad. The iPhone acceptance remains with the user.
- Observe seen cooldown, ad caps/spacing, and ranking behavior over a representative 24-hour window; global algorithm/ad policy remains gated.
- Recompute historical synthetic-event aggregates and check the existing analytics/creator projections; this hotfix prevents new general-feed test content exposure but does not rewrite historical aggregates.
- Measure long-video seek, background return, HLS rendition switching, slow-network rebuffering, and broader swipe stability across a device/network matrix.
