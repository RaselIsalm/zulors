# Messenger production release ও QA — ২৭ ডিসেম্বর ২০২৬

## Bubble ও voice UI follow-up — ২৭ ডিসেম্বর

এই রিপোর্টের পর Messenger bubble, attachment menu ও voice recorder follow-up commit `947100c16495548f456f41288e4529a8b62d84f6`-এ commit/push হয়েছে; production deploy workflow run `52089810124` সফল। Live build-এর voice recorder asset SHA-256 স্থানীয় build-এর সঙ্গে মিলে। নিচের পুরোনো release snapshot-এর “uncommitted” কথাটি initial overlay deployment-এর সময়কার অবস্থা; follow-up commit-এর জন্য তা আর প্রযোজ্য নয়।

Production-এ desktop (1440×1000) এবং mobile layout (320×720)—দুটিতে dedicated QA accounts দিয়ে নতুন composer পরীক্ষা পাস করেছে। প্রতিটিতে বাস্তব Send click-এর পরে ছোট message bubble/time/receipt/action, ছয়টি attachment option-এর icon ও synthetic camera preview, voice recording, preview playback, Cancel, একবার Send, recipient playback, এবং voice send-এর সময় text draft ও attachment অক্ষত থাকা যাচাই হয়েছে। প্রতি layout-এ চারটি check পাস; Messenger API HTTP 500 ও JavaScript runtime error শূন্য। Desktop retry-তে একটি read request HTTP 429 পেয়েছিল; `Retry-After` মেনে আবার চালিয়ে QA pass হয়েছে।

এ পরীক্ষাটি browser-এ synthetic microphone/camera ব্যবহার করে; physical Android/iPhone hardware, বাস্তব camera/microphone permission, Bluetooth ও background recording এখনও বাস্তব device QA-তে যাচাই করতে হবে।

Messenger reliability overlay প্রথমে main workspace থেকে live করা হয়েছিল; তার পরের bubble, attachment ও voice UI follow-up `947100c16495548f456f41288e4529a8b62d84f6`-এ commit/push এবং production-এ deploy হয়েছে। Android package এই Messenger release-এর অংশ নয়।

প্রাথমিক release `messenger-20261226-232751`-এর পরে final runtime fix overlay `messenger-20261226-191906` UTC install এবং ৬৭০টি file hash যাচাই হয়েছে। Live manifest SHA-256 `7e69311f0cad48fe634503c9d78c877711f4db9f96a581bab75bde42f5debaed`। বিস্তারিত finding ledger: [৩৭টি সমস্যার implementation](messenger-implementation-bn-2026-12-26.md)।

## Deployment ও data protection

- Production-এ থাকা baseline-এর ২,৬২১টি source file স্থানীয় base revision-এর সঙ্গে মিলেছে। কেবল Messenger-related runtime source/config/build overlay দেওয়া হয়েছে। Android, credentials ও অন্য project-এর source মেশানো হয়নি।
- Initial overlay deployment-এর সময় Git push হয়নি; পরবর্তী UI follow-up-এর commit `947100c1` origin/main-এ আছে। Initial overlay-এর আলাদা release manifest রাখা হয়েছে।
- Migration-এর আগে full database backup নেওয়া হয়েছে: প্রায় ১.১০ GB SQL, compressed প্রায় ৮০.২ MB। Backup shared private storage-এ; credential ও SQL repository-তে নেই।
- নতুন দুইটি migration live-এ প্রয়োগ হয়েছে। Actual MySQL foreign keys-এ parent_id এবং participant_id এখন SET NULL; group leave-এর পরে messages/replies থাকে।
- Live PHP 8.4.27, production mode, debug বন্ধ। Reverb ও Horizon stable production directory থেকে চলছে। Scheduler ও আলাদা redis-chat/chat-media worker যাচাই হয়েছে।
- প্রথম promotion-এর health gate homepage-এর স্বাভাবিক 302 login redirect-কে failure ধরেছিল; previous release restore হয়েছিল। Gate সংশোধনের পর promotion সফল হয়।
- Retry promotion-এ static asset permissions ভুল থাকায় browser JavaScript/CSS-এ 403 পেয়েছিল। Permissions ঠিক করা হয়েছে এবং build preflight-এ static-server read/traverse permission check যোগ হয়েছে। এই incident-কে final QA pass হিসেবে গণনা করা হয়নি।

