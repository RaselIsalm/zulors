# Zulors Creator Monetization: সঠিক হিসাব, automatic update ও পূর্ণ history

তারিখ: ২১ ডিসেম্বর ২০২৬। ভিত্তি: বর্তমান `main` implementation এবং live read-only analytics audit। এটি implementation plan; নিচে প্রস্তাবিত কাজগুলো ইতিমধ্যে complete বা deployed দাবি করা হচ্ছে না।

## ১. উদ্দেশ্য ও অপরিবর্তিত সিদ্ধান্ত

Creator নিজের প্রতিটি content-এর performance, পরিবর্তনের history, qualified views এবং earnings বুঝতে পারবে। একই metric Home, Analytics, Content ও Post Insights-এ একই সংজ্ঞা ও source অনুযায়ী দেখাবে। খোলা পেজে manual reload ছাড়াই যাচাই করা নতুন data আসবে।

- Admin-এর follower threshold পূর্ণ হলে আবেদন; approval-এর পর Dashboard এবং earning eligibility। সর্বশেষ সিদ্ধান্ত অনুযায়ী earning শুরুর জন্য নতুন bank-verification gate যোগ হবে না। Program enabled, approval effective time, currency, content eligibility ও view checks বহাল থাকবে।
- প্রথম eligible view থেকেই fractional earning entitlement হিসাব হবে; ১,০০০ views একটি rate-display unit, earning unlock threshold নয়।
- মাস শেষে verified earning বর্তমান ZulorsPay Wallet-এ একবার credit হবে। Existing Withdraw request ও Admin-এর manual bKash/Nagad/bank payout চলবে। নতুন Wallet, Withdraw form বা automatic bank-transfer system তৈরি হবে না।
- বর্তমান Toolbar, PageTitle, card/list/modal, SvgIcon registry, font, spacing, shape, border, light/dark tokens এবং navigation ব্যবহার হবে। Existing global design বদলাবে না। প্রয়োজনীয় নতুন metric/history row একই components-এর মধ্যে বসবে। Post Insights modal থাকবে।
- Native Android/iOS code বা bridge বদলানোর প্রয়োজন না হলে website release WebView-তেও চলবে। পুরোনো খোলা asset/session-এ reload বা app reopen লাগতে পারে; বাস্তব device tests ছাড়া native acceptance complete বলা যাবে না।

## ২. বর্তমান অবস্থা: আছে, bug আছে, নতুন কাজ বাকি

| অংশ | বর্তমান প্রমাণ | কাজ |
| --- | --- | --- |
| Threshold, Apply, Admin review, approved Dashboard | Basic flow ও entry implemented, tested | Approval/rejection/suspension changes খোলা page-এ reflect; accepted follower count server-এ reconcile |
| Home/Analytics cards ও ৭/১৪/৩০ filter | API ও UI আছে | Automatic refresh নেই; consistent definitions, time boundaries ও history যোগ |
| Views, unique viewers, reach | Feed events থেকে query আছে | Video chunks projection fix, surface coverage audit, totals/daily/post reconciliation |
| Engagement | Aggregate counters দেখায় | Latest 30 posts-এর সীমা ভুল; lifetime counters period summary-তে ঢুকছে |
| Followers | Period-এর current accepted follow rows গোনে | Total/New/Lost/Net আলাদা; accept-time ও unfollow history; per-post attribution |
| Content Library | Types, sorting, pages, previews আছে | Older active content, mixed story sorting, archived pagination এবং editing link যাচাই/সম্পূর্ণ |
| Post Insights | Reach/views/reactions/shares/comments/saves/audience/video basics আছে | Live update, activity charts/history, clicks, attributed follows, unique engagement বাকি |
| Story history | Expired metadata snapshot এবং endpoint আছে | Period filter, measured historical engagement, frame flow ও unavailable states অসম্পূর্ণ |
| Qualified Views | Threshold, self/test exclusions, rolling 24h ও log আছে | Eligibility coverage, trustworthy visible-time evidence, duplicate rejection logging ও reason precision যাচাই |
| Earnings/Wallet settlement | Budget allocation ও idempotent credit implemented/tested | Post-level finalized allocation/history, estimate snapshots, adjustment statement UI, complete reconciliation |
| Appeals/traffic review | Submit/read/review ও basic admin lists আছে | Creator appeal status/history, admin evidence/pagination, rule-based review; flag মানেই fraud নয় |
| Demographics | Country/gender/age aggregate আছে | Missing age→under_18 bug, unknown labels, small-audience suppression; inferred data verified নয় |
| Real-time | Creator-specific push/poll/focus refresh নেই | Existing Reverb/Echo infrastructure-এ private update path ও HTTP fallback |
| Design/QA | Build, existing unit tests এবং responsive checks পাস করেছে | Audit-specific tests ৩টি bug reproduce করেছে; এগুলো fix না হওয়া পর্যন্ত acceptance fail |

