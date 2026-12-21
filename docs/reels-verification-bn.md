# Zulors Reels বাস্তবায়ন ও যাচাই

লাইভ অডিটের ৪৪টি সমস্যা এবং পরবর্তী responsive অডিটের ১১টি সমস্যা এই নথিতে অনুসরণ করা হয়েছে। পরিবর্তিত build-এর যাচাই local fixture ও বাস্তব Samsung SC-51C-এ হয়েছে। Production rollout, HLS backfill এবং production SLO যাচাই পরবর্তী release কাজ।

| # | কাজ ও যাচাই |
|---|---|
| ১ | Legacy ও compact feed ধারাবাহিক session ব্যবহার করে। ১০,০০৫ distinct Reel-এর test পাস। |
| ২ | Eligible candidate scan শেষ হলে feed সম্পূর্ণ হয়। ৯,৯৯০টি ভিডিও pagination-এর পর শেষ ১৫টির সঠিক status পরীক্ষা হয়েছে। |
| ৩ | Viewer-scoped history ও session deduplication। ৯,৯৯০ ID দিয়ে recover করে পাওয়া ১৫টি Reel আগের batch-এর বাইরে ছিল। |
| ৪ | Feed update ও swipe চলার সময় Reel ID দিয়ে অবস্থান ধরে রাখা। Delayed first page এবং বাস্তব Android swipe পরীক্ষা হয়েছে। |
| ৫ | মোবাইলে এক gesture-এ এক slide। বাস্তব Android Chrome ও WebView-তে সামনে ও পেছনে যাচাই হয়েছে। |
| ৬ | Route ও viewer অনুযায়ী Reel checkpoint এবং media position সংরক্ষণ। Reload-এ একই Reel যাচাই হয়েছে। |
| ৭ | পরের Reel-এর preparation আগে শুরু হয়। Active playback প্রস্তুত হলে media download চলে। |
| ৮ | Swipe-এ প্রস্তুত player reuse এবং তিনটি সংলগ্ন player-এর সীমা। Chrome mobile profile-এ ১০০টি পরপর swipe, ১০১টি distinct Reel, backward swipe ও reload পাস। Samsung Chrome ও WebView-তে সামনে-পেছনে swipe পরীক্ষা হয়েছে। দীর্ঘ session-এর frame-time benchmark বাকি। |
| ৯ | Checkpoint থেকে reload, browser navigation type অনির্ভরযোগ্য হলে একই tab-এর route state ব্যবহার। ৪০০ Kbps cached fixture-এ Chrome ও WebView reload পাস, যথাক্রমে ৫.৬৭ ও ৭.৬১ সেকেন্ড। Production p95 যাচাই বাকি। |
| ১০ | নতুন client legacy mode-এও bounded candidate query ব্যবহার করে। Production API p95 বাকি। |
| ১১ | HLS v7-এ 180p থেকে source-supported ladder। Local FFmpeg encode ও segment keyframe test পাস। |
| ১২ | Legacy R2 media backfill-এ অন্তর্ভুক্ত। Production batch ও coverage গণনা বাকি। |
| ১৩ | HLS ও playable MP4 fallback অক্ষুণ্ণ রেখে 180p low-bitrate rendition যোগ হয়েছে। ৩৫১ MB production asset-এর যাচাই বাকি। |
| ১৪ | Legacy reconciliation, dry run এবং পুরোনো playlist রেখে rebuild। Local test পাস। |
| ১৫ | Horizon-এর configured normal queue-এর সঙ্গে দুই পুরোনো queue alias যুক্ত। Live worker restart ও queue drain বাকি। |
| ১৬ | Terminal failure-এর জন্য scoped recovery command এবং dry run। লাইভের ২৮টি মোট failed job-এর মধ্যে ConvertAndCompressPostVideo ৫টি, ProcessPublicationItem ৩টি এবং অন্যান্য job রয়েছে। বর্তমান database-এ GeneratePostVideoHls class-এর failed job পাওয়া যায়নি। |
| ১৭ | তিনটি Reels rollout flag একই cohort bucket ব্যবহার করে। Cohort parity test পাস। |
| ১৮ | Active Reel প্রস্তুত হওয়ার আগেই next manifest preparation। Throttled Android HLS playback যাচাই হয়েছে। |
| ১৯ | Active playback প্রস্তুত হলে slow profile-এ সীমিত warmup। Offline ও Data Saver-এ prefetch বন্ধ। |
| ২০ | Network অনুযায়ী startup buffer, প্রথম HLS range-এর ছোট timestamp offset, manifest loading এবং WebKit-এর buffered metadata-তে play request সংশোধন। |
| ২১ | প্রথম timeout quality adjust করে। আলাদা recovery deadline ও fatal error-এ fallback। |
| ২২ | আগের, বর্তমান ও পরের player-এর মধ্যে loaded source ধরে রাখা। Android-এ reverse swipe পরীক্ষা হয়েছে। |
| ২৩ | সাধারণ সংযোগে ছোট MP4-এর bounded preload। Large source-এর জন্য metadata preload এবং adaptive HLS। |
| ২৪ | Active ও adjacent media fetch player-এর মাধ্যমে হয়। Service worker speculative request-এর in-flight result পুনর্ব্যবহার করে। |
| ২৫ | Feed lookahead swipe interval ও page response time অনুযায়ী বদলায়। Slow এবং delayed response পরীক্ষা হয়েছে। |
| ২৬ | Mobile touch, desktop wheel ও keyboard navigation-এর index update স্থির। Browser ও device regression পাস। |
| ২৭ | DOM virtualization ও IndexedDB-তে দূরের card archive। ১৮০-card browser পরীক্ষায় archive ও restore যাচাই। |
| ২৮ | Watch ও feedback signal অনুযায়ী এখনো পাঠানো হয়নি এমন tail batch পুনরায় rank হয়। |
| ২৯ | Server recently-seen ও viewer history-তে সর্বোচ্চ ১০,০০০ ID। দীর্ঘ feed-এ duplicate test পাস। |
| ৩০ | JSON resume endpoint বড় history নেয়। ৯,৯৯০ ID recovery test পাস। |
| ৩১ | কেবল এগোনো media time watch time হিসেবে গণনা। Pause, stall, seek ও visibility test পাস। |
| ৩২ | Playback session-এ play ও completion একবার গণনা হয়। Natural loop হলে event পাঠানো হয়। Telemetry regression পাস। |
| ৩৩ | সাত দিনের playback metrics database-এ aggregate হয়। PHP-তে পুরো event history আনার প্রয়োজন কমেছে। |
| ৩৪ | পরিচিত duration-এর জন্য ১৮০ সেকেন্ডের recommendation limit। দীর্ঘ ভিডিও direct link দিয়ে চালু রাখার test পাস। |
| ৩৫ | সব organic video original aspect ratio-তে contain। ৩২০ px থেকে desktop ও tablet profile এবং landscape screen পরীক্ষা হয়েছে। |
| ৩৬ | Mobile header fade দিয়ে hide হয়। Android layout পরীক্ষা হয়েছে। বাস্তব iPhone safe-area যাচাই বাকি। |
| ৩৭ | Mute preference এবং user-gesture play recovery। Browser handoff ও blocked-play fallback পরীক্ষা হয়েছে। iPhone audio যাচাই বাকি। |
| ৩৮ | Offscreen blur সরানো এবং player mount সীমিত। Low-memory device GPU frame-time profile বাকি। |
| ৩৯ | Unknown network-এ conservative start ও HLS throughput reuse। iPhone native HLS যাচাই বাকি। |
| ৪০ | FFmpeg thread budget ও overlapping encode guard। Production memory ও swap under load যাচাই বাকি। |
| ৪১ | Production Reels snapshot-এর জন্য Redis store। Local cursor integration পাস। Multi-worker production Redis যাচাই বাকি। |
| ৪২ | Browser family, cohort এবং 180p সহ metrics। Production sampling coverage ও SLO dashboard যাচাই বাকি। |
| ৪৩ | Compact page-এ ৬ এবং ১২টি Reel ও playback metadata projection। Local API contract test পাস। Live payload bytes যাচাই বাকি। |
| ৪৪ | ১০,০০৫-ভিডিও pagination, duplicate এবং resume test পাস। Local concurrent feed-এর ফলাফল নিচে আছে। Concurrent production-scale throughput যাচাই বাকি। |