## Live পরীক্ষায় অতিরিক্ত যে সমস্যাগুলো ঠিক হয়েছে

| বিষয় | সংশোধন | প্রমাণ |
| --- | --- | --- |
| Concurrent reaction হারানো | MySQL REPEATABLE READ-এর stale snapshot এড়াতে reaction query-তে locking read; parent lock-এর পরে current rows পড়া। | একই message/emoji-তে দুই actor-এর native MySQL race পাস; একটি shared row-তে দুই actor থাকে। |
| Explicit text request-এ HTTP 422 | Web outbox-এর message_type=text backend গ্রহণ করে; new Message model-এ default text type acknowledgement-এর আগেই থাকে। | Exact web payload-এর PHP regression; বাস্তব browser Send ও দ্বিতীয় account delivery। |
| পুরোনো outbox UID-এর retry | text type বাদ দেওয়া ও explicit text type-এর equivalent retry একই message ফেরত দেয়; অন্য content-এ একই UID এখনো 409। | Interoperability regression। |
| Hidden parent quote ফিরে আসা | Viewer-local hidden parent API reply snapshot-এ ফেরত আসে না; অন্য viewer-এর quote থাকে। | PHP hidden-parent reload regression। |
| প্রথম file selection হারানো | একই account-এর overlapping initialization ও capabilities request share করা; selection তৈরির সময় Send disabled। | Cold page-এ first selection preview live-এ থাকে; Node duplicate-bootstrap regression। |
| ভুল সময়/দিন | Message date machine-readable UTC ISO; viewer timezone-এ message grouping; পুরোনো Messenger cache version বাদ। | Bengali locale PHP test, Dhaka midnight Node test ও live rendered time। |
| File audio-তে 00:00 | Worker actual uploaded bytes probe করে duration_seconds ও duration object লেখে। | Real FFmpeg audio regression; original অক্ষত। |
| Call listener startup race | Call host mount-এর পরে WebSocket এলে user notification listener bind/rebind হয়; পুরোনো actor event উপেক্ষা হয়। | Desktop/mobile lifecycle regression ও live synthetic-microphone call। |
| Background tab-এ প্রথম message দেরি | Auth পাওয়া মাত্র Messenger realtime শুরু; first paint/deferred startup-এর ওপর নির্ভর করে না। | Eager-start regression; final live timing receipt প্রযোজ্য। |
| Startup flush-এর সময় message আটকে যাওয়া | চলমান flush queue-এর শেষ empty scan-এ নতুন row এলে flush শেষ হওয়ার পর আবার scan করে। | Empty-scan বনাম enqueue race-এর Node regression pass; live offline enqueue/cancel/chat-switch pass। |
| Call বন্ধের সময় `play()` rejection | Audio playback এবং audio context resume-এর rejection একসঙ্গে catch হয়; call ending-এর abort আর unhandled Promise হয় না। | Agora interruption regression pass; live two-account synthetic-mic call end pass। |
| Interactive journal delivery-তে idle queue delay | Production high-priority Horizon worker idle poll ৩s থেকে ১s। | Restart করা production worker-এ `--sleep=1`; final delivery journal events ০–১,০০০ ms-এ dispatch। |
| Mobile delete inbox preview crash | Delete journal event-এ অঘোষিত `messageData` reference বদলে `messageId` ব্যবহার। | Current/older mobile delete preview regression pass; final live QA-তে runtime error শূন্য। |

## সম্পন্ন verification

| পরীক্ষা | প্রমাণের পরিধি |
| --- | --- |
| Full PHP suite | ৮৩৩ tests, ৮,৩৬৪ assertions; failure/skip শূন্য। পরের UID interoperability ও audio-duration ছোট পরিবর্তনের focused tests-ও পাস। এগুলোকে যোগ করে আলাদা test total দেখানো হয়নি। |
| Native isolated MySQL 8.0.46 | Production database ছাড়া আলাদা mysqld instance-এ ১৫৩ migrations, duplicate/independent send race, read race, reaction race, local-hide race ও group-history FK test পাস। |
| Node ও browser | Final Node suite ৩৮৬/৩৮৬ pass; queue/account/cache/window/startup/call regression, ১০,০০০ variable-height history, narrow composer এবং scoped chat publication recovery পাস। |
| Production browser | তিনটি dedicated QA account-এর real login-সহ ১৮/১৮ check pass; text, reply, reaction, forward, delete for me/everyone, block, outsider denial, monotonic read, drafts, offline queue/cancel, ১০টি attachment, image/video/audio, mobile, private group leave ও call পরীক্ষা। |
| Actual media playback | QA image decode; converted H264/AAC MP4 এবং MP3 HTML player-এ loadeddata, readyState ও currentTime এগোনো যাচাই। HEAD 200-কে playback pass বলা হয়নি। |
| Calls | দুই Chromium context-এ synthetic microphone দিয়ে Answer/Connected/End; বাস্তব earpiece/Bluetooth/locked-screen quality নয়। |