আগের passing suite snapshot/rendering ও কিছু accounting path যাচাই করেছে। সেটি নতুন পাওয়া analytics bugs অনুপস্থিত থাকার প্রমাণ নয়।

## ৩. প্রতিটি শব্দ/metric-এর স্থির অর্থ

একটি shared metric specification থাকবে: UI label/translation key, definition, source, unit, time window, supported content, freshness, empty/unavailable state, authorization এবং acceptance test। Client একই label-এর আলাদা হিসাব তৈরি করবে না।

| Label | সঠিক সংজ্ঞা ও আচরণ |
| --- | --- |
| Impressions | Content valid visibility condition পূরণ করে স্ক্রিনে এসেছে কতবার; load/request count নয় |
| Reach | একই range-এ content দেখা eligible আলাদা account-এর সংখ্যা; view-duration threshold পূর্ণ হওয়া জরুরি নয় |
| Views | Valid image/text dwell বা video playback threshold পূরণ করা viewing occasions। প্রস্তাব: image/text ৩ সেকেন্ড; video ৩ সেকেন্ড, ছোট clip পুরো দেখা। Story definition frame-level contract-এ নির্দিষ্ট হবে |
| Viewers | উপরোক্ত Views তৈরি করা distinct account; একই account বারবার দেখলে Views বাড়তে পারে, Viewers একবার |
| Legacy post counter | পুরোনো post-load counter আলাদা meaning-এ থাকবে। এটি Creator Views বা টাকা হিসেবে backfill করা যাবে না |
| Reactions | বর্তমানে active reactions, existing emoji registry অনুযায়ী total ও type breakdown। একই ব্যক্তির reaction বদলালে current total দ্বিগুণ নয় |
| Likes | Existing like reaction type-এর subset; all reactions-এর সঙ্গে আবার যোগ করে engagement বাড়ানো যাবে না |
| Comments | Actual published comments/replies; deleted/moderated state অনুযায়ী current count সংশোধিত; history-তে removal থাকবে |
| Shares | Server-confirmed share actions; client share dialog খুলেছে বলে successful external share দাবি নয়। Copy link, internal share, external share intent আলাদা |
| Saves | বর্তমান saved/bookmarked relationships; unsave-এ current count কমবে |
| Clicks | Content open, external link, profile, CTA ইত্যাদি পৃথক action। একই event retry double count নয়; কোথায় click হলো আলাদা breakdown |
| Engagement | নির্বাচিত scope-এ একবার গণনা করা valid reaction/comment/share/save/click contributions-এর sum। কোন click types অন্তর্ভুক্ত তা specification-এ frozen থাকবে |
| Engaged accounts | অন্তত একটি counted engagement করেছে এমন distinct account; total actions-এর সমান নয় |
| Total followers | এখনকার accepted followers; pending request বাদ |
| New followers | Range-এর মধ্যে প্রথম accepted follow activations; requested_at দিয়ে accepted follow-এর সময় নির্ধারণ নয় |
| Lost followers | Range-এর মধ্যে unfollow/relationship removal; কারণ জানা থাকলে supported category |
| Net follower change | New minus Lost; negative হওয়া বৈধ |
| Follows from this post | Content context বহন করে accepted follow হয়েছে—server attribution থাকলেই count; সব account follows কোনো একটি পোস্টে বসানো যাবে না |
| Follower/non-follower audience | View হওয়ার সময়ে viewer-এর accepted relationship অনুযায়ী breakdown। Views-এর ভাগ ও unique viewers-এর ভাগ আলাদা label; post থেকে gained follows নয় |
| Views from shares | Tracked share context থেকে মূল content-এ valid view; share button count নয় |
| Traffic source | Feed/Profile/Search/Explore/Share-link এবং Unknown; verified context যতটুকু আছে ততটুকুই; guess নয় |
| 3-second video views | Playback session-এর validated watch time threshold পূর্ণ করেছে; paused/hidden time নয় |
| Watch time | Valid watch segments-এর মোট সময়; retry, buffering ও overlap deduplicated |
| Average watch time | Defined playback sessions-এর validated watch seconds ÷ session count; denominator একই সব screen-এ |
| Completions/rate | Valid completion sessions ও সেই denominator-এর ratio; loop/retry-এ একই completion duplicate নয় |
| Retention/drop-off | Playback progress buckets-এ কত unique eligible sessions পৌঁছেছে; watch-time total থেকে কল্পিত curve বানানো নয় |
| Qualified Views | Income-eligible valid views; account verification badge নয়। Approval সময়, duration/visibility, supported content, self/test/bot checks, currency ও ২৪h limit প্রযোজ্য |
| Excluded Views | Completed candidate-view decision অনুযায়ী primary reason; প্রতি heartbeat-কে একটি rejected view বলা যাবে না |
| Rate per 1,000 | সংশ্লিষ্ট মাস/currency pool-এর আনুমানিক rate; স্থায়ী guaranteed rate নয় |
| Estimated earnings | Locked monthly budget × creator/post eligible share; pool denominator বাড়লে estimate কমতেও পারে |
| Finalized earnings | Closed-period verified allocation; পরে correction হলে linked adjustment, পুরোনো statement overwrite নয় |
| Wallet balance | Existing Wallet-এর current balance, সব বৈধ Wallet sources মিলিয়ে; শুধু creator income নয় |
| Credited creator earnings | Wallet ledger-এ সত্যিই জমা creator credits; estimated income নয় |
| Adjustments | Signed amount, currency, reason, period/post reference ও admin audit; duplicate key-এ দ্বিতীয় posting নয় |
| Growth/change | সমান দৈর্ঘ্যের previous period-এর সঙ্গে absolute ও percent change; previous=0 হলে misleading infinite percent নয় |
| Last updated | Server snapshot-এর সময়; client animation-এর সময় নয় |
| Data unavailable | রেকর্ড/coverage নেই অথবা content-এ metric প্রযোজ্য নয়; এটিকে ০ হিসেবে দেখানো যাবে না |