## পরীক্ষার প্রমাণ

- Web production build এবং আলাদা Android QA APK build পাস।
- ৩৩৭টি Node test এবং নির্বাচিত PHP suite-এ ১১৪টি test ও ২,২০৩টি assertion পাস। Media lookup index যোগ করার পর PHP suite ১ মিনিট ৩৭ সেকেন্ডে সম্পন্ন হয়েছে।
- TimelineDataIntegrity, PublicationFinalizer, PublicationRecovery ও AdBuilderWorkflow-এর ১৬৪টি case-এর অতিরিক্ত suite local synchronous queue দিয়ে চালিয়েছি। ১৬৩টি test ও ১,৩৭০ assertion পাস। FFmpeg/FFprobe path দেওয়ার পর বাকি creative video probe test আলাদাভাবে ১২টি assertion-সহ পাস। বাস্তব Redis cache-এর concurrent পরীক্ষা পৃথকভাবে হয়েছে।
- Browser regression-এ Home handoff, captions, delayed page, retry, ৩২০ px layout, keyboard navigation, একই Reel-এ reload এবং archived card restore।
- Samsung SC-51C-এ Chrome 159 এবং Zulors QA WebView 160। পরীক্ষায় প্রতিটি স্বীকৃত swipe-এ এক Reel পরিবর্তন ও সর্বোচ্চ তিনটি mounted video দেখা গেছে। Chrome-এ ৮০০ Kbps-এ সাতটি swipe ও reload পাস করেছে। Cache-disabled QA WebView-তে ৪০০ Kbps-এ সাতটি swipe পাস হলেও reload timeout হয়েছিল। এরপর production-এর cache mode অনুসরণ করে আলাদা QA APK rebuild ও install করা হয়েছে। Versioned asset cache ও gzip-সহ local fixture-এ ৪০০ Kbps, ৪০০ ms latency-তে Chrome-এর সাতটি swipe ৫০৯–১,৬২৫ ms এবং WebView-এর সাতটি swipe ৩৫৯–২,৩৫২ ms-এ ready হয়েছে। একই Reel-এ reload যথাক্রমে ৫,৬৬৭ ও ৭,৬১০ ms-এ পাস করেছে। এগুলো সীমিত fixture-এর মাপ, production SLO যাচাইয়ের জন্য পৃথক load test প্রয়োজন।
- macOS 12-এর জন্য Playwright 1.48.2-এর WebKit 18.0 দিয়ে iPhone 13 profile এবং Firefox 131-এ HLS entry, next Reel ও reload পাস। বাস্তব iPhone, tablet এবং Safari Remote Automation-এ যাচাই বাকি।

