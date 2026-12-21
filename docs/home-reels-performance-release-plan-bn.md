# Zulors Home ও Reels: performance, ranking ও release plan

তারিখ: ২২ ডিসেম্বর ২০২৬। অবস্থা: পরিকল্পনা; implementation বা deployment completion report নয়।

Scope: `/Users/muhmmadrasel/Documents/zulors-main`, `main`, `https://zulors.com`, production Android app। `testing.zulors.com` বা আলাদা testing project ব্যবহার করা হবে না। Local fixtures এবং isolated test database এই main repository-তেই থাকবে।

## 1. উদ্দেশ্য ও বর্তমান অবস্থা

দ্রুত cache render, সঠিক follow/seen state, stable pagination, নির্ভরযোগ্য playback এবং সীমিত latency-তে personalized feed তৈরি করা। প্রতিটি পরিবর্তনের জন্য reproducible test, আগে/পরের measurement, reversible rollout এবং production evidence লাগবে।

সর্বশেষ যাচাইকৃত deployed baseline: `74a65a9c`। বর্তমান working tree-তে আগের অসম্পূর্ণ implementation/test changes আছে। নতুন implementation-এর আগে সেগুলো diff review করে এই plan-এর behavior-এর সঙ্গে মিলিয়ে নিতে হবে; অন্ধভাবে commit, overwrite বা deploy করা যাবে না। বিশেষ করে reopen-এ স্বয়ংক্রিয় feed replacement-এর বদলে নিচের New posts policy প্রযোজ্য হবে।

আগের audit-এর sample, নতুন benchmark নয়:

| Sample | End-to-end | App time | DB time | Decoded JSON |
|---|---:|---:|---:|---:|
| Home first fast | 2.64s | 1.09s | 568ms | 102KB |
| Home cached | 1.65s | 373ms | 122ms | 105KB |
| Home ranked | 4.24s | 2.79s | 950ms | 177KB |
| Reels | 3.10s | 1.04s | 500ms | 114KB |

Candidate generation sample: 150 candidates, 41 queries, ~1.54s। Indexগুলো production-এ আছে; missing index ধরে নতুন duplicate index যোগ করা যাবে না। Seen query EXPLAIN-এ temporary/filesort ছিল, কিন্তু ছোট sample-এ সেটিই প্রধান bottleneck প্রমাণিত হয়নি।

Data inventory snapshot: 6,618 active posts-এর 6,463টি `.test` account থেকে; ranked 30-post sample-এ 11টি test-author post। এটি data provenance ও recommendation policy-এর বিষয়। Blanket email-domain deletion বা শুধু caption matching দিয়ে moderation করা হবে না।

## 2. প্রকাশিত research থেকে গ্রহণযোগ্য নীতি