### Current totals বনাম period activity

Current reaction/comment/save/follower counters এখনকার state দেখাবে; ৭/১৪/৩০ দিন select করলে period activity হবে action timestamps থেকে। প্রতিটি metric-এ কোন scope active তা subtitle/filter-এ স্পষ্ট থাকবে।

Period engagement-এর প্রস্তাবিত rule: range-এর মধ্যে শুরু হওয়া, snapshot-এ valid থাকা semantic contributions গোনা হবে। Removal বা invalidation হলে original contribution reverse হবে; raw addition/removal history থাকবে। Reaction type-change একটি existing reaction-এর update, নতুন extra contribution নয়। পুরোনো post-এ এই সপ্তাহের comment এই সপ্তাহেই গুনতে হবে। Delete/unlike/unsave-এ কখন কোন original contribution বদলেছে—test-এ নির্দিষ্ট থাকবে।

Unique Reach/Viewers/Engaged accounts-এর ৩০ দিনের total দৈনিক unique count যোগ করে হবে না; পুরো range-এর distinct set গণনা করতে হবে।

## ৪. Real-time update-এর পরীক্ষাযোগ্য নিয়ম

লক্ষ্য immediate human-visible update; network/queue verification বাদ দিয়ে zero-delay promise নয়। নিচের সংখ্যাগুলো implementation target, এখনকার measured guarantee নয়।

| পরিবর্তন | Healthy foreground connection-এ লক্ষ্য |
| --- | --- |
| Reaction/comment/save/accepted follow-এর server commit | সাধারণত ১–৫ সেকেন্ডে affected screen-এ correct snapshot |
| View/watch qualification | View threshold পূরণ ও event processing-এর পর; end-to-end লক্ষ্য ৫–১৫ সেকেন্ড, image dwell পাঠাতে user scroll/leave লাগলে সেই সময়ও delay হিসেবে measure হবে |
| Monthly estimated earnings | Qualified pool পরিবর্তনের পর প্রায় ৫–১৫ সেকেন্ড; currency pool version অনুযায়ী invalidation |
| Browser focus/app resume/online recovery | সঙ্গে সঙ্গে fresh request; network পেলে কয়েক সেকেন্ডে catch-up |
| WebSocket unavailable | Visible active page-এ সর্বোচ্চ প্রায় ১৫ সেকেন্ড interval-এর HTTP fallback, API processing time অতিরিক্ত |
| Finalized income ও Wallet credit | Verified settlement commit হলে; চলতি মাসের estimate সঙ্গে সঙ্গে Wallet-এ credit নয় |

Implementation:

1. Server-side action transaction commit → durable event/outbox → idempotent projection/aggregate update → private creator update notification। Retry-safe effects; duplicate delivery সহ্য করবে।
2. Existing Reverb/Echo connection reuse। Creator owner ও অনুমোদিত admin ছাড়া subscription নয়; financial/audience payload অন্য account-এ যাবে না।
3. Push message dirty content IDs, metric version এবং pool version জানাবে; browser নিজের হাতে `+1` অনুমান না করে authoritative snapshot আনবে। Bursts debounce/coalesce হবে।
4. Home, Analytics, Content visible rows, open Post Insights, Community এবং Monetize একই metric version follow করবে। Summary refresh-এর পরে open modal stale থাকবে না।
5. Background tab/app-এ aggressive timer বন্ধ; focus/resume/network reconnect-এ reconciliation। Multiple tabs unnecessary duplicate polling কমাবে।
6. Abort/stale-response guard: user ৩০→৭→১৪ দিন বদলালে ধীর পুরোনো response নতুন result overwrite করবে না। Sort, pagination ও modal scroll preserved থাকবে।
7. Offline/stale/error-এ last verified values রেখে existing state pattern-এ delay/retry/last-updated দেখাবে; error-এ সব card শূন্য হবে না। Revoked approval/authorization-এ protected data আর fetch/display হবে না।
8. View/watch telemetry queue, API latency, projection lag ও render lag আলাদা measure হবে। WebSocket পৌঁছালেই data processed হয়েছে ধরে নেওয়া যাবে না।

