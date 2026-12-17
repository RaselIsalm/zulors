# Zulors Android · দ্রুত Home, Resume ও Notification

**লক্ষ্য** — অ্যাপ খুললেই ব্যবহারযোগ্য স্ক্রিন, একই অ্যাকাউন্টের সেভ করা কনটেন্ট থাকলে সঙ্গে সঙ্গে দেখা, আর নতুন ডেটা এলে স্ক্রল বা ট্যাপ আটকে না দিয়ে আপডেট। এই পরিকল্পনা Android অ্যাপের বর্তমান WebView, Vue ও Laravel flow ধরে তৈরি।

## কোন অবস্থায় কী খুলবে

| ব্যবহারকারী কী করলেন | ফলাফল |
| --- | --- |
| নতুন ইনস্টল করে সাইন-আপ বা লগইন শেষ করলেন | প্রয়োজনীয় onboarding শেষ হলেই Home। পোস্ট, ফলোয়ার/ফলো করার সাজেশন ও Stories যতটুকু প্রস্তুত, ততটুকু দেখা যাবে। প্রতিটি অংশ নিজের মতো লোড হবে। |
| Messenger বা অন্য পেজে রেখে অ্যাপ মিনিমাইজ করলেন | ফিরে এলে একই পেজ ও স্ক্রল। Android একই task পুনর্গঠন করলে সেই task-এর সেভ করা route ও scroll ফিরবে। |
| Recents থেকে Zulors সরিয়ে আবার আইকন চাপলেন | সেশন বৈধ থাকলে সরাসরি Home-এর ওপর থেকে শুরু। সেভ করা Home পোস্ট থাকলে সেগুলো দেখা যাবে। |
| অ্যাপ খোলা, ব্যাকগ্রাউন্ডে বা বন্ধ অবস্থায় notification চাপলেন | সরাসরি নির্দিষ্ট পোস্ট, চ্যাট, কল বা অন্য গন্তব্য। লগইন লাগলে গন্তব্য ধরে রেখে লগইন শেষে খুলবে। |

## কোডে যে ঘাটতিগুলো ধরা পড়েছে

