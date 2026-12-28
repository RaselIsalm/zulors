**Zulors Messenger: live server যাচাই — ২৬ ডিসেম্বর ২০২৬**

**ফল: আগের রিপোর্টের গুরুত্বপূর্ণ সমস্যাগুলোর কোড live-এও আছে। পাশাপাশি বাস্তব request error, একটি পুরোনো Reverb process এবং background video backlog-এর প্রমাণ পাওয়া গেছে। তবে আগের ৩৭টি সমস্যার প্রত্যেকটি বাস্তব ব্যবহারকারীর session-এ ঘটেছে—এমন দাবি করা হচ্ছে না।**

পরীক্ষার সময়: ২৬ ডিসেম্বর ২০২৬, প্রায় **১৭:০৯–১৭:১৯ বাংলাদেশ সময়**; UTC ১১:০৯–১১:১৯। Server: ব্যবহারকারীর দেওয়া production host; application directory `/var/www/zulors/data/www/zulors.com`।

এই যাচাই read-only ছিল। Production database-এ aggregate SELECT চালানোর সময় `START TRANSACTION READ ONLY` ও query execution limit ব্যবহার করা হয়েছে; শেষে rollback করা হয়েছে। কোনো বাস্তব message পাঠানো, reaction যোগ, group leave/delete, account impersonation, config পরিবর্তন, worker restart বা deploy করা হয়নি। ব্যক্তিগত message content, account ID, device token বা credentials রিপোর্টে রাখা হয়নি।

আগের বিস্তারিত তালিকা: [৩৭টি সমস্যা ও করণীয়](messenger-full-audit-bn-2026-12-26.md)।

**Local findings-এর সঙ্গে live-এর মিল**

| যাচাই | Live ফল | কী প্রমাণ করে |
| --- | --- | --- |
| আগের রিপোর্টে reference দেওয়া ৪২টি file-এর SHA-256 | ৪২/৪২ স্থানীয় copy-এর সঙ্গে মিলে; missing/different শূন্য | ঐ source paths-এর সমস্যা deployed source-এ আছে; পুরো repository বা সব running process একই revision—তার প্রমাণ নয় |
| Publicly served desktop/mobile chat store ও conversation JavaScript | ৪টি asset HTTP 200; download-এর hash server-এর build file-এর সঙ্গে মিলে | কেবল server-এ পুরোনো source পড়ে থাকার বিষয় নয়; relevant compiled assets browser-এ serve হচ্ছে |
| Compiled chat stores | pending-text flush, mutable active chat target, desktop `slice(-100)`, mobile `slice(-50)` আছে | Wrong-recipient retry ও cache-cursor সমস্যার code path built assets-এও আছে |
| Build manifest | ২৬ ডিসেম্বর ১০:৫৬:১৮ UTC-তে লেখা; যাচাই চলাকালে অপরিবর্তিত | প্রায় ১৬:৫৬ বাংলাদেশ সময়ের build পরীক্ষা করা হয়েছে |
| Production message foreign keys | `parent_id`, `participant_id`, `user_id`, `chat_id`-তে `DELETE CASCADE` | Group leave/deletion-এর cascade ঝুঁকির database prerequisite live-এও আছে |
| Existing conversation size | ৪৮টি chat-এ messages; একটি chat-এ ১১৫টি messages | Cache-এর ৫০/১০০-message cutoff বাস্তব data-র জন্যও প্রাসঙ্গিক |

Public asset পরিচয়, source/content hash যাচাই করা হয়েছে; private chat URL বা media URL প্রকাশ করা হয়নি:

- Mobile store: `chat.store-8Mk770Px.js`।
- Desktop store: `chat.store-BAGNpJWh.js`।
- Desktop conversation: `MessengerChat-BE6O0tXw.js`।
- Mobile conversation: `MessengerChat-ClFVAPoJ.js`।

**সবচেয়ে জরুরি আগের findings: live অবস্থান**