## ৫. Page-by-page বসানোর জায়গা ও কাজ

### A. Profile menu, Apply ও Application status

Existing three-dot menu/ActionSheet/Dropdown entry বজায় থাকবে। Program on এবং threshold পূর্ণ হলে Apply, pending-এ application status, approved-এ Creator Dashboard। Threshold progress, submitted time, reviewer reason, next action এবং appeal eligibility existing components-এ দেখাবে। Open profile/application-এ status fresh হবে। Disabled program, suspended এবং currency mismatch-এর exact message থাকবে; bank verification নতুন earning gate হবে না।

### B. Home

Existing overview cards ও ৭/১৪/৩০ control থাকবে। Views, Viewers, period Engagement, New followers, Qualified Views এবং This month estimate। Followers card period follow activity বোঝালে label হবে New followers; total followers একই হিসাবের tooltip/detail-এ থাকবে। Requested redesign ছাড়া নতুন global navigation হবে না।

Account summary সব relevant content থেকে হবে; latest তিনটি preview বা latest ৩০ posts দিয়ে total নয়। Daily chart, equivalent previous-period comparison এবং last-updated status একই snapshot-এর। Latest content-এর Views/Engagement/Qualified Views/estimate সংশ্লিষ্ট Insights-এর সঙ্গে মিলবে।

### C. Analytics

Overview-এর একই definitions; deeper breakdown: impressions/reach/views/viewers, actions ও unique engagement, New/Lost/Net/Total followers, content-type split, traffic, audience split, qualified/excluded views এবং estimated/final earnings।

Date selection shared থাকবে; full-history/custom-date ও lifetime scope existing date-control pattern-এ extend হবে। Daily/hourly history, running totals, selected-point details এবং previous-period comparison থাকবে। একই chart style ও tokens reuse হবে। Sparse data-এ absent day zero হবে শুধু coverage থাকলে; tracking না থাকা সময়কে শূন্য দাবি নয়।

### D. Content Library

Image, text, video/Reels এবং live/expired Story একই supported library। Publication date ও activity date আলাদা filter meaning থাকবে; পুরোনো post-এর নতুন views হারাবে না। Most viewed/engaged sorting সব content type merge করার পরে consistent হবে। Stable cursor/pagination; archived Story পুনরায় duplicate হবে না।

প্রতি row: preview/type/caption/date, scope label, Views, Engagement, Qualified Views, estimated earnings; supported হলে final earnings status। Insights opens existing modal; Edit existing editor-এ। Processing/failed/deleted/restricted content-এর সত্য status; অন্য creator-এর content নয়।

### E. প্রতিটি Post Insights modal

উপরে preview, caption, publication time, visibility ও content status। তার নিচে একই metric card pattern।

- Reach, Impressions, Views, Viewers, Reactions/emoji breakdown, Comments, Shares, Saves, Clicks, Engagement, Engaged accounts।
- New follows attributed to this post; follower/non-follower Views এবং distinct audience আলাদা।
- Feed/Profile/Search/Explore/Share sources, views from tracked shares; original creator-ই earning owner।
- Qualified Views, excluded candidate views এবং translated reasons; fraud-detection private internals প্রকাশ নয়।
- Range/lifetime performance chart, post-age matched comparison যখন পর্যাপ্ত data আছে।
- Video watch/3s/completion/retention; image/text-এ video values ০ বানিয়ে নয়, metric প্রযোজ্য নয়।
- Current-month estimated earnings, past finalized period earnings, post-linked corrections ও history।
- Existing modal-এর ভেতর existing tabs/list/section ব্যবহার করে Performance history / Earnings history drill-down; নতুন dedicated page বাধ্যতামূলক নয়।
- Open থাকা অবস্থায় approved data refresh; close/back/focus/scroll বা editor flow ভাঙবে না।

### F. Video/Reels ও Story

Playback session ID, unique segment ID, elapsed wall time, visibility ও actual playing state validate হবে। Pause/resume/seek/loop/skip/buffering/background/short clip আলাদা tests। এক chunk drop হলে event log থেকে recover করা যাবে; repeated chunk দ্বিগুণ watch নয়।

