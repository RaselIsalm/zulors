# Messenger reliability বাস্তবায়ন ও release যাচাই

তারিখ: ২৬ ডিসেম্বর ২০২৬। Workspace: zulors-main; branch: main।

২৭ ডিসেম্বর update: ব্যবহারকারীর পরের নির্দেশে production deploy ও dedicated-account live QA করা হয়েছে। বর্তমান ফল [production release report](messenger-production-release-bn-2026-12-27.md)-এ। নিচের local implementation snapshot-এর “live বাকি” অবস্থার জায়গায় নতুন রিপোর্টের ফল প্রযোজ্য।

আগের audit-এর ৩৭টি সমস্যার জন্য local code পরিবর্তন ও regression coverage তৈরি হয়েছে। এই নথি production completion certificate নয়। নতুন code এখনো live-এ deploy করা হয়নি; MySQL concurrency, dedicated live accounts, বাস্তব Android/iPhone এবং production latency যাচাই শেষ হলে release sign-off হবে।

মূল প্রমাণ: [মূল audit](messenger-full-audit-bn-2026-12-26.md), [আগের live যাচাই](messenger-live-verification-bn-2026-12-26.md), [test results](messenger-reliability-test-results-2026-12-26.json)।

## অনুমোদিত আচরণ

- চিহ্নিত সমস্যাগুলোর reliability fix এই scope; নতুন GIF/HEIC/gallery সুবিধা পরে। Unsupported file বাছলে স্পষ্ট error থাকবে।
- Group leave শুধু membership শেষ করবে। পুরোনো messages ও replies থাকবে।
- সর্বোচ্চ ১০টি attachment পৃথক message হবে; আলাদা retry/cancel। Caption প্রথমটিতে, নির্বাচিত reply প্রতিটিতে থাকবে।
- Live পরীক্ষা শুধু dedicated sender, recipient, outsider account ও private QA group-এ হবে। বাস্তব ব্যবহারকারীর chat-এ test message নয়।
- বাস্তব Android ও iPhone-এ ব্যবহারকারী/QA দলের pass ছাড়া final sign-off নয়।

## ৩৭টি finding-এর implementation ledger

এখানে “বাস্তবায়িত” মানে local source-এ fix আছে। শেষ কলামের device/live gate পাসের আগে production-এ সমস্যা শেষ হয়েছে বলা যাবে না।