| আগের ID | বিষয় | Live-এ যতটুকু নিশ্চিত হয়েছে |
| --- | --- | --- |
| M01 | Pending text অন্য chat-এর queue/request-এ যাওয়া | একই source ও relevant compiled store live-এ আছে। আগের isolated test-এর পরিস্থিতি live code-এও প্রযোজ্য; কোনো production message দিয়ে পুনরুৎপাদন করা হয়নি |
| M02 | Block থাকা সত্ত্বেও existing text send গ্রহণ | Live controller-এ একই policy gap। বর্তমান blocks-এর পরে গত সাত দিনে পাঠানো text-এর aggregate query-তে এমন message পাওয়া যায়নি; এই সীমিত query অতীতের সব block/unblock ঘটনা প্রমাণ করে না |
| M03 | Nonparticipant reaction | Live controller-এ একই missing membership check। বাস্তব private message-এ reaction দিয়ে পরীক্ষা করা হয়নি |
| M04 | Group leave-এ অন্য সদস্যের reply হারানো | Controller/action source মিলে এবং actual database-এর parent/participant cascade নিশ্চিত। বাস্তব group leave করা হয়নি |
| M05 | Cache truncate হওয়ার পরে history gap | Live compiled desktop/mobile stores-এ cutoff আছে; actual largest chat ১১৫ messages। কোনো ব্যবহারকারীর browser cache পড়া বা বদলানো হয়নি |
| M06 | Chat বদলালে draft/reply ও late failure carryover | Relevant deployed frontend source/asset মিলে। Logged-in production session-এ input করা হয়নি |
| M07–M08 | Send আটকে থাকা ও finite timeout না থাকা | একই composer/API source deployed। বর্তমান user-perceived click latency বা timeout duration মাপা হয়নি |
| M09–M10 | ভুল Seen ও group receipt data | একই read/update logic এবং group payload code deployed। ব্যবহারকারী কোন message বাস্তবে দেখেছেন তার telemetry নেই |
| M11 | Failure-কে success/empty হিসেবে দেখানো | একই error-handling source deployed; বাস্তব HTTP 500-এর ঐতিহাসিক প্রমাণও পাওয়া গেছে |
| M12–M26, M28, M30–M36 | Delete/retry/history/attachment/UX-এর বাকি source findings | Report-এর reference files live-এর সঙ্গে মিলে। এগুলো live implementation-এর ঘাটতি; প্রত্যেকটির production incidence মাপা হয়নি |
| M27, M29 | Codec compatibility ও voice-finalization race | Code concern বজায় আছে; actual receiver-device playback/recorder boundary পরীক্ষা বাকি |
| M37 | Feedback/localization ও test expectation mismatch | একই reviewed source/test files deployed; browser test coverage gap-এর জন্য production session tests দরকার |

**Live logs ও runtime-এ নতুন প্রমাণ**

**L01 · বাস্তব Messenger HTTP 500 ঘটেছে; আজকের observed traffic-এ পাওয়া যায়নি।**

Production frontend access logs-এর গত সাত দিনের window-তে নিচের counts পাওয়া গেছে। UUID/query string/IP বাদ দিয়ে route অনুযায়ী হিসাব করা হয়েছে। Backend ও frontend log counts একসঙ্গে যোগ করা হয়নি; একই request দুই জায়গায় থাকতে পারে।

| Endpoint | HTTP 500 count | ব্যবহারকারীর সম্ভাব্য প্রভাব |
| --- | ---: | --- |
| `GET /api/messenger/chat/:id` | ৬ | Chat details/header/form readiness fail |
| `GET /api/messenger/chat/:id/messages` | ২ | Message history load fail |
| `POST /api/messenger/send` | ১ | Send fail/retry প্রয়োজন |
| `GET /api/messenger/chats/requests/count` | ২ | Requests badge fail |
| `GET /api/messenger/chats` | ১ | Inbox list fail |
| `GET /api/messenger/unread/count` | ১ | Unread badge fail |
| `GET /api/messenger/calls/current` | ১ | Current-call lookup fail |
| **Messenger মোট** | **১৪** | |

Shared media-publication endpoints-এ আরও ৩২টি frontend HTTP 500 পাওয়া গেছে: capabilities ৩০, publication list ১, completion ১। এই API post/story/chat-এ ব্যবহৃত হয়; সবগুলোকে Messenger upload failure বলা যাবে না। Backend log-এ capabilities 500 count ৪১; proxy/client abort ও logging-এর পার্থক্যের কারণে frontend count আলাদা।

Selected Messenger/media API-গুলোর frontend snapshot-এ HTTP 200 ছিল ১৬,৮৪০টি, HTTP 201 ছিল ৪৮টি এবং HTTP 500 ছিল ৪৬টি। এটি কেবল selected endpoint window-এর হিসাব; সমগ্র site-এর reliability metric নয়।