Story-তে frame-level reach/viewers/qualified views, replies/reactions এবং supported navigation actions। Expired snapshot-এ public-facing প্রয়োজনীয় metadata ও aggregate history থাকবে; retention policy ছাড়া media indefinite রাখা নয়। ৭/১৪/৩০ filter সব endpoint-এ একইভাবে apply হবে। Historical data নেই এমন replies/reactions Unknown/unavailable, hardcoded ০ নয়।

### G. Community

Recent comments ও accepted follower events time-order/pagination-সহ refresh। Comment reply মূল post/editor flow-তে; comment deleted বা access denied হলে existing not-found state। Per-post follows attribution থেকে profile/source link; follower ব্যক্তিগত data audience analytics-এ অপ্রয়োজনীয়ভাবে প্রকাশ নয়।

### H. Monetize ও existing Wallet

Existing cards: Qualified Views, This month estimate, Wallet balance, Settled earnings। Scope/currency স্পষ্ট; selected-period Qualified Views-এর পাশে monthly estimate দেখালে monthly subtitle থাকবে।

একই section-এর existing list/table pattern-এ:

- Month, locked budget/rate, creator/post qualified share, estimated/final status।
- Per-post earning statement; daily changes and reasons।
- Settlement date, amount, Wallet transaction reference; reversal/adjustment entry আলাদা।
- Excluded candidate-view history, appeal submit, status, admin response ও decision history।
- Open Wallet এবং existing Withdraw; নতুন payout checkout বা দ্বিতীয় balance নয়।

### I. Admin

বর্তমান panel-এর settings/forms/tables ব্যবহার। Threshold, enabled, budget/currency, applications, approve/reject/suspend-এর সঙ্গে effective time, reviewer এবং immutable audit। Monthly budget যখন lock হয় তখন UI সঠিক মাস বলবে; currency pool বদল blocked হলে কারণ দেখাবে।

Traffic evidence list paginated/filterable; repeat/self/test/unknown data স্পষ্ট। Single duplicate দেখেই automatic fraud verdict বা debit নয়। Appeal→review→optional adjustment-এর linkage; adjustment save+Wallet posting একই transaction/idempotency guard। Creator নিজের বা অন্যের adjustment দিতে পারবে না।

Queue lag, failed ingestion, reconciliation mismatch এবং settlement status admin diagnostics-এ; retry দিলে duplicate earning নয়।

## ৬. Full history-এর data model ও অর্থ

“Full history” হবে recorded এবং retain করা period-এর সম্পূর্ণ সত্য history; আগে না-রাখা detail বানিয়ে দেখানো নয়। Row-level event logs এবং queryable summaries আলাদা থাকবে।

### Event history

Stable event ID/idempotency key; creator/content type+ID; authorized internal actor ID; server receipt time, actual occurrence/decision time, validated session; surface/source; action/value; original event reference; rule/metric version; exclusion/invalidation reason। Mutation events successful server transaction থেকে, client-invented like/comment/follow থেকে নয়।

Current totals plus signed/linked changes: reaction add/change/remove, comment create/delete, save/unsave, accepted follow/unfollow, valid share/click/view এবং qualification decisions। Increments-এর পাশাপাশি decreases/invalidations-ও history-তে থাকবে। Public history aggregate; viewers-এর identifiable financial behavior প্রকাশ নয়।

### Earnings history

Period/currency, locked budget version, eligible numerator/denominator, calculation time, estimated snapshot/version, finalized cents, content allocation, settlement batch, linked Wallet ledger ID, adjustment reason/status। Moving estimate-এর প্রতিটি screen animation monetary transaction নয়; meaningful periodic snapshots এবং verified allocation changes সংরক্ষণ হবে।

মাস বন্ধ হলে creator total এবং post allocations integer minor units-এ deterministic rounding দিয়ে reconcile হবে। Sum(post finalized amounts)=creator finalized amount; sum(creator allocations) budget-এর মধ্যে। একই creator total Wallet-এ একবার credit—প্রতি post-এর detail দেখাতে আবার extra credits নয়। Sub-cent eligible entitlement calculation-এ থাকবে; display currency precision-এ rounded।

### Attribution ও সময়

- View sources validated route/context থেকে; unsupported source Unknown। Source link token authentic attribution context, qualified-view proof নয়।
- Proposed post-follow rule: post-এর Follow action-এর server context প্রথমে; profile-এ click করে follow হলে সর্বশেষ validated matching post referral, প্রস্তাবিত সর্বোচ্চ ২৪h window। এক accepted follow এক post-এ; direct/expired/unknown source unattributed। এই policy metric version-এ frozen হবে।
- Relationship status audience event-এর সময়ে snapshot; আজ follow বদলাল বলে আগের follower share পাল্টাবে না। যেখানে historical snapshot নেই Current relationship basis/Unavailable বলা হবে।
- New writes-এর timestamp convention এবং reporting timezone এক contract-এ; MySQL/PHP mismatch আগে resolve/verify। Existing stored timestamps conversion করার আগে provenance audit, backup ও dry-run; global timezone blind change নয়। Range start inclusive/end exclusive, period close boundary এবং late-arrival policy tested হবে।
- Qualification-এর জন্য authenticated identity, server evidence, visibility/playing duration bounds, idempotency, self/test/bot exclusions, content eligibility ও approval intervals। শুধু client-এর `visible_ms` claim যথেষ্ট নয়।