| ID | পরিবর্তন ও নতুন আচরণ | যাচাই / বাকি gate |
| --- | --- | --- |
| M01 | Outgoing item-এ actor ও chat snapshot; chat বদলালেও pending item-এর recipient বদলাবে না। API expected_actor_id যাচাই করে। | Node queue ও দুই platform browser regression; live দুই-account delivery বাকি। |
| M02 | Text, forward, signed reply, media admission/finalization, delayed push-এ membership এবং দুই দিকের block/contact policy। | PHP permission ও signed action tests; live QA matrix বাকি। |
| M03 | Reaction-এর আগে visible message ও participant access যাচাই; chat/message lock দিয়ে concurrent update রক্ষা। | PHP outsider/hidden/deleted tests; MySQL race CI gate বাকি। |
| M04 | Group leave-এ message delete সরানো; participant FK ও parent FK SET NULL; nullable participant rendering। | PHP history tests; MySQL migration/race runner প্রস্তুত, run বাকি। |
| M05 | Truncated cache থেকে সঠিক older cursor; desktop/mobile shared versioned cache ও sync baseline। | Node cursor/window tests; পুরোনো live cache থেকে upgrade পরীক্ষা বাকি। |
| M06 | Account/chat অনুযায়ী IndexedDB draft ও reply; late response নতুন draft মুছবে না। | দুই platform browser navigation/delayed acknowledgement। |
| M07 | Durable local enqueue শেষেই composer খোলে; একই chat FIFO, আলাদা chat সর্বোচ্চ দুইটি সমান্তরাল। | Node ordering ও browser delayed response। |
| M08 | Text/control request timeout, bounded retry, Retry-After, network/auth pause ও resume। | Node retry/lease/offline cases; real network loss gate বাকি। |
| M09 | GET history/read দিয়ে Seen নয়; focused visible message cursor-এ POST read। Send-এর implicit read সরানো; notification read token-এর message পর্যন্ত। | PHP monotonic read/signed snapshot; live focus/background test বাকি। |
| M10 | Group details-এ প্রয়োজনীয় participant read/delivered cursor। | PHP resource/receipt tests; তিন-account live receipt পরীক্ষা বাকি। |
| M11 | Failed search empty result নয়; failed unread refresh আগের count রাখে; destructive request ব্যর্থ হলে success দেখায় না। | Error paths ও browser/API regression; live 500 recovery বাকি। |
| M12 | Delete for me শুধু viewer tombstone; shared link snapshot globally delete হয় না। | PHP local-hide regression। |
| M13 | Clear/delete response captured actor/chat-এ প্রযোজ্য; active chat বদলালে নতুন UI reset নয়। | Store guards ও request tests; live switching matrix বাকি। |
| M14 | Pending text Retry/Cancel, একই client_uid; sending item-এর unsafe cancel নয়; cancel হলে FIFO এগোয়। | Node engine ও browser permanent-failure retry। |
| M15 | Outbox capacity পূর্ণ হলে স্পষ্ট failure; unsent item expire/evict নয়; legacy queue migration। | Node migration/capacity tests। |
| M16 | পুরোনো media/realtime update নতুন inbox preview-এর জায়গা নেবে না। | Inbox preview ও history regression। |
| M17 | Snapshot reconciliation, revision guard, local/global tombstone; reply-এর deleted/hidden parent snapshot সরানো। | Node authoritative-window ও PHP journal tests। |
| M18 | before/after/around mutually exclusive API; reconnect journal delta; around/latest window replace করে gap এড়ানো। | PHP paging/sync, Node disjoint-window tests। |
| M19 | Inbox ৪০টির page, load more; coalesced cache writes; variable-height virtual history-তে সর্বোচ্চ ১২০ message row। | Browser ১০,০০০-message fixture ও offscreen reveal; বাস্তব device memory/p95 latency মাপা বাকি। |
| M20 | Transaction-এর মধ্যে durable journal, commit-এর পরে queue; per-recipient delivery claim; sweeper retry। Text HTTP response inline broadcast-এর জন্য অপেক্ষা করে না। | PHP rollback/idempotency/removed-member tests; real queue crash/reconnect live drill বাকি। |
| M21 | ২২০০ Unicode code point counter ও validation; IME/Shift+Enter handling। | Composer এবং PHP validation tests। |
| M22 | লেখা থাকলেও attachment controls থাকে; narrow layout-এ secondary menu। | Desktop/mobile composer browser checks। |
| M23 | ১০টি independent attachment, unique UID, individual retry/cancel ও partial-batch recovery। | দুই platform browser ১০-item enqueue; chat publication recovery suite। |
| M24 | Existing image/video/audio file, paste/drop, camera/recorder entry shared validation ব্যবহার করে; unsupported format-এর clear error। | Browser/API format tests; physical camera ও OS picker বাকি। |
| M25 | পুরো file ArrayBuffer copy বাদ; bounded header probe ও selection preparation feedback। | Local source/build ও selection regression; বড় file-এর real-device memory profiling বাকি। |
| M26 | Media enqueue-এর text/reply snapshot; caption প্রথম item-এ; শুধু matching draft clear; failed item-এ retry snapshot থাকে। | Browser selection/enqueue recovery ও Node state tests। |
| M27 | আলাদা chat-media queue-তে bounded video H264/AAC MP4 ও audio MP3; original অক্ষত; failure download fallback; late conversion-এ খোলা player refresh। | বাস্তব FFmpeg WebM/OGG conversion PHP tests; player Node/browser tests। MOV/HEVC/HDR/rotation ও Android/iPhone playback বাকি। |
| M28 | Thumbnail fail হলে original fallback, তারপর visible unavailable state। | Media presentation/browser regression। |
| M29 | Recorder inactive হলেও pending finalize promise await; failure-এ blob থাকে; একই recording retry-তে duplicate selection নয়। | Synthetic delayed recorder boundary ও mic cleanup browser test; physical ১২০-second/background/permission tests বাকি। |
| M30 | সব reply type থেকে target reveal; unloaded target-এর around fetch ও virtual scroll। | History-window tests ও offscreen browser reveal; live reply matrix বাকি। |
| M31 | Message timestamp এবং readable Sent/Delivered/Seen label। | Component/browser/build; real receipt state live gate। |
| M32 | First unread marker ও Jump to latest; disjoint history থেকে authoritative latest load। | History regression ও complete-thread render। |
| M33 | Actor-derived private user-channel typing event, access recheck, TTL ও continued-typing pulse। | PHP spoof/outsider/block tests; live timeout/reconnect gate বাকি। |
| M34 | Message না থাকা conversation-এর date-কে conversation started হিসেবে দেখানো; calendar date-কে online status বলা নয়। | Desktop/mobile inbox copy source/build। |
| M35 | Explicit ellipsis, selectable mobile text, keyboard focus; forward modal focus trap/Escape/focus return। | দুই complete thread ও forward keyboard browser checks। |
| M36 | ৩২০px viewport-এও input-এর ব্যবহারযোগ্য জায়গা; hidden controls layout মাপে ধরা হয় না। | দুই platform composer width tests। |
| M37 | নতুন reliability/status/error strings localization keys-এ; sound শুধু server acknowledgement-এ; tests নতুন enqueue contract মেনে চলে। | Node/browser/build। পুরোনো সব product copy সম্পূর্ণ অনুবাদ এই পরিবর্তনের দাবি নয়। |