সর্বশেষ selected frontend 500: **২১ ডিসেম্বর ১৮:২৮:২২ UTC = ২২ ডিসেম্বর রাত ০০:২৮:২২ বাংলাদেশ সময়**। ২৬ ডিসেম্বরের observed requests-এ 200/201 এবং audit-এর নিজস্ব unauthenticated 401 ছিল; 500 পাওয়া যায়নি। তাই ঐতিহাসিক failure-কে আজকের চলমান outage হিসেবে গণনা করা হয়নি। বর্তমান revision-এ প্রতিটি পুরোনো 500-এর root cause অপরিবর্তিত কি না এই access log একা বলে না।

**L02 · Client-aborted requests আছে, কিন্তু এগুলো একা slow server প্রমাণ করে না।**

একই selected endpoint window-তে frontend HTTP 499 ছিল ১৮৪টি। এর মধ্যে capabilities ১০৭, unread ২৫, chats ১০, chat details ৬ এবং history ৬। HTTP 499-এ client/proxy connection শেষ করেছে; tab বন্ধ, navigation, network loss বা অপেক্ষা—সবই কারণ হতে পারে। Request duration/request ID log-এ না থাকায় একটি নির্দিষ্ট কারণ নির্ধারণ করা যায়নি।

**L03 · Production Reverb বর্তমান release directory থেকে চলছে না।**

Production port ১৩০০০-এর `reverb:start` process-এর cwd গত ২৫ ডিসেম্বরের production backup release। Process শুরু হয়েছিল ২৫ ডিসেম্বর ০৫:১১ UTC, অথচ বর্তমান frontend build ২৬ ডিসেম্বরের।

Public WebSocket তিনবারই connected হয়েছে, তাই এটিকে বর্তমান connection outage বলা যাচ্ছে না। কিন্তু deploy-এর পর দীর্ঘস্থায়ী process নতুন release/config নেওয়ার নিশ্চয়তা নেই। বর্তমান deploy script-এ Horizon termination আছে; Reverb restart-এর সমান স্পষ্ট পদক্ষেপ পাওয়া যায়নি।