### Coverage ও retention

প্রতি metric/content/surface-এর tracking start, coverage ও last processed watermark থাকবে। Legacy lifetime counters যা নির্ভরযোগ্য তাই আলাদা নামে দেখানো যাবে; missing daily/unique/watch/earnings history backfill নয়। Recoverable canonical events versioned replay করে নতুন projection; already-credited Wallet entries replay হবে না। Audit/statement history retention ও access policy migration-এ নির্দিষ্ট; data export existing secure download pattern-এ।

## ৭. Implementation architecture ও load control

Existing events/ingests, platform events, qualified views, story snapshots এবং Wallet ledger reuse। প্রয়োজন হলে authoritative interaction changes, period/post finalized allocations, per-day aggregates, attribution context, coverage ও outbox/version records যোগ হবে; existing table নাম/retention আগে inventory করা হবে।

Dashboard preview query paginated হতে পারে; account totals সেই pagination-এর বাইরে। Large tables-এর indexes, grouped queries ও queued summaries দিয়ে N+1/full scan কমবে। Raw facts থেকে reproducible rebuilding; distinct counts exact identity set থেকে, daily unique sums নয়।

Currency-pool event প্রতি creator-কে তাৎক্ষণিক full query fanout করবে না; pool version cache, debounce ও active subscriptions-এ refresh। API snapshot includes scope, server time, watermark, calculation version and data availability। Client sorting/filter changes query key-তে থাকবে।

প্রথমে shadow comparison: নতুন projection-এর post/day/account totals authoritative events-এর সঙ্গে তুলনা। Mismatch থাকলে UI feature switch নয়। Replay checkpoints এবং database backup থাকবে; schema MySQL 64-character identifier limit, interrupted DDL recovery ও rollback compatibility পরীক্ষা হবে।

## ৮. কাজের ক্রম ও প্রতিটি ধাপের exit criteria

| ধাপ | deliverable | পাস করার প্রমাণ |
| --- | --- | --- |
| ১. Contracts ও coverage | Labels, scope, attribution, clock/period rules; existing event inventory | Specification-to-field mapping; historical unknown আলাদা; audit findings reproducible |
| ২. Critical correctness | Video watch projection, all-content totals, period engagement, accepted/unfollow history | বর্তমান তিনটি failing reproduction green; >৩০ posts এবং old-post-new-activity cases correct |
| ৩. Complete measurements | Clicks, unique engagement, post follows, sources, Story period/history, unknown demographics | Server mutations→events→API integration tests; retry ও inverse actions correct |
| ৪. Real-time delivery | Private notifications, authoritative refresh, ১৫s fallback, resume/reconnect | Two-session/browser E2E-তে manual reload ছাড়াই Home/row/modal updates; lag target measured |
| ৫. History ও charts | Daily/lifetime/per-post activity, growth, retention, stable pagination | Range sums/unique sets/reference events reconcile; unsupported data unavailable |
| ৬. Earnings statements | Estimate versions, final post allocation, appeals/adjustments linkage | Post totals=creator total; duplicate settlement/adjustment-এ one Wallet effect |
| ৭. Design/localization | Existing tokens/components-এ সব fields/states | Approved baseline screenshot compare, all installed locale coverage, WebView checks |
| ৮. Release | Full CI, shadow data compare, bounded rollout, runtime checks | Correctness+browser+MySQL+privacy+load checks green; live release SHA ও evidence recorded |

একটি ধাপের broken test লুকিয়ে পরের ধাপ complete বলা যাবে না। Real-time animation যোগ করার আগে source-এর ভুল হিসাব ঠিক হবে। এই document লেখা approval workflow নয়; পরে implementation request এলে এই ক্রমে কাজ করা যাবে।

## ৯. আবশ্যিক tests

### Numeric correctness