## মূল implementation-এর অবস্থান

- Backend access: app/Services/Chat/ConversationAccess.php; mutation boundary: app/Http/Middleware/MessengerTransaction.php।
- Journal/sync: app/Services/Chat/ChatChangeJournal.php, app/Jobs/User/Chat/DeliverChatChange.php এবং 2026_12_26_130000 migration। নতুন chat.changed event শুধু authorized private user channel-এ যায়।
- Queue/draft: resources/js/spa/kernel/services/chat/messenger-db.js, outgoing-engine.js, store-outgoing.js এবং composables/chat/use-conversation-draft.js।
- History: helpers/chat/history-window.js, services/chat/store-sync.js, VirtualChatHistory.vue।
- Playback: app/Jobs/User/Chat/PrepareChatPlayback.php এবং দুই platform-এর SoundbarPlayer.vue; original download আলাদা থাকে।
- Tests: tests/Feature/Messenger*Test.php, tests/node/messenger-*.test.mjs, tests/browser/messenger-reliability.mjs এবং tests/Support/messenger-mysql-concurrency.php।

## সম্পন্ন local verification

| Check | শেষ ফল |
| --- | --- |
| Full PHP suite, FFmpeg/FFprobe ও isolated Redis সহ | ৮৩০ tests, ৮,৩৪৮ assertions; failure/skip ০ |
| Full Node suite | ৩৭৮/৩৭৮ pass; failure/skip ০ |
| Chromium Messenger reliability | Desktop/mobile actor/recipient isolation, drafts, delayed ack, 403 retry, offline recovery, ১০ attachments, late video source update ও reply retention pass |
| History/render/accessibility | ১০,০০০ variable-height rows-এ ≤১২০ DOM message row, offscreen reveal; দুই complete thread view; forward focus/Escape pass |
| Recorder | Synthetic automatic duration-stop ও delayed data race-এ finalize blob পেল এবং mic track release হলো; physical hardware নয় |
| Composer / scoped chat publication | দুই platform narrow layout এবং image/video quota/reload/cross-tab/native/retry/cancel checks pass |
| Production build | npm run build pass; ১২টি legacy WebView stylesheet; frontend manifest/CSS validation pass |
| Syntax / review hygiene | Changed/new PHP lint, deployment shell/Python syntax এবং git diff --check pass |

সঠিক commands, log tails, SHA-256 ও অসম্পূর্ণ gate machine-readable test results JSON-এ আছে। সাময়িক test tools ও Redis workspace-এর বাইরে /tmp-তে ব্যবহার হয়েছে; unrelated project-এ source/config কপি হয়নি।

## Live operational findings-এর ব্যবস্থা

| আগের finding | তৈরি করা ব্যবস্থা | production-এ বাকি কাজ |
| --- | --- | --- |
| Historical Messenger/media HTTP 500 | Request ID, route/status/duration telemetry; failed API state স্পষ্ট; nginx duration example। Message body/credential log করা হয় না। | Deployment-এর পর actual error rate ও request duration দেখা; প্রতিটি historical 500-এর root cause এই change দিয়ে শেষ হয়েছে বলা যাবে না। |
| HTTP 499 / client abort | Request timeout/recovery এবং request timing correlation। | Navigation/network/slow upstream আলাদা করে live trace; 499 মানেই server failure নয়। |
| Reverb backup release directory থেকে চলছিল | Deploy script-এ restart এবং read-only process cwd release check। | অনুমোদিত deployment-এর পর runtime user দিয়ে stable current path যাচাই। |
| Stream/HLS পুরোনো backlog | Chat compatibility-র আলাদা redis-chat connection/chat-media worker; health command ও stale-work retry। | আগের Stream/HLS backlog এই local কাজ থেকে পরিবর্তন করা হয়নি; sampled jobs inspect করে আলাদা recovery। |
| Queue failure ও missing realtime change | Durable journal, delivery claims, minutely sweeper ও viewer reauthorization। | Scheduler/high/chat-media worker চলা, crash drill ও journal age পর্যবেক্ষণ। |