করণীয়: আলাদা fix/deploy কাজের সময় Reverb process lifecycle ও release ownership ঠিক করা; এখন কোনো restart করা হয়নি। Source: [deploy শেষের worker handling](../deploy/live-deploy.sh#L260)।

**L04 · Background video queue-তে backlog আছে; সরাসরি Chat upload blockage পাওয়া যায়নি।**

Redis-এর প্রথম snapshot-এ `media-video` queue-তে ২১টি ready এবং ১টি reserved job ছিল; পরের snapshot-এ ২০টি ready, ১টি reserved। Ready jobs-এর মধ্যে ১৮টি `IngestR2VideoToCloudflareStream` এবং ২টি `GeneratePostVideoHls`; oldest sampled queued age প্রায় ৪২৯,৮১৭ seconds, অর্থাৎ প্রায় ৫ দিন। সব job পাঁচ দিন অপেক্ষা করেছে—এমন দাবি নয়।

`default`, `high`, `media-audio`, `media-image`, `media-cleanup`, `media-video-high`, `media-video-normal` queue-তে ওই snapshot-এ ready/reserved/delayed শূন্য ছিল। Current chat publications-এ pending/failed backlog পাওয়া যায়নি। তাই general video optimization backlog-কে chat voice/photo delivery failure হিসেবে গণনা করা হয়নি।

করণীয়: Stream/HLS backlog-এর বয়স, retry এবং worker capacity আলাদা করে পর্যালোচনা; chat-এর already-published original video-র availability থেকে background optimization আলাদা রাখা।

**L05 · Response-time observability অপর্যাপ্ত।**

Access logs-এ request-duration field পাওয়া যায়নি। ফলে “ক্লিকের পরে কতক্ষণ”, Send acknowledgement p50/p95 বা 499-এর আগে অপেক্ষার সময় নির্ভরযোগ্যভাবে হিসাব করা যায়নি।

Capabilities-এর successful request-ই ৮,১৭০টি; upload manager active অবস্থায় বারবার capabilities revalidation করে। Count বেশি হওয়া বাস্তব; এর কতটুকু প্রয়োজনীয় এবং click delay-তে অবদান কত, তা duration/active-session measurement ছাড়া বলা যায় না। Source: [publication worker polling](../resources/js/spa/kernel/services/media/publications/manager.js#L275)।

**যেগুলো live-এ ঠিক পাওয়া গেছে**

| পরীক্ষা | ফল | সীমা |
| --- | --- | --- |
| `/up` | HTTP 200 | সম্পূর্ণ authenticated user journey নয় |
| Public WebSocket handshake | ৩/৩ বার HTTP 101 এবং `pusher:connection_established` | Private channel subscription, message delivery বা typing latency নয় |
| Server থেকে WebSocket ready time | প্রায় ১৩৯–২০৬ ms | বাংলাদেশের ব্যবহারকারীর network latency নয় |
| Current production config | `production`, debug false, Redis queue, Reverb broadcasting, chat media publications enabled | Settings সঠিক থাকলেই সব flow সঠিক হয় না |
| Non-deleted chat media rows | image ১৯, video ৭, audio ১১, document ৩—সব processed | Database status দিয়ে file playback প্রমাণ হয় না |
| শেষ সাত দিনের chat publications | ৫টি published: ২ image, ১ video, ২ audio | ছোট sample; সব users/devices নয় |
| Stale chat publications / undelivered publication events | পাওয়া যায়নি | Text outbox ব্যবহারকারীর browser-এ থাকে; server থেকে সেই queue দেখা হয়নি |
| Existing chat media HEAD sample | ২ image + ২ video + ২ audio, ৬/৬ HTTP 200 | Media body download/decode/play করা হয়নি |
| একই media HEAD sample | সঠিক MIME, byte-range support, `Access-Control-Allow-Origin: https://zulors.com` | Device-specific codec, buffering বা long playback quality নয় |
| Session cookies-এর public response | Secure এবং session cookies HttpOnly | পূর্ণ session security audit নয় |
| Production PHP service | FASTPANEL PHP 8.4 service active; site health response সফল | আলাদা `php8.4-fpm` unit failed দেখা গেছে, সেটি দিয়ে ব্যবহৃত PHP service down বলা যাবে না |

**যে audio error Messenger-এর নয়**

Failed-jobs table-এ গত সাত দিনে ৬টি `media-audio` failure পাওয়া গেছে। Job class ছয়টিরই `App\Jobs\User\Story\ExtractOriginalAudioFromMedia`। Exception হলো video `ClipFilter`-এ audio `Mp3` format যাওয়ার `TypeError`। এগুলো Story original-audio extraction-এর failure; Messenger voice-note processing failure হিসেবে গণনা করা হয়নি। একইভাবে signup email-এর একটি failure এই Messenger audit-এর মূল তালিকায় ধরা হয়নি।

বর্তমান live application log-এ একটি timeline HLS segment `filesize()` failure-ও ছিল; সেটি Messenger message failure নয়।

**যা এখনো প্রমাণিত হয়নি**

- M01-এর wrong-recipient পরিস্থিতিতে বাস্তব ব্যবহারকারীর message পাঠানো হয়েছে কি না।
- Blocked/nonparticipant অবস্থায় production mutation করে validation; এই audit-এ এমন action চালানো হয়নি।
- নির্দিষ্ট ব্যবহারকারীর draft, pending queue, false Seen বা cache-gap-এর বাস্তব session state।
- Logged-in UI-তে click timing ও দুই account-এর text/image/video/audio end-to-end delivery। SSH credential application login credential নয়; নতুন session login page-এ redirect হয়েছে।
- iPhone/Android codec playback, microphone permission/recording boundary, locked-screen push এবং বাস্তব call audio quality।
- প্রত্যেক পুরোনো 500-এর exception trace ও বর্তমান revision-এ তার পুনরাবৃত্তি।

**প্রস্তাবিত অগ্রাধিকার**

আগের M01–M06-এর recipient/privacy/history সমস্যাগুলো আগে ঠিক করা দরকার। এরপর Send/retry/error/read-state consistency। Live operational follow-up হিসেবে Reverb-এর release lifecycle, Stream/HLS backlog এবং request timing telemetry বিবেচনা করা দরকার। Live-এ পাওয়া working media pipeline ও WebSocket-কে সাধারণ outage হিসেবে ধরে অপ্রয়োজনীয় restart করা উচিত হবে না।

এই কাজের deliverable এই report এবং আগের report-এর follow-up link। Application source, production data, configuration বা service state বদলানো হয়নি।