- Repeated same event, concurrent delivery, out-of-order completion ও retry: এক semantic contribution। Replay ও retry একই monetary effect পুনরায় তৈরি করবে না।
- একই viewer ১০ বার valid view করলে Views=১০, Viewers=১; unique reach threshold অনুযায়ী ১; qualified ২৪h rule অনুযায়ী সীমিত। একই viewer-এর পৃথক post/session আলাদা।
- ২.৪s image dwell→Views ০; ৩s→Views ১; approval আগে, own/test/fraud-invalid views→income নয়। Duplicate excluded reason view-level decision-এ deduplicated।
- Video ২+৫+৫s actual segments→১২s validated watch; pause/buffer/hidden time বাদ; completion/loop/seek duplicate নয়। Client duration spoof qualification বাড়াবে না।
- ৩১+ posts ও paginated stories account totals-এ বাদ নয়। ৪৫ দিনের পুরোনো post-এ আজ comment/view হলে আজকের range-এ আসবে।
- Like→love→remove; comment→delete/moderate; save→unsave; requested follow→accepted→unfollow; action history ও current/period counters contract অনুযায়ী।
- ৭/১৪/৩০, custom/lifetime, midnight/month close, late event, timezone boundaries; daily chart totals ও full-range distinct আলাদা করে মিলবে।
- Mixed content Most viewed/engaged sorting, stable load-more, archived Story duplicate/omission নেই।
- Age missing→Unknown; no-data বনাম ০; source Unknown এবং no attributed follow সঠিক।

### Earnings correctness

- Test budget ১০০০ minor units ও eligible shares ১:৩ হলে creator amounts ২৫০/৭৫০; post allocations যোগফলও একই। Zero-view period credit নয়।
- Sub-cent entitlement, ১-view creator, multiple currencies, current estimate pool growth, invalidation ও rounding remainder।
- Budget lock, approval/suspension interval, currency mismatch, concurrent settlement/retry, Wallet transaction rollback এবং adjustment idempotency conflict।
- Finalize→Wallet ledger reference→statement মিলবে; estimate change-এ Wallet balance বদলাবে না। Manual payout বা real balance নিয়ে synthetic income test নয়।

### Real-time/browser tests

- Creator tab খোলা; অন্য session actual reaction/comment/follow/view action করবে; manual refresh ছাড়া affected cards/list/Insights/chart update।
- Duplicate/delayed push→counter দ্বিগুণ নয়; WebSocket off→HTTP fallback; API offline→stale indicator; online/resume→catch-up।
- Rapid date/tab/filter switch, multiple pages/modals, lost authorization, back navigation, multiple tabs, low network ও app background। Listener/timer leak বা polling storm নয়।
- Creator শুধু নিজের data; admin authorized review; guessed content IDs/channel subscriptions থেকে access denied।

### Design এবং release QA

320/360/390/430/1024/1280/1440px × light/dark। Existing baseline fonts/icons/card radius/colors অপরিবর্তিত। Loading/empty/error/offline/stale/no-permission/processing/long-caption/large-number states। Modal viewport/scroll/back/close এবং fixed bottom navigation overlap নেই।

Android actual installed WebView এবং iOS WKWebView-এ app resume, network recovery ও Creator flow; runner/device না থাকলে limitation লিখে pending রাখা। Browser mobile emulation native-device pass নয়।

PHP/JS feature suites, MySQL migration/retry + concurrent accounting, production build/manifest/compat CSS, browser E2E, screenshot evidence এবং bounded load query/queue checks। Deploy-এর পর public/origin HTTP, authenticated owned API, queue worker, scheduled settlement, event lag, failed jobs এবং fresh metrics sample reconcile। Synthetic accounts/tokens পরিষ্কার; credentials Git/log-এ নয়।

## ১০. গ্রহণযোগ্যতার শেষ শর্ত

- UI-এর প্রতিটি label definition/source/time range/test-এর সঙ্গে mapped; unsupported fields fabricated ০ নয়।
- Account/post/day/window totals এবং earnings ledger reconcile; unique metrics দৈনিক যোগ নয়।
- Healthy real-time latency target measured; degraded অবস্থায় honest freshness indicator। Open Post Insights ও সব visible page একইভাবে update।
- Activity ও money history সংরক্ষিত, authorized, paginated এবং explainable; decreases/corrections invisible overwrite নয়।
- Global design, existing Wallet/Withdraw এবং manual payout অপরিবর্তিত।
- Full checks green এবং real runtime evidence আছে; কোনো জানা failing audit regression বা untested native flow-কে complete বলা হয়নি।

## Code references