Final run-এ runtime JavaScript error ০, Messenger API HTTP 500 ০, browser console error ০। Composer ৪৮ ms-এ clear এবং recipient UI-তে message ১,৪১১ ms-এ দেখা গেছে—এটি একটি sample, p95 বা সর্বজনীন guarantee নয়। Converted video ২.০০৭s এবং audio ২s browser-এ decode ও playback করেছে। [Machine-readable production QA receipt](messenger-production-qa-results-2026-12-27.json)।

## App update প্রশ্নের উত্তর

এই Messenger কাজের জন্য **বর্তমান WebView-ভিত্তিক Android app-এর নতুন APK/AAB সাধারণত লাগবে না**। Backend পরিবর্তন server থেকেই কার্যকর; Vue/JavaScript/CSS-ও live website থেকে আসে। App পুরো বন্ধ করে খুললে বা page reload করলে নতুন web build পাবে। Build version/cache refresh করা হয়েছে।

প্রমাণ: [production APP_URL](../android/LocalAndroidPreview/build-local.sh), [remote page loading](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java) এবং [deployment guide](deployment.md)। বর্তমান native shell zulors.com-এর page load করে; এই release-এ native bridge, Android permissions, manifest বা signing বদলানো হয়নি।

Native background upload, Android/iOS permission, FCM/CallKit/Telecom, app bundle-এ থাকা offline code বা native bridge বদলাতে হলে store update লাগবে। iPhone app যদি এই live web app-ই দেখায় তবে web fixes একইভাবে পৌঁছাবে; পৃথক native iOS client-এর package/source এই repository-তে পাওয়া যায়নি, তাই সেটির ব্যাপারে unconditional দাবি করা হচ্ছে না।

## চূড়ান্ত sign-off-এর সীমা

- বাস্তব Android device যুক্ত নেই; iOS simulator প্রস্তুত নয় এবং এই macOS-এ Playwright WebKit সমর্থিত নয়। তাই real Android/iPhone camera, microphone, ১২০-second recording, locked screen/background, Bluetooth ও phone-specific codec matrix QA দলের pass বাকি।
- Live QA-র পর ১৫-minute telemetry snapshot-এ ৯০ sampled request-এর ৮৪টি 200 এবং test-এর ইচ্ছাকৃত permission/identity probes-এর ১টি 403, ৪টি 404, ১টি 409 ছিল; HTTP 500 ছিল ০। Success request sample হওয়ায় এটি p95 নয়। একই সময়ে high, chat-media, video, audio ও image queue-র ready/reserved/delayed count ০; chat journal pending ও সাম্প্রতিক failed chat job ০।
- Live timing samples test laptop/network-এর; p95 বা সবার network-এর guarantee নয়। Acceptance targets ও observed samples আলাদা রাখা হয়েছে।
- পুরোনো Stream/HLS backlog এবং historical অন্য endpoint-এর 500 এই release-এ bulk retry/delete করা হয়নি। Chat queue আলাদা; current health receipt তার ফল দেখায়। দীর্ঘ observation window ছাড়া “ভবিষ্যতে আর error হবে না” বলা যায় না।
- QA actors, media ও private group dedicated fixture-এ। বাস্তব ব্যবহারকারীর chat-এ test message, block, reaction, delete বা leave চালানো হয়নি।
- Production QA-র পরে group সদস্যসংখ্যা ২, QA block ০, active call ০ এবং প্রকাশিত QA media ৩২। Dedicated QA account/fixture দলীয় পরীক্ষার জন্য private mode-এ রাখা হয়েছে।
- Initial overlay source snapshot-এর কিছু অংশ তখন working tree-এ uncommitted ছিল; পরের `947100c1` UI change commit/push করা হয়েছে। অন্য uncommitted workspace changes এই Messenger commit-এর অংশ নয়।