## Release ও QA checklist

1. CI-তে production-matching PHP 8.4, isolated MySQL 8.4 concurrency runner এবং final browser checks পাস করতে হবে। এই Mac-এ MySQL/Docker নেই; SQLite pass MySQL locking-এর প্রমাণ নয়।
2. Release backup ও migration preflight। SET NULL migration forward-only; rollback-এ CASCADE ফিরিয়ে আনা যাবে না। পুরোনো nullable/journal-অসচেতন backend-এ blind rollback নয়; compatible code বা roll-forward ব্যবহার করতে হবে।
3. Backend, migration ও frontend এক release হিসেবে deploy; পুরোনো খোলা tabs reload/reconnect করে version transition পরীক্ষা। AGENTS.md অনুযায়ী exact deploy নির্দেশ ছাড়া production deploy করা হয়নি।
4. Horizon-এর high এবং redis-chat/chat-media worker, scheduler, FFmpeg/FFprobe path, temporary disk budget ও Reverb current release যাচাই। Job timeout 1200s, supervisor 1260s, Redis reservation 1320s; এদের ক্রম বদলানো যাবে না।
5. Runtime user দিয়ে php artisan messenger:health চালিয়ে baseline নিন। নতুন command read-only; output-এ journal age ও compatibility state আছে।
6. php artisan messenger:qa-fixture --create দিয়ে dedicated fixture তৈরি করা যায়। Default credential manifest storage/app/private/messenger-qa.json, permission 0600; Git/output/chat-এ credential নয়। এই command production-এ এখনো চালানো হয়নি।
7. Sender/recipient/outsider দিয়ে text, reply, forward, delete for me/everyone, clear, group leave, block/unblock, reaction, read/delivered, notification, typing, offline/reload/reconnect, retry/cancel এবং voice call পরীক্ষা। প্রতিটি ঘটনায় recipient/message/client UID ও expected state মিলিয়ে দেখতে হবে।
8. Android Chrome/WebView এবং iPhone Safari/app-এ mic/camera permission, ১২০-second recording, background/resume, interrupted upload, ১০ attachments, portrait/landscape/rotation/HDR video, unsupported file ও original download পরীক্ষা। Desktop Chromium viewport pass-কে iPhone pass বলা যাবে না।
9. Playback canary-তে messenger_playback rollout 0% এবং MESSENGER_QA_USER_IDS allowlist রাখা যায়; feature kill switch allowlist-এর আগে কার্যকর। Disable: php artisan features:rollout messenger_playback --disable। মূল ফাইল অক্ষত থাকবে।
10. Live p95 লক্ষ্য: click feedback ≤100ms, cached chat switch ≤200ms, cold history ≤1.5s, send API ≤500ms এবং end-to-end delivery ≤2s। এগুলো acceptance targets; এখনো live measured result নয়। প্রতিটি device/network cohort-এর result সংরক্ষণ করে sign-off দিতে হবে।

## সীমা ও অসম্পূর্ণ যাচাই

- এই নথির সঙ্গে থাকা automated evidence local source-এর। বর্তমান production behavior নতুন fix দিয়ে যাচাই করা হয়নি।
- এই Mac-এর macOS 12-এ Playwright WebKit install সমর্থিত নয়; Safari engine/বাস্তব iPhone test বাকি।
- Full media-publications browser run-এ পুরোনো Story Audience fixture-এ failure দেখা গেছে; Messenger-specific run আলাদা পাস করেছে। Story failure-কে Messenger pass হিসেবে আড়াল করা হয়নি।
- CPU-heavy build/browser/unit checks একসঙ্গে চালানোর সময় পুরোনো synthetic sub-100ms test একবার timer latency-তে failed হয়েছিল। Final isolated rerun-এর ফল test JSON-এ থাকবে; এই synthetic test production latency প্রমাণ করে না।
- নতুন product feature, legacy সব অনুবাদ এবং production Stream/HLS bulk repair এই scope-এর বাইরে।
- কোনো commit, push বা deployment করা হয়নি। আগে থেকে থাকা Android preview এবং TikTok document-এর পরিবর্তন অক্ষত আছে।