- `resources/js/spa/kernel/vue/components/creator/CreatorOverview.vue`: shared Creator screens, modal, metric labels, current load/watch behavior।
- `app/Http/Controllers/Api/User/Creator/CreatorDashboardController.php`: dashboard/content/post/story responses, eligibility guards।
- `app/Services/Creator/CreatorPostAnalyticsService.php`: views/reach/audience/video/traffic/demographics aggregates।
- `app/Services/Events/EventIngestionService.php`: canonical processing, legacy telemetry projection এবং watch-event bug।
- `app/Services/Creator/CreatorMonetizationService.php`: qualification, exclusion decisions, budget/settlement।
- `app/Services/Relations/FollowService.php`: request/accept/unfollow state changes এবং counter updates।
- `app/Services/Wallet/WalletPostingService.php`: existing ledger transaction/idempotency boundary।
- `routes/channels.php`, `config/reverb.php`: existing private broadcast infrastructure।
- `tests/Feature/CreatorMonetizationTest.php`, `tests/Feature/CreatorReviewMigrationTest.php`, `tests/browser/creator-ui.mjs`, `tests/vue/creator-profile-menu.test.js`: existing coverage extend হবে।
- `.local/creator-analytics-audit/`: live read-only audit, isolated bug reproductions ও browser update evidence।

## Appendix: বর্তমান Creator label inventory — word-by-word implementation checklist

নিচের প্রতিটি key বর্তমান translation catalog থেকে নেওয়া। Title/button text static থাকবে; তার condition, value ও result fresh হবে। নতুন labels (Total/New/Lost/Net followers, Impressions, Clicks, Engaged accounts, history, updated/stale/unavailable) একই translation system-এ যোগ হবে। Server raw reason codes human-readable localized label-এ map হবে।

| Translation key | বর্তমান English label | plan অনুযায়ী দায়িত্ব |
| --- | --- | --- |
| `creator.dashboard_title` | Creator Dashboard | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.monetization` | Creator monetization | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.home` | Home | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.analytics` | Analytics | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.content` | Content | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.community` | Community | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.monetize` | Monetize | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.overview` | Overview | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.views` | Views | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.viewers` | Viewers | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.reach` | Reach | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.engagement` | Engagement | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.followers` | Followers | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.qualified_views` | Qualified Views | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.estimated_earnings` | Estimated earnings | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.this_month_estimate` | This month estimate | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.wallet_balance` | Wallet balance | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.settled_earnings` | Settled earnings | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.loading` | Loading creator dashboard… | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.loading_content` | Loading content… | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.dashboard_load_failed` | Creator dashboard data could not be loaded. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.content_load_failed` | Content library could not be loaded. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.insights_load_failed` | Post insights could not be loaded. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.application_failed` | Your application could not be submitted. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.status_load_failed` | Creator information could not be loaded. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.no_view_data` | No view data for this period. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.no_content` | No content is available for this filter. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.content_empty` | Your published content will appear here. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.community_empty` | New comments and followers will appear here. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.new_followers` | New followers | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.a_viewer` | A viewer | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.on_post` | On :post | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.post_video` | Post / video | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.create_story` | Create story | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.type` | Type | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.all_content` | All content | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.images` | Images | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.videos` | Videos | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.text` | Text | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.stories` | Stories | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.sort` | Sort | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.newest` | Newest | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.most_viewed` | Most viewed | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.most_engaged` | Most engaged | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.load_more` | Load more | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.insights` | Insights | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.post_insights` | Post insights | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.close` | Close | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.shares` | Shares | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.comments` | Comments | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.saves` | Saves | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.traffic` | Traffic | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.reactions` | Reactions | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.no_reactions` | No reactions yet | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.qualified_view_note` | Qualified views exclude short, repeated, self and test traffic. Earnings are estimated until month end. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.pending_review` | Your application is waiting for admin review. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.rejected` | Your application was declined. You can apply again. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.program_closed` | Creator monetization is currently closed. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.reach_requirement` | Reach the follower requirement to apply for monetization. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.apply` | Apply for Monetization | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.submitting` | Submitting… | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.earnings_paused` | Creator earnings are currently paused by admin. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.wallet_currency_required` | Earnings require a :budget Wallet. Your Wallet uses :wallet. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.open_wallet` | Open ZulorsPay Wallet | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.withdraw` | Withdraw | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.application` | Monetization application | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.dashboard_entry` | Creator Dashboard | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.views_chart` | Daily views chart | Static title/section/navigation label; সংশ্লিষ্ট panel ও data state automatic refresh |
| `creator.days` | days | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.followers_audience` | Followers | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.non_followers_audience` | Non-followers | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.three_second_views` | 3-second views | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.average_watch_time` | Average watch time | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.completions` | Completions | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.completion_rate` | Completion rate | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.demographics` | Audience demographics | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.excluded_views` | Excluded views | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
| `creator.appeal_title` | Appeal an earning decision | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.appeal_reason` | Explain why this view or earning should be reviewed. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.submit_appeal` | Submit appeal | Existing control/style; current eligibility/filter/action state; double submit/stale response guard |
| `creator.appeal_submitted` | Your appeal was submitted for review. | সত্য loading/error/availability/approval/data state; translated message, stale data লুকিয়ে fabricated ০ নয় |
| `creator.share_sources` | Share sources | উপরের metric contract অনুযায়ী scope, source ও live value; applicable না হলে unavailable |