## Android এবং production release

QA APK-এর package `com.zulors.reelsqa` ও local URL Android preview build-এ ব্যবহার করা হয়েছে। `APP_MODE=production`-এর default package `com.zulors.app`, URL `https://zulors.com/` এবং WebView cache mode সাধারণ। Reels-এর server এবং web bundle release বিদ্যমান production WebView-তেও পৌঁছায়। Native code পরিবর্তিত হলে আলাদা signed app release প্রয়োজন হয়।

Production 1.0.26 (versionCode 1797846583) signed AAB ও APK existing release signing configuration দিয়ে build হয়েছে। Release unit tests এবং Gradle build পাস। APK-এর package `com.zulors.app`। QA APK-তে আলাদা package ও loopback test URL ব্যবহার করে বাস্তব device পরীক্ষা হয়েছে। Signed production artifact Play Console-এ upload করা হয়নি।

Production acceptance-এর ধাপগুলো [Reels rollout](reels-rollout.md) ও [HLS processing](reels-hls-processing.md)-এ রয়েছে।

## Responsive অডিটের ১১টি সংশোধন

| # | সংশোধন ও local acceptance |
|---|---|
| ১ | Mobile landscape-এ portrait video পুরো দৃশ্যমান, active Reel ও playback ধরে rotation। |
| ২ | Tablet portrait profile-এ portrait video পুরো দৃশ্যমান। |
| ৩ | সংকীর্ণ screen-এ Follow, Mute ও CC-এর জন্য পৃথক অবস্থান ও touch target। |
| ৪ | বড় reaction ও engagement count compact notation-এ। Action button screen-এর মধ্যে। |
| ৫ | Reels route-এর সময় device-switcher overlay লুকানো। Resize-এ একই Reel সক্রিয়। |
| ৬ | Safe-area top, left, right ও bottom অনুযায়ী controls সাজানো। Simulated notch ও বাস্তব Samsung insets পরীক্ষা হয়েছে। বাস্তব iPhone যাচাই বাকি। |
| ৭ | ১০০–২০০% simulated text size-এ control hit-test পাস। |
| ৮ | Mobile caption-এর জন্য scrollable action sheet। Compact comment editor ও keyboard-height resize পরীক্ষা হয়েছে। |
| ৯ | Android Reels-এ white status icon, contrast ও route-aware rotation। Samsung-এ landscape থেকে portrait-এ ফিরে 1x viewport scale এবং পুরো stage যাচাই হয়েছে। Home-এ portrait orientation ফিরে আসে। |
| ১০ | Landscape video portrait screen-এ aspect ratio অপরিবর্তিত। ১৬:৯ video-র সম্পূর্ণ frame দেখালে ৯:১৬ viewport-এ স্বাভাবিকভাবেই letterbox থাকবে। |
| ১১ | Desktop stage ও actions viewport height-এর মধ্যে থাকে। ছোট desktop viewport-এ scroll ও keyboard navigation পরীক্ষা হয়েছে। |

