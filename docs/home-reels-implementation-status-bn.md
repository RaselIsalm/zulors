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
- Physical Samsung: production 1.0.27 remains installed; current device is Dozing/keyguard, so new UI tests require unlock. Prior APK evidence is not counted as this release's evidence.