- **Logo থেকে প্রথম স্ক্রিন।** Android system splash-এর ৪.৫ সেকেন্ডের সীমা আছে। আলাদা launch cover সরতে WebView-এর প্রথম দৃশ্য আঁকার সংকেত লাগে, আর Vue সেই সংকেতের আগে initial route-এর জন্য অপেক্ষা করে। PWA cache ব্যবহার হলেও navigation আগে নেটওয়ার্ক চেষ্টা করে, আর সেভ করা HTML একটি সাধারণ cache key-তে রাখা হয়। [Android startup](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java#L142) · [Vue boot](../resources/js/spa/apps/mobile/bootstrap/boot/ZulorsMobile.vue#L157) · [Service worker](../public/pwa/service-worker.js#L260)
- **নতুন অ্যাকাউন্টের প্রথম Home।** একই অ্যাকাউন্টের feed snapshot, fast-start request ও retry আগে থেকেই আছে। নতুন বা খালি cache-এ signed-in bootstrap `include_home_feed=0` দিয়ে আসে, আর public seed prefetch অতিথিদের জন্য। ফলে প্রথম পোস্টের জন্য আলাদা feed response দরকার হয়। [Boot hints](../resources/views/layouts/spa/apps/parts/boot-shell-hints.blade.php#L18) · [Home feed reliability](home-feed-reliability.md)
- **Notification tap।** Android-এর notification intent ও Vue navigation আছে। তবে bridge `Router.push()` শেষ হওয়ার আগেই `true` ফেরায়। Route খুলেছে, ভুল route-এ গেছে, বা chunk load ব্যর্থ হয়েছে কি না Android সেই উত্তরে বুঝতে পারে না। [Mobile notification bridge](../resources/js/spa/apps/mobile/bootstrap/application.js#L114) · [Android intent handling](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java#L3468)

## বাস্তবায়নের ক্রম

1. **প্রথম স্ক্রিনকে নেটওয়ার্কের অপেক্ষা থেকে বের করুন।** বর্তমান `StartupNavigationPolicy`-তে নতুন launcher task, একই task resume ও explicit notification-এর নিয়ম এক জায়গায় রাখুন। APK-তে ছোট launch UI রাখুন, যাতে logo থেকে Home বা নির্ধারিত গন্তব্যের layout দেখা যায় এবং প্রাথমিক ট্যাপ গ্রহণ করা যায়। WebView প্রস্তুত হলে গন্তব্য ও ট্যাপ হস্তান্তর করুন। জরুরি CSS/JS version ধরে cache করুন। Offline fallback হিসেবে account-neutral shell ব্যবহার করুন। Push token sync, update check ও অন্যান্য startup কাজ প্রথম স্ক্রিনের পরে চালান। [StartupNavigationPolicy](../android/LocalAndroidPreview/src/com/zulors/localpreview/StartupNavigationPolicy.java#L26)
2. **পোস্ট আগে, বাকি অংশ পাশাপাশি।** Returning user-এর নিজের account-scoped feed snapshot আগে দেখিয়ে পেছনে ETag দিয়ে refresh করুন। সেশন মেয়াদোত্তীর্ণ বা অ্যাকাউন্ট বদলালে সংশ্লিষ্ট cache সরান। প্রথম লগইন বা onboarding শেষের request থেকেই বর্তমান fast-start পথ দিয়ে ছোট প্রথম feed আগেভাগে আনুন। Stories ও Follow অংশ আলাদা করে লোড করুন। প্রথম দৃশ্যের text ও ছোট thumbnail অগ্রাধিকার পাবে। পরের পেজ, বড় ছবি ও ভিডিও দরকার হলে লোড হবে। নেট ধীর হলে সেভ করা অংশ সচল থাকবে। Cache খালি হলে সংশ্লিষ্ট অংশে loading, আর সংযোগ ব্যর্থ হলে Retry দেখাবে। নতুন ব্যক্তিগত পোস্ট, মেসেজ পৌঁছানো ও কল connect হওয়া নেটওয়ার্কের ওপর নির্ভর করবে।
3. **Notification-এর গন্তব্য নিশ্চিত করুন।** যাচাই করা notification ID ও target অ্যাপ প্রস্তুত হওয়া পর্যন্ত ধরে রাখুন। গন্তব্যের route সফলভাবে খোলার পর intent সম্পন্ন করুন, যাতে একই ট্যাপ দুইবার না চলে। চ্যাট/পোস্টের সেভ করা তথ্য থাকলে আগে দেখান এবং route data পরে আনুন। Incoming call-এর জন্য বর্তমান Android call screen ও Telecom flow ব্যবহার করুন। মুছে যাওয়া পোস্ট, অ্যাক্সেস হারানো চ্যাট বা শেষ হওয়া কলে গন্তব্য অনুযায়ী অবস্থা দেখান। [FCM target handling](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsFirebaseMessagingService.java#L78)
4. **ফোনে মেপে রিলিজ করুন।** বিদ্যমান Android Macrobenchmark-এ সঠিক route, প্রথম কাজ করে এমন control, প্রথম পোস্ট ও notification target-এর সময় ধরুন। Release-mode build-এ কম ক্ষমতার ও মাঝারি Android ফোনে fresh install, cache-সহ cold launch, resume, Recents swipe, notification, account switch এবং ধীর/বিচ্ছিন্ন নেট পরীক্ষা করুন। ছোট cohort দিয়ে শুরু করে p75/p95 ও ভুল গন্তব্যে যাওয়ার হার দেখুন। [বর্তমান benchmark](../android/LocalAndroidPreview/benchmark/src/main/java/com/zulors/benchmark/StartupMacrobenchmark.java#L31) · [Android startup metrics](https://developer.android.com/topic/performance/issues/launch-time)

**প্রস্তাবিত প্রাথমিক লক্ষ্য** — cache-সহ cold launch-এ প্রথম ব্যবহারযোগ্য Home frame **p75 ≤ ৫০০ ms**, running task resume বা notification গন্তব্যের প্রথম ব্যবহারযোগ্য frame **p95 ≤ ৫০০ ms**, আর সাধারণ ট্যাপে দৃশ্যমান প্রতিক্রিয়া **p95 ≤ ১০০ ms**। প্রথম পোস্ট ও fresh server data-এর সময়ও মাপুন। এগুলো বাস্তব ডিভাইসের baseline মেপে যাচাই করার লক্ষ্য।

## বাস্তবায়নের ফল ও রিলিজ যাচাই

- Android-এ সেভ করা সাধারণ পোস্টের text ও Home/Explore/Messenger navigation-সহ native Home preview যোগ হয়েছে। WebView প্রস্তুত হলে নির্বাচিত গন্তব্য খুলবে। সর্বশেষ অনুমোদিত account-এর snapshot ২৪ ঘণ্টা পর্যন্ত ব্যবহার করা যাবে। Login, logout বা account পরিবর্তনে পুরোনো preview সরবে।
- Mobile ও desktop Home-এর প্রথম request আগে শুরু হয় এবং একই request পুনর্ব্যবহার করে। Fast-start session শুধু বর্তমান পেজের পূর্ণ post relations আনে। তিনটি ব্যর্থ attempt-এর পর Retry দেখানো হয়।
- PWA root service worker versioned assets ও account-neutral offline page রাখে। Home-এর স্থানীয় account-scoped cache থাকলে offline page-এ সেভ করা পোস্টের text দেখা যায়।
- Messenger ও notification refresh, search cancellation, media prefetch, call media-path latency এবং upload verification পর্যবেক্ষণ উন্নত হয়েছে।
- প্রথম স্ক্রিনের CSS/JS dependency আগের লোকাল build-এর ৬৭৭ KB gzip থেকে প্রায় ৪৪৮ KB হয়েছে। এই মাপ transfer bundle-এর আকার এবং বাস্তব ফোনের startup latency পৃথকভাবে মাপতে হবে।

রিলিজের সময় নিচের command এবং বিদ্যমান Android Macrobenchmark ব্যবহার করুন। Performance report-এর sample সংখ্যা ও p75/p95 build, platform, network ও launch context অনুযায়ী দেখা যাবে।

```sh
npm run test:ws
php artisan performance:summary --days=7 --metric=home_feed_first_post
php artisan performance:summary --days=7 --metric=notification_target_ready
php artisan performance:summary --days=7 --metric=api_duration
```

Physical Android-এ warm resume, cold launch, notification tap এবং slow/offline network-এর usable-screen timing মাপার পর staging cohort থেকে ধাপে ধাপে rollout করুন। দুই ফোনে audio call, দীর্ঘ upload resume, কম RAM-এ Reels এবং WebKit/PWA যাচাই release acceptance-এর অংশ।