Chrome mobile, Chrome desktop, WebKit iPhone profile ও Firefox-এ মোট ১০৮টি aspect-ratio/viewport case (প্রতিটিতে ২৭টি) চালানো হয়েছে। ভিডিও decode, object-fit, দৃশ্যমান controls-এর hit-test, overlap, horizontal overflow ও device-switcher পরীক্ষা করা হয়েছে।

## Slow network ও concurrent feed যাচাই

- ৪০০ Kbps এবং ৪০০ ms latency-তে একই cached Reel reload-এর Chrome trace-এ ৬.৫৭ সেকেন্ড থেকে ৫.৭৩ সেকেন্ড হয়েছে। Reels direct route-এর HTML bootstrap-এ ১০৩ KB logo download সরানো হয়েছে। Dynamic HTML ও API gzip-সহ production-সদৃশ fixture-এ reload ২.৩৮ সেকেন্ড। Live signed-in document compression ও p95 আলাদাভাবে মাপতে হবে।
- একই compressed fixture-এ বাস্তব Samsung WebView-এর ৪০০ Kbps ও ৮০০ Kbps runs-এ সাতটি করে সামনে-পেছনে swipe এবং reload পাস। Reload যথাক্রমে ২,০০১ ও ১,৫২২ ms। ৪০০ Kbps-এর প্রথম swipe ২,৪৩১ ms এবং পরেরগুলো ৬৬২–৯১২ ms। ৮০০ Kbps-এ সাতটি swipe ৪৬০–৫৮৩ ms। বাস্তব Samsung Chrome-এর ৪০০ ও ৮০০ Kbps reload যথাক্রমে ১,৬৭২ ও ১,৩৩২ ms। Android Chrome ও WebView-তে unmute করার পর পরবর্তী Reel unmuted অবস্থায় audio data decode করেছে।
- `media_reels_lookup_index` migration media owner/type/status lookup দ্রুত করে। ১০,০০৫-video fixture-তে ৩৩৩টি legacy page ও JSON resume দিয়ে সব Reel একবার করে পাওয়া গেছে।
- আটজন simulated viewer, আটটি PHP development worker, ৮০টি compact API request। প্রত্যেক viewer ১১৪টি unique Reel পেয়েছেন। HTTP p50 ২৬০ ms, p95 ৫৯৬ ms, max ৮০৮ ms, controller Server-Timing p95 ২৭.৮৩ ms। গড় uncompressed payload প্রায় ২৬ KB। ৪-worker run-এ HTTP p95 ৮৬৫ ms। Production ৪০০ ms HTTP p95 target এখনো যাচাই বাকি।
- Isolated Redis 7.2.5 ও আটটি PHP worker-এ একই concurrent feed পরীক্ষা, প্রতিটি viewer-এর cursor replay-সহ পাস। আটটি viewer snapshot, ২৩২টি Redis cache hit, ১৬টি miss ও ০ eviction পাওয়া গেছে। PHP OPcache CLI-সহ run-এ HTTP p50 ২১১.৫ ms, p95 ৩৯৭ ms, controller p95 ১৬.৬৯ ms। OPcache ছাড়া HTTP p95 ৮৭০ ms। Live PHP-FPM/Redis/DB ও peak traffic-এ ৪০০ ms target পুনরায় যাচাই করতে হবে।

## Production read-only অবস্থা (২১ ডিসেম্বর ২০২৬)

| মেট্রিক | পর্যবেক্ষণ |
|---|---|
| `media` video row | ১,৪৫৯ |
| HLS ready / HLS URL missing | ১১৫ / ১,৩৪৪ |
| Post video row / HLS missing | ১,৪৩৯ / ১,৩২৪ (সব ১,৩২৪ processed final R2 disk-এ) |
| Failed jobs | মোট ২৮, ConvertAndCompressPostVideo ৫, GeneratePostVideoHls ০ |
| Redis media queues | `media-video-normal` ৬, পরীক্ষিত অন্যান্য media queue ০ |
| Media indexes | কেবল PRIMARY |
| Host RAM / swap | ৭,৯৪১ MiB RAM, available ২,৬২৪ MiB; ২,০৪৭ MiB swap পূর্ণ |
| Redis instance | used memory ৩.৩৬ MiB, evicted keys ০; Reels-specific hit rate যাচাই বাকি |

Live release-এর জন্য index migration, versioned asset rollout, staged feature enablement, HLS recovery, peak-traffic ও actual-device acceptance এখনও প্রয়োজন। বাস্তব iPhone, iPad ও low-memory Android test-এর প্রমাণ পাওয়া গেলে cross-device production acceptance সম্পূর্ণ করা যাবে।