- TikTok interaction, completion/skip, content ও user context ব্যবহার করে recommendations ব্যাখ্যা করে। Zulors-এ explicit feedback, following ও meaningful watch আলাদা signal থাকবে। [TikTok Help](https://support.tiktok.com/en/using-tiktok/exploring-videos/how-tiktok-recommends-content)
- Instagram retrieval → early ranking → later ranking → reranking এবং cache/pre-computation ব্যবহার করে। Zulors-এ ছোট candidate records rank করে শুধু final page hydrate করা হবে। [Meta Engineering](https://engineering.fb.com/2023/08/09/ml-applications/scaling-instagram-explore-recommendations-system/)
- Facebook/Instagram relevance একাধিক signal-এর সমন্বয়ে নির্ধারণ করে। একটি raw engagement count বা watch-time metric-কে একমাত্র objective করা হবে না। [Meta ranking explanation](https://about.fb.com/news/2023/06/how-ai-ranks-content-on-facebook-and-instagram/)
- Meta video engineering-এ ABR, prefetch এবং decoder startup-এর গুরুত্ব দেখানো হয়েছে। Zulors-এ API latency ও first decoded frame আলাদা মাপতে হবে। H.264/AAC compatibility বজায় রেখে existing HLS tune করতে হবে; codec বদল নিজে performance fix নয়। [Reels delivery](https://engineering.fb.com/2023/02/21/video-engineering/av1-codec-facebook-instagram-reels/), [Facebook video delivery](https://engineering.fb.com/2024/12/10/video-engineering/inside-facebooks-video-delivery-system/)
- Heavy offline work ও lightweight online serving আলাদা রাখার নীতি ad ranking-এও প্রযোজ্য। Zulors-এর বর্তমান data/capacity অনুযায়ী bounded rules ও aggregates দিয়ে শুরু হবে। [Meta ads architecture](https://engineering.fb.com/2026/08/05/ml-applications/from-user-sequences-to-scaling-laws-a-multi-stage-architecture-for-metas-ads-ranking/)

এগুলো প্রকাশিত architecture-এর নীতি। TikTok/Meta-এর private weights, infrastructure বা exact algorithm জানা আছে—এমন দাবি করা হচ্ছে না। নিচের numbers ও policies Zulors-এর প্রস্তাবিত engineering targets।

## 3. Release acceptance targets

Controlled normal mobile network: 10Mbps download, 80ms latency। Slow profile: 1.5Mbps, 300ms latency। Device model, WebView/browser version, codec, cold/warm cache ও source rendition report-এ থাকবে।

| Metric | Initial acceptance target | Measurement |
|---|---|---|
| Cached Home content | p95 ≤300ms after JS/store ready; Android launch থেকে readable cache p95 ≤700ms | পৃথক app-launch ও UI-ready marks |
| Origin cached feed API | p95 ≤250ms | server trace, বিজ্ঞাপন-সহ total serving time |
| Origin fresh ranked feed API | p95 ≤800ms | candidate, rank, hydration, ads breakdown |
| Origin Following API | p95 ≤300ms | populated accounts |
| Normal-network feed request | end-to-end p95 ≤1.5s | একই location/profile-এ measured |
| Prefetched next video | visible থেকে first decoded frame p95 ≤500ms | frame callback/real playback clock |
| Cold video start | normal p95 ≤1.5s; slow p95 ≤3.5s | playable HLS এবং MP4 আলাদা |
| Normal-network rebuffer ratio | ≤1% of measured playback time | buffering ও user pause আলাদা |
| Home payload | 30-item standard fixture decoded ≤100KB ও baseline থেকে অন্তত 40% reduction | documented large-content exceptions; wire bytes-ও record |
| Correctness | no cross-account state; no cursor/session mismatch; no premature end-of-feed | automated invariants |
| Crash/ANR | নির্ধারিত device test matrix-এ 0 observed | device logs ও run counts |

এগুলো achieved result নয়। Representative baseline ও capacity test-এ বাস্তবতা যাচাই হবে। লক্ষ্যে না পৌঁছানো cohort-কে green বলা যাবে না। প্রথম iteration-এ অন্তত 100 comparable API samples; full canary promotion-এর আগে যথেষ্ট real cohort traffic এবং অন্তত 1,000 sampled API requests। Sample count কম হলে percentile provisional থাকবে।

## 4. নির্ধারিত product behavior

### Home, Following ও Reels

- Home: followed accounts-এর fresh unseen posts অগ্রাধিকার, এরপর relevant interests ও discovery; নতুন creator-এর জন্যও exposure থাকবে। পর্যাপ্ত inventory থাকলে প্রাথমিক tuning range 50–65% followed, বাকিটা interest/discovery। এটি experiment parameter, স্থায়ী platform formula নয়।
- Following: অনুমোদিত following authors-ই থাকবে; default newest-first, stable `(created_at,id)` ordering। Approved private-follow permission, block/mute ও unfollow প্রতিটি page/cache read-এ যাচাই হবে। Follower হলেই reciprocal following ধরে নেওয়া হবে না।
- Reels: meaningful watch, completion, skip, share/save, negative feedback, recency ও diversity। Paused, buffering, seek এবং hidden time থেকে watch-score বাড়বে না।
- এক author-এর consecutive post এড়ানো হবে যখন বিকল্প eligible inventory আছে; configurable sliding window-তে topic ও author exposure সীমিত থাকবে। Inventory shortage-এ documented relaxation হবে।
- Explicit direct post/Reel link দেখা content-ও খুলতে পারবে, তবে authorization/safety checks বজায় থাকবে। Own newly published post তাৎক্ষণিকভাবে দৃশ্যমান থাকবে।

### Restart ও refresh

- Minimize/resume: একই session ও anchor রাখবে; video pause/resume সঠিকভাবে হবে। নতুন পোস্টের জন্য background sync।
- Force-close/reopen: cached readable content আগে; তারপর background revalidation। ব্যবহারকারী পড়ার সময় list reorder হবে না।
- নতুন ফল এলে non-intrusive “New posts” indicator; tap বা pull-to-refresh-এ atomic snapshot switch। Home re-tap top-এ নিয়ে নতুন snapshot apply করবে।
- Refresh fail হলে পুরোনো feed ব্যবহারযোগ্য থাকবে; শুধু rotation করে refresh সফল হয়েছে বলে দেখানো হবে না।
- No cache থাকলে bounded skeleton, retry state; offline হলে cached/offline status। Cache না থাকা device-এ network ছাড়া content নিশ্চয়তা দেওয়া সম্ভব নয়।

### Seen ও feedback

- Home-এর initial cooldown 24 ঘণ্টা; Reels-এর duration আলাদা configurable policy, existing behavior পরিবর্তন করলে measurement ও versioning থাকবে। Fast, ranked, cached ও fallback path-এ একই eligibility policy চলবে।
- একটি exposure-এর impression/watch/complete মিলে একবারের exposure; unique event ID ও playback/exposure ID দিয়ে deduplicate করা হবে।
- Seen history timestamp UTC, event occurrence এবং receive time আলাদা; offline/retried event history ভুলভাবে দীর্ঘায়িত করবে না।
- পর্যাপ্ত fresh eligible inventory থাকলে cooldown-এর মধ্যে organic repeat নয়। Inventory শেষ হলে least-recently-seen controlled refill এবং exhaustion metadata; infinite repeat loop নয়।
- Hide, block, mute ও ineligible content refill-এর জন্য ফেরানো যাবে না। Deleted/private permission revoked content cache-এ থাকলেও server-এ পুনরায় eligible হবে না।

### বিজ্ঞাপন

- প্রাথমিক pacing: Home-এর প্রথম slot 6 organic item-এর পরে, Reels-এর প্রথম slot 5টির পরে; subsequent slots global organic offset ধরে existing ~30-item interval দিয়ে শুরু। Page boundary/reset/dedup slot counter নষ্ট করবে না। পরিবর্তন একটি experiment হবে।
- Existing viewable caps, budget, country/audience, approval ও funding checks বজায় থাকবে। Served cooldown এবং qualified-view cap আলাদা গণনা হবে।
- Global user/campaign frequency policy Home ও Reels-এ সমন্বিত হবে। Unviewed refresh-এর ফলে একই ad বারবার ফেরানো ঠেকাতে configurable served cooldown প্রয়োগ হবে।
- Ad selection-এর আলাদা deadline; সময় শেষ হলে organic response যাবে। Late ad এসে current viewport-এ ঢুকে layout shift করবে না। Budget eligibility/charge checks cached winner ধরে bypass করা যাবে না।

## 5. Architecture

```mermaid
flowchart TD
    A[Android ও Web: viewer-scoped cache + scroll anchor] --> B[Feed API: session + cursor + policy version]
    B --> C[Eligibility: permissions, provenance, follow, seen, negative feedback]
    C --> D[Cached candidate IDs + compact features]
    D --> E[Lightweight scoring + author/topic diversity]
    E --> F[Stable session window + continuation]
    F --> G[শুধু requested page-এর batch hydration]
    G --> H[Bounded ad selection + pacing]
    H --> A
    A --> I[Durable deduplicated interaction outbox]
    I --> J[Async seen, affinity ও quality aggregates]
    J --> C
    J --> D
    K[Separate encoding workers] --> L[R2/CDN: HLS renditions + segments]
    L --> A
```

## 6. বাস্তবায়নের ক্রম ও phase gates

### P0 — Baseline, tracing ও reproducible failures

- 37 findings-এর evidence ledger: observed/code-confirmed/hypothesis, exact file/API/query, reproducible steps, owner, fix commit, test এবং release SHA। Intermittent fallback-এর fresh trace না পাওয়া পর্যন্ত root cause unresolved থাকবে।
- Existing uncommitted changes review; coherent changesets ও meaningful regression tests নির্ধারণ।
- Home fast/ranked/cache hit/miss, Following, follower/following lists, stories/suggestions, Reels, ad-present/no-ad profile।
- Request ID, API p50/p95/p99, SQL count/time, hydration, ranking, cache wait, ad deadline, first-frame, stall, cache cohort record। Credentials বা raw personal content log নয়।
- Production read-only schema/index/EXPLAIN review। Missing-topic worst case ও repeated relation hydration isolate করা।
- Error/fallback reason counters ও production diagnostics কাজ করা নিশ্চিত করা।

Gate: repeatable benchmark ও root-cause ledger; incidental successful run দিয়ে failure বন্ধ করা যাবে না।

### P1 — State correctness, restart ও pagination

- Viewer+feed+policy-scoped snapshot envelope: ordered IDs, session ID, cursor, expiry, ranking version, ETag, anchor post ID ও timestamp।
- Session valid হলে compatible snapshot restore; expiry হলে server-supported resume/new session দিয়ে current anchor ও recent IDs deduplicate করে continuation। Client cursor নিজে বানাবে না।
- First page atomic apply; correct batch order; Home tap/pull action consistent; pagination loading/end/error আলাদা state। Failed page committed offset advance করবে না। Refresh-এ end-state reset।
- Background sync-এ New posts indicator; read position-এ স্বয়ংক্রিয় prepend বন্ধ; refresh-এ cache rotation সরানো।
- Slow/stale responses viewer generation ও request sequence দিয়ে reject; account change-এ global follow state/cache clear। Author-follow state authoritative fresh version দিয়ে reconcile; pending optimistic write-এর সঙ্গে late stale response conflict resolve।
- Like/save/follow pending writes-এর acknowledgement, rollback ও restart recovery; in-memory optimistic state-কে confirmed server state হিসেবে persist করা যাবে না।
- Telemetry event durable outbox-এ দ্রুত enqueue; event retries idempotent; force-kill boundary পরীক্ষা।

Gate: restart/reload/session expiry/offline/account-switch/error injection tests; no duplicated page, cross-account state বা lost pagination recovery।

### P2 — Data provenance, seen history ও unified ranking

- `.test`, imported, generated ও real account/post-এর dry-run inventory; explicit provenance field/cohort তৈরি। Historical uncertain data আলাদা review bucket।
- General recommendation cohort থেকে confirmed synthetic content/interactions বাদ; QA cohort-এ controlled fixtures থাকবে। Post, media বা account delete নয়।
- Aggregate ranking stats থেকে synthetic contribution আলাদা recompute; public like/comment count correction আলাদা auditable migration, নির্বিচারে reset নয়।
- Eligible organic inventory পুনরায় গুনতে হবে। Audit অনুযায়ী test exclusion-এর পরে pool খুব ছোট হতে পারে; starvation/empty-feed fallback আগে প্রস্তুত করতে হবে। শুধু 24h rule পূরণ করতে hidden/test content চুপিসারে ফেরানো যাবে না।
- Per-viewer/post seen summary: last_seen_at, last_exposure_id, exposure_count এবং last meaningful interaction। Event log raw history থাকবে; request-এ সব events COUNT করা হবে না। Redis acceleration + database durability; cache miss-এ correct fallback।
- Eligibility → multiple candidate sources → compact feature ranking → diversity → stable window। Fast path cached personalized IDs ব্যবহার করবে; chronological path কেবল explicit Latest বা documented cold fallback।
- Normalized signals: relationship, freshness, relevant interests, bounded quality/engagement; negatives, repeats ও low-confidence/synthetic signals বাদ। Versioned weights, reason codes এবং controlled evaluation।
- Personalized cache invalidation/versioning: follow/unfollow, block/mute, hide/delete, new own post এবং content policy changes।
- 150-item window শেষে নতুন eligible continuation batch; cursor থাকবে stable ordered session window-এ, rerank হবে protected future tail-এ।

Gate: 23:59/24:01 boundaries, >900 exposures, offline events, low inventory, fresh eligible inventory, diversity, direct links, Following permissions এবং unseen/seen/discovery mixing tests।

### P3 — Query, cache ও payload optimization

- Candidate query প্রথমে IDs + ছোট feature columns; media/comments/polls/reactions candidate bucket-এ hydrate নয়।
- Page IDs নির্বাচন ও viewer visibility revalidation-এর পরে শুধু returned page batch hydrate। Visibility change-এ consumed offset সামনে আগানো, shortened page refill—skip/duplicate পরীক্ষা।
- Topic, language, duration ও aggregate quality post publication/update jobs-এ compute; existing content resumable backfill। Feed GET-এ hidden topic writes বাদ।
- Post card DTO-তে প্রয়োজনীয় fields; comments/detail on demand; quoted media যথাযথ lazy fetch। Mobile/desktop/native compatibility version করা।
- Shared cache-এ শুধু public candidate IDs/immutable public fields; personalized eligibility/relationship কখনও অন্য viewer-কে serve নয়। Follow counts/suggestions batch fetch ও bounded caching।
- SWR এবং per-key single-flight; cache stampede lock timeout হলে bounded stale eligible result। Fresh ranked response background-এ prepare করা।
- Query budget initial goal: steady 30-item page-এ bounded ≤20 SQL queries; candidate scan-এর relation-query growth বাদ। Existing indexes verify করে শুধু measured plan-এর জন্য additive index/migration।
- Organic+ad response এবং ETag validators-এর semantics পরীক্ষা; organic 304 যেন dynamic campaign policy ভুলভাবে freeze না করে।

Gate: equivalent visible content/permissions, ≤page-size hydration, cold/hot DB plans ও payload budget; representative dataset-এ লক্ষ্য পূরণ।

### P4 — Media delivery, prefetch ও scrolling

- First-frame, player readiness, API availability ও actual buffer আলাদা trace; sample video manifest/codec/segment timing-এর correlation।
- এক active playback owner; next item-এর সীমিত prepared buffer; reverse direction-এর জন্য ছোট recent cache। Slow network, save-data, thermal/low-memory অবস্থায় speculative work কমবে।
- HLS ABR-এ first decodable low/medium rendition দ্রুত, throughput অনুযায়ী quality upgrade। Startup-এ HD অপেক্ষা নয়; error/stall-এ bounded fallback।
- Existing 240/360/480/720 inventory ও source dimensions/bitrate অনুযায়ী ladder verify; MP4 faststart, byte-range, poster, HLS codec এবং CDN headers audit।
- HLS reconcile-এ eligible count zero হলেই সব historical video ready ধরে নেওয়া যাবে না। Ready/queued/failed/skipped ও পুরোনো encoding version-এর আলাদা inventory, actual manifest/segment probe এবং resumable repair দরকার।
- Off-screen player pause/stop network; far-away card controller release; unmount callback/timer cleanup; seek, loop boundary ও handoff-এ correct watch clock।
- Video dimensions আগে reserve; dynamic caption/ad/quoted media height ও virtualization anchor correction। Scroll measurements-এ layout thrash ও long tasks profile।
- Encoding queue web/DB resources থেকে isolate; bounded ffmpeg concurrency, job timeout/retry ও queue fairness। Existing ready media অযথা re-encode নয়।

Gate: normal/slow profiles-এ 100 distinct items, up/down/reverse navigation, long video seek, mute, pause, lock/background, Home↔Reels handoff; memory plateau ও zero off-screen audible playback।

### P5 — Ad selection, frequency ও production observability

- Production relevance rollout restriction explicit versioned feature flag-এ review; contextual matching shadow decision আগে record, এরপর cohort pilot। পুরোনো logic-এর তুলনায় relevance/latency/cap correctness পরীক্ষা।
- Candidate IDs ও reusable context/aggregate features precompute; per-request repeated work বাদ। Target selection budget initially 100ms, measured environment অনুযায়ী tune। Timeout হলে ad-free organic response।
- Global organic offset-based placement, session refresh-এ repeat-ad suppression এবং page/dedup/merge-safe spacing। Ad slot dimensions আগে reserve।
- Existing daily/weekly qualified-view caps preserve; served cooldown, cross-placement policy ও negative feedback যোগ/সমন্বয়। Concurrent attach/viewability/charge races test।
- Eligibility, inventory shortage, cap, timeout, creative unavailable ও error reasons production dashboard-এ থাকবে। Diagnostics যেন response, impression বা charge পরিবর্তন না করে।
- Financial checks authoritative transaction-এ থাকবে; budget/pacing/spend counters stale cache ধরে final approval নয়।

Gate: controlled campaign rendering on main domain, zero spacing/cap violation; billing/concurrency correctness isolated test DB-তে। Real advertiser-এর campaign-এ bulk paid impressions/clicks তৈরি করে load test নয়। Ad sample না এলে state `not exercised`, pass নয়।

### P6 — Android/web regression, release ও capacity

- Full PHP/Node/browser checks applicable to changes; local ffprobe dependency ও PHP test memory requirement আগে ঠিক করে previous environment errors resolve। Build green হওয়া functional/device pass-এর বিকল্প নয়।
- Production-config signed APK এবং AAB; API domain, debug flag, native bridge, package/versionCode, signing certificate ও Play App Signing compatibility verify। Existing sideload certificate Play Store update-এর সঙ্গে মেলে ধরে নেওয়া যাবে না।
- Available Samsung device-এ 20 force-close/reopen, 20 background/foreground, 100-item scroll/playback session; logs, video timings ও artifact hash সংরক্ষণ। Low-RAM Android physical device না থাকলে emulated pressure ফল ও physical coverage gap আলাদা report।
- Chrome desktop/Android, Firefox ও WebKit automated browser checks; user-এর real iPhone test আলাদা acceptance evidence।
- DB migration backward-compatible; incremental backfill, counts/checksums, pause/resume ও rollback। Rollback code-এর সঙ্গে নতুন data/schema compatible থাকতে হবে।
- Same main domain-এ account/cohort feature flags: internal QA → 1% → 5% → 25% → 100%। Cohort assignment stable; old safe path operational। এক release-এ সব flags global on নয়।
- প্রতিটি release: reviewed commit → main push → CI → production build/preflight → staged release folder → atomic promotion → source/build SHA verification → authenticated live checks → cohort observation।
- Baseline পাসের পরে authenticated mixed workload 10→25→50→100 concurrent sessions; পর্যাপ্ত headroom প্রমাণ হলে তবেই 250/500। Feed reads, pagination, event ingest, realistic think time ও CDN media আলাদা মাপা। `/up` test capacity proof নয়।
- Production stop thresholds: app 5xx >1% for 1 minute, p95 >2× baseline for 2 minutes, CPU >85% sustained 2 minutes, DB active connections >70% capacity, OOM/abnormal swap-in বা positive spend mismatch। DB restart/outage injection production-এ নয়।
- Regression হলে rollout stop/flag off; deployed release rollback, এরপর authenticated feed/playback recheck। Trace ও failed evidence রেখে root cause fix।
- General cohort-এ অন্তত 24h observation, 24h seen policy, next-day reopen ও campaign reset boundary পর্যবেক্ষণের পরে final closeout।

Gate: release checklist-এর প্রতিটি required item passed; blocked বা untested item green নয়।

## 7. Audit findings coverage map

| Audit finding IDs | Work package | Completion evidence |
|---|---|---|
| 1–6 | P0/P3: latency, hydration, topic writes, payload, serial refresh | request trace, SQL/payload comparison, cache-hit/miss runs |
| 7–10 | P1: session/cursor, expiry, retry/end-state | force-close, expiry ও page-failure regression |
| 11–15 | P1: Home tap, New posts, anchor, order, real refresh | mobile/desktop user-flow recordings ও assertions |
| 16–20 | P2: personalized fast path, cooldown, unique exposures | fixed-time unseen/seen tests ও versioned scores |
| 21–23 | P1/P2: unfollow cache, fresh state, account isolation | cross-device/account tests, late-response races |
| 24–26 | P2: diversity, continuation, intermittent fallback | 150+ inventory sequence, fallback root-cause trace |
| 27–28 | P2: synthetic provenance ও metrics isolation | dry-run inventory, approved cohort policy, before/after counts |
| 29–31 | P4/P6: frame latency, durable events, long-scroll resources | physical Android recordings, traces ও soak results |
| 32–37 | P5: context/ranker, latency, diagnostics, caps, spacing | shadow/pilot outcomes, ad rendering ও accounting assertions |

## 8. Required test matrix

| Area | Cases | Pass condition |
|---|---|---|
| Feed startup | no cache, hot cache, stale cache, offline, corrupted cache | readable content বা bounded recovery, no stuck spinner |
| Lifecycle | minimize, kill, reboot/reopen, session expired, account switch | correct viewer/anchor/state; safe resume |
| Pagination | new/deleted/hidden posts, retry, refresh during page request, cursor expiry | no duplicates, skip caused by offset shift, wrong session বা premature exhaustion |
| Relationships | follow/unfollow/request/approve, device A→B, offline rollback | server confirmed state wins; unauthorized author absent |
| Engagement | like/unlike/save pending write, retries, kill before ack | one confirmed action, no phantom persisted interaction |
| Seen policy | 23:59/24:01, duplicates, >900 posts, offline timestamp, fresh pool empty | cooldown correct when inventory available, controlled refill otherwise |
| Ranking | warm/cold accounts, no following, sparse topics, discovery, negative feedback | explainable ordered IDs, diversity/eligibility invariant |
| Data provenance | test-author content, synthetic reaction contribution, QA/general cohorts | no confirmed synthetic leak to intended general cohort |
| Playback | 100 distinct items, forward/back, seek/end/loop, slow network, background | defined first-frame/rebuffer targets, no leaked players |
| Layout | 320px phone, tablet, landscape, captions, large font, ad height | usable controls, no unexpected anchor jump |
| Ads | no inventory, deadline, placements, hide/report, daily/weekly/served limits | correct spacing/caps, stable layout, atomic accounting |
| Load/recovery | authenticated 10→100 ramp, Redis miss, API transient 5xx | headroom and bounded retry; no stampede |
| Release | migration, matching assets, versioned cache, old Android compatibility, rollback | same release SHA, working feed and recovery after promotion |

## 9. Capacity growth path

বর্তমান single VPS-এর সর্বোচ্চ capacity মাপতে হবে; কয়েক কোটি user সামলানোর প্রতিশ্রুতি একটি feed patch দিয়ে প্রতিষ্ঠিত হয় না।

1. এখন: SQL/hydration কমানো, bounded caches/workers, web/encoding resource separation, production traces।
2. Measured growth: একাধিক stateless app node, shared Redis/session store, controlled DB connection pool, separate encoding hosts।
3. Further scale: DB read replicas যেখানে replication lag গ্রহণযোগ্য; read-your-write follow/permissions/budget authoritative source-এ। Background candidate materialization, event ingestion workers ও independent media capacity।
4. Real organic data যথেষ্ট হলে retrieval embeddings/ANN বা learned ranking evaluate; ML launch-এর আগে offline quality ও serving budget তুলনা। Existing data-তে বহু heavy model/GPU যোগ করা প্রথম optimization নয়।

Paid infrastructure change-এর আগে measured bottleneck, proposed sizing, monthly cost, migration ও rollback-এর concrete review দিতে হবে।

## 10. Definition of done ও delivery artifacts

- সব 37 finding-এর status: fixed / verified acceptable / explicitly deferred with reason। Hypothesis-কে fix বা pass বলা যাবে না।
- Test report: baseline/after, cohort, network/device, sample count, p50/p95/p99, cold/warm cache, query count, decoded/wire bytes, frame/stall এবং crash logs।
- Git commit IDs, CI result, production SHA, feature-flag values, migration/backfill status এবং rollback reference।
- Release APK/AAB hash, certificate/version metadata ও Samsung test evidence। Real iPhone/user acceptance এবং unavailable low-memory device coverage স্পষ্ট থাকবে।
- Synthetic-content policy এবং organic inventory exhaustion behavior documented।
- Production dashboards: feed/ads/playback latency, 5xx, cache hit, queue age, worker memory, DB connections, seen-repeat ও negative feedback।
- Final report-এ কী live, কোন cohort-এ live, কোন tests পাস এবং কী বাকি—একসঙ্গে থাকবে। Global no-error বা unlimited capacity guarantee দেওয়া হবে না।

এই plan নিজে implementation, app test pass বা production rollout সম্পন্ন হওয়ার প্রমাণ নয়।
