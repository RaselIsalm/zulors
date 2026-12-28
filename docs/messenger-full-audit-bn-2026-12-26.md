**Zulors Messenger: ব্যবহারপ্রবাহ ও কোড পর্যালোচনা — ২৬ ডিসেম্বর ২০২৬**

পরবর্তী যাচাই: [SSH দিয়ে production code, served assets, database, queue, WebSocket ও logs পরীক্ষা](messenger-live-verification-bn-2026-12-26.md)। নিচের প্রথম পর্যায়ের সীমাগুলোর সঙ্গে ওই live ফল মিলিয়ে পড়তে হবে।

এই পর্যালোচনায় inbox, conversation navigation, text composer, pending text outbox, reply, forwarding, reaction, delete/archive, unread/read/delivered state, realtime refresh, ছবি, ভিডিও, document, voice recording, media viewer, desktop/mobile পার্থক্য এবং call entry পরীক্ষা করা হয়েছে। এটি বর্তমান স্থানীয় `zulors-main`-এর `main` branch-এর পর্যালোচনা; সমাপ্তির সময় HEAD ছিল `e95f159d`। Production-এ একই revision চলছে কি না যাচাই করা হয়নি।

লাইভ `https://zulors.com/messenger/inbox` একটি নতুন browser session-কে `https://zulors.com/auth/login`-এ পাঠিয়েছে। তাই ব্যবহারকারীর authenticated production session-এ click latency, বাস্তব message delivery, CDN response, push notification, microphone বা দুই ডিভাইসের call quality মাপা হয়নি। কোনো বাস্তব ব্যবহারকারীকে test message পাঠানো হয়নি।

দেওয়া screenshot-এর ডান পাশের খালি জায়গাটি conversation নির্বাচন না করার welcome state; সেটিকে failed conversation render-এর প্রমাণ ধরা হয়নি।

অগ্রাধিকার: **P1** = আগে ঠিক করা দরকার; ভুল recipient, অননুমোদিত পরিবর্তন, history হারানো বা প্রধান প্রবাহে বাধা। **P2** = reliability, click response বা usability সমস্যা। **P3** = product feature বা polish। “কোডে নিশ্চিত” মানে সংশ্লিষ্ট আচরণ source-এ আছে; production-এ কতবার ঘটছে তার পরিমাপ নয়।

**সবার আগে ঠিক করার বিষয়গুলো**

**M01 · P1 · কিউতে থাকা text ভুল চ্যাটে চলে যেতে পারে — desktop/mobile উভয়ে স্থানীয়ভাবে পুনরুৎপাদিত।**

A চ্যাটের দুইটি pending message flush করার সময় প্রথমটির response আসার আগে B চ্যাটে গেলে, দ্বিতীয়টির জন্য `sendMessage()` নতুন active `this.chatId` দিয়ে outbox entry তৈরি করে। HTTP payload-এ আবার পুরোনো `messageData.chat_id` থাকে। দ্বিতীয় request সাময়িকভাবে ব্যর্থ হলে entry-টি B-এর কিউতে থেকে যায়; পরে B-এর queue flush হলে A-এর লেখা B-কে পাঠানোর request হয়। পরীক্ষায় request recipient-এর ক্রম ছিল `A → A → B`, শেষ দুইটিতে একই A-এর লেখা।

প্রমাণ: [desktop flush](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L226), [desktop send](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L558), [mobile flush](../resources/js/spa/apps/mobile/store/chats/chat.store.js#L250), [mobile send](../resources/js/spa/apps/mobile/store/chats/chat.store.js#L578)।

করণীয়: message-এর স্থির recipient থেকে queue, optimistic bubble, request ও acknowledgement-এর chat identity নিতে হবে। প্রতিটি awaited iteration-এর পর active conversation বদলেছে কি না পরীক্ষা এবং UID অনুযায়ী একটিমাত্র send চালু রাখার ব্যবস্থা দরকার।

**M02 · P1 · Block করার পরও existing conversation-এর text API মেসেজ গ্রহণ করে — isolated PHP পরীক্ষায় নিশ্চিত।**

চ্যাটের details endpoint block state `true` দেখালেও সাধারণ `sendMessage()` শুধু membership যাচাই করে; recipient-এর block/privacy policy পুনরায় যাচাই করে না। স্থানীয় blocked conversation-এ send response ছিল HTTP 200। পুরোনো খোলা tab বা stale UI থেকেও এমন request আসতে পারে। Media publication finalizer-এ recipient policy পরীক্ষা আছে; সাধারণ text path-এ একই নিয়ম নেই।

প্রমাণ: [sendMessage](../app/Http/Controllers/Api/User/Chat/ChatController.php#L1166), [media recipient policy](../app/Services/Media/Publication/PublicationFinalizer.php#L477)।

করণীয়: text, location, launcher, forwarding ও media-তে একটি অভিন্ন contact policy ব্যবহার; send ও delayed delivery-তে প্রয়োজনীয় policy পরীক্ষা।

**M03 · P1 · Conversation-এর বাইরের ব্যবহারকারী private message-এ reaction যোগ করতে পারে — isolated PHP পরীক্ষায় নিশ্চিত।**

Reaction endpoint `Message::find()` দিয়ে message নেয়, কিন্তু actor সেই conversation-এর participant কি না পরীক্ষা করে না। স্থানীয় তৃতীয় test account-এর reaction request HTTP 200 হয়েছে। এটি private message-এর content পড়া প্রমাণ করে না; অননুমোদিত পরিবর্তনের সমস্যা প্রমাণ করে।

প্রমাণ: [addReaction](../app/Http/Controllers/Api/User/Chat/ChatController.php#L2193), [ReactionService](../app/Services/Reaction/ReactionService.php#L36)।

করণীয়: actor-এর accessible conversation-এর মধ্যে message খোঁজা; hidden/deleted message ও block policy যাচাই করা।

**M04 · P1 · Group ছাড়লে নিজের message-এর সঙ্গে অন্য সদস্যের reply-ও মুছে যায় — isolated PHP পরীক্ষায় নিশ্চিত।**

`leaveGroup()` সদস্যের পুরোনো messages hard-delete করে। `messages.parent_id`-তে cascade delete থাকার কারণে ওই messages-এর replies-ও মুছে যায়। পরীক্ষায় member-এর একটি message এবং owner-এর একটি reply ছিল; member leave করার পর মোট message `2 → 0`, owner-এর reply-ও আর ছিল না।

প্রমাণ: [leaveGroup](../app/Http/Controllers/Api/User/Chat/GroupController.php#L259), [message foreign keys](../database/migrations/2025_02_13_131121_create_messages_table.php#L21), [DeleteMessageAction](../app/Actions/Chat/DeleteMessageAction.php#L22)।

করণীয়: group leave থেকে history deletion আলাদা করা। প্রয়োজনীয় deletion-এ reply সংরক্ষণ করে parent tombstone/null করা; পুরোনো history ফেরাতে backup লাগতে পারে।

**Navigation, Send, history ও realtime-এর সমস্যা**

**M05 · P1 · Cache ছোট করা হলেও pagination cursor ঠিক হয় না — desktop browser-এ পুনরুৎপাদিত, mobile-এ একই ধরনের কোড।**

Desktop শেষ ১০০টি, mobile শেষ ৫০টি message cache করে; কিন্তু pagination থাকে আগের পুরো loaded history-এর। পরীক্ষায় ১–১৫০ লোড করে cache ফেরালে পাওয়া গেছে ৫১–১৫০, অথচ `hasMore=false`। ফলে ১–৫০ server-এ থাকলেও UI থেকে আর load করা যায় না। `hasMore=true` হলেও পুরোনো cursor মাঝখানের বাদ যাওয়া অংশ এড়িয়ে যেতে পারে।

প্রমাণ: [desktop cache](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L362), [mobile cache](../resources/js/spa/apps/mobile/store/chats/chat.store.js#L366)।

করণীয়: cache-এ রাখা প্রথম message অনুযায়ী cursor ও `hasMore` আবার নির্ধারণ; cache থেকে বাদ পড়া history-কে পুনরায় fetch করার উপযোগী রাখা।

**M06 · P1 · Desktop-এ chat বদলালেও আগের draft/reply থেকে যায় — browser-এ পুনরুৎপাদিত।**

Conversation pane একই component instance ব্যবহার করে। Media selection chat বদলালে clear হয়, কিন্তু text/replied message/retry state-এর জন্য chat অনুযায়ী draft ব্যবস্থা নেই। পরীক্ষায় B খুলেও A-এর draft এবং parent ID রয়ে গেছে। A-এর send পরে fail করলে B-এর খালি input-এ A-এর লেখা ফেরত এসেছে। সাধারণ text ভুল recipient-কে পাঠানোর সম্ভাবনা; reply হলে পুরোনো parent-এর কারণে server error-ও হতে পারে।

প্রমাণ: [component key](../resources/js/spa/apps/desktop/views/messenger/MessengerIndex.vue#L8), [composer state](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L159), [late error restoration](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L342)।

করণীয়: chat ID অনুযায়ী draft/reply সংরক্ষণ এবং async response-এর আগে captured chat ID পরীক্ষা।

**M07 · P2 · প্রথম Send-এর response না আসা পর্যন্ত দ্বিতীয় আলাদা message পাঠানো যায় না — browser-এ নিশ্চিত।**

Input খালি হয়ে গেলেও `isSubmitting` পুরো network request জুড়ে true থাকে। ব্যবহারকারী দ্বিতীয় লেখা লিখতে পারেন, কিন্তু Send নিষ্ক্রিয় বা handler আগেই return করে। Synthetic delayed send-এ দ্বিতীয় distinct message দিয়েও মোট request ছিল একটি। দুর্বল নেটওয়ার্কে এটি “ক্লিক কাজ করছে না” মনে হবে।

প্রমাণ: [desktop submit](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L317), [mobile submit](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatEditor.vue#L341)।

করণীয়: প্রতি message-এর নিজস্ব identity/status রেখে queue গ্রহণের পর composer ব্যবহারযোগ্য করা; duplicate click ঠেকাতে পুরো composer-কে network সময় ধরে আটকে না রাখা।

**M08 · P2 · Text/control API-তে নির্দিষ্ট timeout নেই — কোডে নিশ্চিত।**

Shared Axios instance বা native API wrapper-এ finite timeout নেই। Axios-এর default timeout শূন্য; ঝুলে থাকা request Send, chat load বা control state দীর্ঘসময় আটকে রাখতে পারে। R2 upload part-এর আলাদা timeout আছে, তাই এটি সব upload request-এর দাবি নয়।

প্রমাণ: [Axios instance](../resources/js/spa/kernel/services/axios/index.js#L124), [API wrapper](../resources/js/spa/kernel/services/api-client/native/index.js#L14)।

করণীয়: request class অনুযায়ী timeout, cancellation এবং idempotent retry; network-এ আটকে থাকলে স্পষ্ট pending/retry অবস্থা।

**M09 · P2 · না দেখেও Seen হয়ে যেতে পারে — কোডে নিশ্চিত।**

Message event পেলে ও chat refresh/load শেষ হলে read API ডাকা হয়; bubble viewport-এ পড়েছে কি না পরীক্ষা নেই। Desktop periodic refresh-এ hidden tab guard-ও নেই। Server client-এর visible message ID নেয় না, conversation-এর সর্বশেষ message read করে দেয়। পুরোনো notification-এর message পড়লেও পরের অদেখা messages read হতে পারে।

প্রমাণ: [desktop realtime callback](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L443), [desktop refresh](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L533), [markAsRead](../app/Http/Controllers/Api/User/Chat/ChatController.php#L501)।

করণীয়: active/visible document এবং viewport-এ দেখা সর্বোচ্চ message ID অনুযায়ী monotonic read update।

**M10 · P2 · Group delivery/Seen-এর প্রয়োজনীয় participant data ফেরত আসে না — PHP পরীক্ষায় নিশ্চিত।**

`getChatData()` direct chat-এর জন্য receipt participants ভরে, group-এর জন্য তালিকাটি খালি রাখে। UI `otherParticipants` থেকে delivered/Seen হিসাব করে। পরীক্ষায় group member count ২, receipt participants ০ ছিল।

প্রমাণ: [chat details](../app/Http/Controllers/Api/User/Chat/ChatController.php#L1048), [receipt UI](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatMessage.vue#L341)।

করণীয়: group receipt data বা server-side receipt summary দেওয়া; “কারা দেখেছেন” প্রয়োজন হলে আলাদা participant view।

**M11 · P2 · Delete/search/unread ব্যর্থতাকে UI সফল বা empty state হিসেবে দেখাতে পারে — browser-এ পুনরুৎপাদিত।**

Delete-এর catch error propagate করে না; caller এরপর success toast দেখায়। Synthetic HTTP 500-এর পর delete promise fulfilled হয়েছে। Desktop search HTTP 500-তে `{chats:[], users:[]}` ফেরায়, ফলে search panel-এর error handler কার্যকর হয় না। Unread fetch fail হলে count শূন্য হয়। ব্যবহারকারী ভুল সিদ্ধান্ত পান।

প্রমাণ: [delete store](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L870), [success toast](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L739), [search error](../resources/js/spa/apps/desktop/store/chats/inbox.store.js#L603), [unread error](../resources/js/spa/apps/desktop/store/chats/inbox.store.js#L339)।

করণীয়: failure, empty result ও stale cached result আলাদা state; success কেবল acknowledged success-এর পরে।

**M12 · P2 · “Delete for me” করলেও shared link preview globally মুছে যায় — কোডে নিশ্চিত।**

Local hide ও global delete branch শেষ হওয়ার পরে `linkSnapshot()->delete()` নিঃশর্ত চলে। একজনের নিজের জন্য message লুকানোর ফলে অন্যদের server-fetched link preview-ও হারাতে পারে।

প্রমাণ: [deleteMessage](../app/Http/Controllers/Api/User/Chat/ChatController.php#L2239)।

করণীয়: local hide-এ message-এর shared relation অক্ষত রাখা; global cleanup শুধু global deletion-এ।

**M13 · P2 · Clear/Delete-এর পুরোনো response নতুন active chat-এর UI বদলাতে পারে — কোডে নিশ্চিত।**

`clearChatConversation()`/`deleteChat()` request পাঠানোর সময়কার target আলাদা ধরে response-এ যাচাই করে না; mutable `state.chatId` এবং বর্তমান message list ব্যবহার করে। Request চলাকালে A থেকে B-তে গেলে A-এর response B-এর visible list পরিষ্কার বা inbox থেকে B সরাতে পারে। এটি B-এর server history delete হওয়ার প্রমাণ নয়; ভুল local state mutation।

প্রমাণ: [clear/delete actions](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L917)।

করণীয়: request-এর শুরুতে target chat ধরে তার cache/list আপডেট করা; active chat মিলে গেলেই current pane বদলানো।

**M14 · P2 · Pending text-এর সম্পূর্ণ retry/cancel flow নেই — কোডে নিশ্চিত।**

Temporary error-এ queued text থাকে, কিন্তু flush মূলত route load ও browser `online` event-এ হয়। HTTP 503 সেরে গেলেও browser যদি online-ই থাকে, একই conversation-এ স্বয়ংক্রিয় retry scheduler নেই। Pending text-এর bubble actions-ও বন্ধ; media-এর মতো Retry/Cancel control নেই।

প্রমাণ: [text flush](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L226), [online handler](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L573), [pending bubble controls](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatMessage.vue#L134)।

করণীয়: bounded backoff, server retry timing, queued text-এর স্পষ্ট Retry/Cancel এবং sending/queued/failed পার্থক্য।

**M15 · P2 · Text outbox-এর limit পেরোলে পুরোনো unsent messages নীরবে বাদ পড়ে — কোডে নিশ্চিত।**

সর্বোচ্চ ১০০টি pending message রাখা হয়; `slice(-100)` পুরোনো entry ফেলে দেয়। ৩০ দিনের বেশি entry read-এর সময়ও বাদ পড়ে। UI-তে limit বা expiration-এর আলাদা ব্যাখ্যা নেই।

প্রমাণ: [text outbox](../resources/js/spa/kernel/services/chat/text-outbox.js#L1)।

করণীয়: limit-এ নতুন send আটকানো বা ব্যবহারকারীকে সিদ্ধান্ত দিতে হবে; existing unsent entry নীরবে সরানো যাবে না।

**M16 · P2 · পুরোনো media/realtime update inbox-এর নতুন preview-কে সরিয়ে দেয় — browser-এ নিশ্চিত।**

`updateChatFromMessage()` প্রায় সব message-এর জন্য `last_message_id` overwrite, time `0s` এবং row উপরে নেয়। পরীক্ষায় existing last ID ২০০-তে পুরোনো ID ১০০ update দিলে last ID হয়েছে ১০০। Media ready/reconciliation-এর দেরি হওয়া update-এ ভুল preview/order দেখা যেতে পারে।

প্রমাণ: [inbox update](../resources/js/spa/apps/desktop/store/chats/inbox.store.js#L450)।

করণীয়: canonical message ordering দিয়ে newer/equal/older event আলাদা করা; পুরোনো media state update-এ chat-এর last activity না বদলানো।

**M17 · P2 · Refresh-এর merge পুরোনো hidden messages সরাতে পারে না — কোডে নিশ্চিত।**

Latest response current array-এর সঙ্গে merge হয়; response-এ অনুপস্থিত message remove হয় না। একই account-এর অন্য tab/device-এ “delete for me” হওয়া cached message refresh-এর পরও থেকে যেতে পারে। নিজের local delete-এর cache update হয়; সমস্যাটি অন্য session-এর deletion reconcile করা নিয়ে।

প্রমাণ: [messages refresh merge](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L517), [merge helper](../resources/js/spa/kernel/helpers/chat/message-identity.js#L110)।

করণীয়: per-viewer hidden/deleted tombstone বা change cursor; overlap window-এর authoritative reconciliation।

**M18 · P2 · Notification jump/reconnect-এর মাঝের history বাদ পড়তে পারে — কোডে নিশ্চিত।**

Around-message response-এর `has_more_newer` store-এ রাখা হয়, কিন্তু newer-page fetch path নেই। পুরোনো notification window ও latest ৩০টি message merge করলে মাঝের interval পূরণ করার ব্যবস্থা নেই। একইভাবে disconnected থাকা অবস্থায় ৩০টির বেশি message এলে latest page fetch দিয়েই সব gap পূরণ হয় না।

প্রমাণ: [around-message API](../app/Http/Controllers/Api/User/Chat/ChatController.php#L656), [client pagination](../resources/js/spa/apps/desktop/store/chats/chat.store.js#L477), [target jump](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L603)।

করণীয়: before/after cursor, missed-message catch-up এবং newest-এ ফেরার সুস্পষ্ট পথ।

**M19 · P2 · বড় inbox/history-তে click ও scroll ধীর হওয়ার কোডগত কারণ আছে — latency মাপা হয়নি।**

Desktop inbox pagination parameter ছাড়া `chats` নেয়; server তখন সব chats ফেরায়। Conversation-এর loaded messages সব `v-for` দিয়ে render হয়; এই pane-এ virtualization ব্যবহার করা হয়নি। Message/progress পরিবর্তনে synchronous localStorage serialization-ও হয়। অনেক chat/media থাকলে request payload, DOM এবং main-thread কাজ বাড়ে।

প্রমাণ: [desktop inbox fetch](../resources/js/spa/apps/desktop/store/chats/inbox.store.js#L284), [unpaginated API](../app/Http/Controllers/Api/User/Chat/ChatController.php#L331), [message rendering](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L27), [cache writes](../resources/js/spa/kernel/services/cache/messenger-cache.js#L72)।

করণীয়: বিদ্যমান cursor API desktop-এ ব্যবহার, দীর্ঘ history-তে windowed rendering, cache write coalescing/IndexedDB এবং realistic account দিয়ে performance measurement।

**M20 · P2 · Text send response-এর আগে synchronous broadcast/notification কাজ হয় — কোডে নিশ্চিত।**

`MessageReceivedEvent` হলো `ShouldBroadcastNow`; send controller response দেওয়ার আগে broadcast এবং recipient notification loop চালায়। বড় group বা ধীর broadcast transport Send lock-এর সময় বাড়াতে পারে। Actual production delay কত তা অমাপা।

প্রমাণ: [notifyChatParticipants](../app/Http/Controllers/Api/User/Chat/ChatController.php#L239), [synchronous event](../app/Events/User/Chat/MessageReceivedEvent.php#L27), [send sequence](../app/Http/Controllers/Api/User/Chat/ChatController.php#L1292)।

করণীয়: message commit/acknowledgement-এর সঙ্গে durable event delivery যুক্ত করা এবং external transport সময় থেকে composer readiness আলাদা করা। Media publication-এ durable event ব্যবস্থা আছে; সেই নকশার সঙ্গে সামঞ্জস্য দেখা যেতে পারে।

**Composer, ছবি, ভিডিও ও voice-এর ঘাটতি**

**M21 · P2 · সাধারণ composer-এ ২২০০ অক্ষরের সীমা আগে বোঝানো হয় না — কোডে নিশ্চিত।**

Server text/caption max ২২০০, কিন্তু সাধারণ textarea-তে maxlength, counter বা client validation নেই। দীর্ঘ লেখা লিখে Send-এর পরেই error আসে। Media viewer reply input-এ limit আছে; সাধারণ composer-এ সমতা নেই।

প্রমাণ: [server limit](../config/chat.php#L114), [desktop textarea](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L29), [mobile textarea](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatEditor.vue#L24)।

করণীয়: একই runtime validation rule, অক্ষরসংখ্যা ও আগাম ব্যাখ্যা; error-এ লেখা অক্ষত রাখা।

**M22 · P2 · লেখা শুরু করলে ছবি/video/file attach করা কঠিন হয় — browser-এ নিশ্চিত।**

`hasTyped` true হলে বেশির ভাগ attachment controls-এর বদলে শুধু Send দেখানো হয়। Desktop পরীক্ষায় draft থাকা অবস্থায় image ও more-attachment button-এর সংখ্যা ছিল শূন্য। Caption আগে লিখে পরে file বাছাই করার স্বাভাবিক প্রবাহ বাধাগ্রস্ত।

প্রমাণ: [desktop controls](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L38), [mobile controls](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatEditor.vue#L33)।

করণীয়: লেখা থাকলেও একটি স্থায়ী attachment entry রাখা।

**M23 · P2 · Chat-এ একবারে একটির বেশি attachment রাখা যায় না — কোডে নিশ্চিত।**

File input-এ `multiple` নেই। Chat selection-এ পরের file এলে আগের selection clear হয়। Backend finalizer-ও chat-এর জন্য এক item মঞ্জুর করে। শুধু frontend-এ multiple যোগ করলে হবে না; পুরো path-এর সীমা।

প্রমাণ: [selection clear](../resources/js/spa/kernel/vue/composables/media-publication/index.js#L22), [file inputs](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L74), [finalizer item limit](../app/Services/Media/Publication/PublicationFinalizer.php#L75)।

করণীয়: batch of separate messages অথবা album-এর স্পষ্ট product design এবং server contract।

**M24 · P2/P3 · Format support ও attachment entry অসম্পূর্ণ — কোডে নিশ্চিত।**

নতুন chat image picker JPEG/PNG/WebP নেয়; GIF ও HEIC/HEIF নেয় না, অথচ পুরোনো chat config-এ এগুলো দেখা যায়। Video picker-এর visible accept list backend-এর চেয়ে ছোট। Audio file upload-এর আলাদা UI নেই; মূলত recorded voice-এর পথ। Desktop clipboard image paste ও drag/drop handler এই composer-এ নেই। Video recorder component ও send handler আছে, কিন্তু স্বাভাবিক composer-এ সেটি খোলার button নেই।

প্রমাণ: [picker controls](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L41), [type inference](../resources/js/spa/kernel/services/media/publications/selection.js#L47), [legacy formats](../config/chat.php#L15)।

করণীয়: বাস্তবে সমর্থিত format ব্যবহারকারীকে দেখানো; HEIC conversion/GIF policy নির্ধারণ; প্রয়োজন অনুযায়ী audio upload, paste/drop ও record-video entry দেওয়া। Unsupported format-কে সফলভাবে সমর্থিত বলা যাবে না।

**M25 · P2 · বড় file নির্বাচনেই memory ও অপেক্ষার চাপ হয় — কোডে নিশ্চিত, device memory মাপা হয়নি।**

Browser file `arrayBuffer()` দিয়ে সম্পূর্ণ পড়ে নতুন File বানায়, পরে durable storage-এ রাখে। Android picker permission ধরে রাখার যুক্তিসংগত উদ্দেশ্য আছে, কিন্তু সব browser/file-এর জন্য একই খরচ হয়। Selection চললে send/pick handler return করে; আলাদা visible “Preparing attachment” state নেই। Size limit-এর পূর্ণ server validation আরও পরে হয়।

প্রমাণ: [file materialization](../resources/js/spa/kernel/services/media/publications/selection.js#L141), [selecting guard](../resources/js/spa/kernel/vue/composables/media-publication/index.js#L22), [submit guard](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L317)।

করণীয়: file size আগে পরীক্ষা, যেখানে দরকার সেখানেই permission-safe copy, বড় file-এর memory strategy এবং selection progress/cancel feedback।

**M26 · P2 · Media enqueue চলাকালে নতুন লেখা মুছে যেতে পারে — কোডে নিশ্চিত।**

Submit-এর শুরুতে caption snapshot নেওয়া হয়; textarea editable থাকে। IndexedDB/native queue acknowledgement আসার পরে বর্তমান `content.value=''` করা হয়, সেটি এখনও submitted caption কি না দেখা হয় না। ধীর storage-এ এই সময় নতুন লেখা লিখলে তা হারাতে পারে।

প্রমাণ: [media submit](../resources/js/spa/kernel/vue/composables/media-publication/index.js#L106)।

করণীয়: snapshot-এর সঙ্গে বর্তমান input মিললে তবেই clear, অথবা queue ownership বদলের আগে input lifecycle নির্ধারণ।

**M27 · P1/P2 · Chat video-র receiver compatibility নিশ্চিত করা নেই — কোডগত ঝুঁকি; cross-device playback পরীক্ষা বাকি।**

Browser preparation video original-ই রাখে। Publication finalizer canonical H.264/AAC processing শুধু post/story-এর জন্য চালায়; chat video original URL-ই native `<video>`-তে খোলে। MOV/HEVC/অন্য container-এর file upload সফল হলেও সব receiver browser-এ playback নিশ্চিত হয় না। একটি নির্দিষ্ট production video-র playback failure এখানে দাবি করা হচ্ছে না।

প্রমাণ: [video preparation](../resources/js/spa/kernel/services/media/prepare-media-file.js#L13), [canonical processing scope](../app/Services/Media/Publication/PublicationFinalizer.php#L110), [viewer video](../resources/js/spa/kernel/vue/components/chat/ChatMediaViewer.vue#L37)।

করণীয়: compatibility probe/fallback transcode বা unsupported codec-এর পরিষ্কার নির্দেশনা; iPhone-to-Android ও Chrome/Safari matrix-এ বাস্তব file পরীক্ষা।

**M28 · P2 · Image thumbnail fail হলে bubble নিজে fallback করে না — কোডে নিশ্চিত।**

Thumbnail/source image error-এ `imageFailed=true` হয় এবং card placeholder দেখায়। Thumbnail fail হলেও available original source দিয়ে card আবার চেষ্টা করে না; inline error/retry label-ও নেই। Full viewer-এ retry আছে, তাই viewer ও bubble-এর আচরণ আলাদা।

প্রমাণ: [ChatMediaCard](../resources/js/spa/kernel/vue/components/chat/ChatMediaCard.vue#L11)।

করণীয়: thumbnail → original fallback, broken-media ব্যাখ্যা ও retry; permanent failure-এ অসীম spinner না দেখানো।

**M29 · P2 · Voice send failure recovery অসম্পূর্ণ; duration limit-এ একটি race আছে — কোডে শনাক্ত, বাস্তব recorder পরীক্ষা বাকি।**

`sendAudio()` recorder UI আগে বন্ধ করে, কিন্তু selection-এর rejected promise সামলানোর catch/finally নেই। Permission/capability/storage failure-এ voice draft recovery ভালোভাবে সংজ্ঞায়িত নয়। Recorder-এর max-duration timer আগে `stopRecording()` করে; component-এর elapsed watcher তখন `finalizeRecording()` ডাকতে পারে। Recorder inactive কিন্তু `onstop` এখনও blob না বানালে function null ফেরায়। এই race বাস্তব ডিভাইসে আলাদা যাচাই দরকার।

প্রমাণ: [desktop voice send](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L376), [mobile voice send](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatEditor.vue#L534), [recorder timer/finalize](../resources/js/spa/kernel/vue/composables/record/audio-recorder.js#L195), [elapsed watcher](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/form/AudioRecorder.vue#L115)।

করণীয়: inactive হলেও চলমান finalize promise await করা, error state এবং recording পুনরুদ্ধার; send-এর আগে play/delete preview দেওয়া যেতে পারে।

**M30 · P2 · Reply-তে মূল message খুঁজে পাওয়ার flow অসম্পূর্ণ — কোডে নিশ্চিত।**

শুধু image/video reply preview clickable। Jump helper কেবল ইতিমধ্যে DOM-এ থাকা parent খোঁজে; পুরোনো parent আনতে around-message API ব্যবহার করে না। Parent loaded না থাকলে click চুপচাপ return করে। Text reply-তে সেই jump button-ও নেই।

প্রমাণ: [reply click](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatMessage.vue#L19), [jump helper](../resources/js/spa/kernel/services/media/chat-media-presentation.js#L3)।

করণীয়: সব reply-কে parent fetch/jump/highlight-এর এক প্রবাহে আনা; unavailable parent হলে ব্যাখ্যা।

**বোঝা, খোঁজা ও ছোট স্ক্রিনে ব্যবহারের সমস্যা**

**M31 · P2 · প্রতিটি message-এর নির্দিষ্ট সময় ও readable delivery label অনুপস্থিত।**

Date separator আছে, কিন্তু ordinary bubble-এ আলাদা sent time নেই। Sent/delivered/Seen মূলত icon/color দিয়ে দেখানো; pending-এর কিছু aria label থাকলেও settled status-এর সমান ব্যাখ্যা নেই। “কখন পাঠিয়েছি, পৌঁছেছে নাকি দেখা হয়েছে” বোঝা কঠিন।

প্রমাণ: [desktop bubble](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatMessage.vue#L116), [mobile bubble](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatMessage.vue#L103)।

করণীয়: compact timestamp, tooltip/accessible status এবং group receipt details।

**M32 · P2 · নিচের নতুন messages-এ ফেরার control নেই।**

উপরে scroll করা অবস্থায় নতুন message এলে জোর করে নিচে না নামানোর ব্যবস্থা আছে। কিন্তু “নতুন Nটি message”, unread divider, বা jump-to-latest button নেই। ব্যবহারকারী arrival টের না পেতে পারেন বা নিজে দীর্ঘ scroll করতে হয়।

প্রমাণ: [desktop history UI](../resources/js/spa/apps/desktop/views/messenger/children/chat/MessengerChat.vue#L15), [mobile history UI](../resources/js/spa/apps/mobile/views/messenger/children/chat/MessengerChat.vue#L15)।

করণীয়: bottom affinity-এর সঙ্গে unread count/jump control যুক্ত করা।

**M33 · P2 · Inbox row-এর “Typing…” state live data পায় না।**

Desktop/mobile ChatItem-এ `typing.is_typing=false` তৈরি হয় এবং UI সেটি পড়ে, কিন্তু component-এ subscription/update নেই। Active conversation-এর typing controller আলাদা। Inbox-এ typing দেখানোর markup থাকলেও এই state নিজে বদলায় না।

প্রমাণ: [desktop ChatItem](../resources/js/spa/apps/desktop/views/messenger/history/parts/ChatItem.vue#L79), [mobile ChatItem](../resources/js/spa/apps/mobile/views/messenger/children/inbox/parts/ChatItem.vue#L70)।

করণীয়: shared inbox typing store/event subscription, TTL এবং route বদলের cleanup।

**M34 · P2 · Screenshot-এর “Online December, 2026” ধরনের লেখা বিভ্রান্তিকর।**

Last message না থাকলে inbox row `was_online_at`-এ conversation-এর last activity/created time বসায়; এটি ওই ব্যক্তির last seen নয়। Group-এর ক্ষেত্রেও এমন online ভাষা চলে আসে। Screenshot-এর default-avatar row-গুলোর অস্বাভাবিক status-এর সঙ্গে এই fallback মেলে।

প্রমাণ: [row fallback](../resources/js/spa/apps/desktop/views/messenger/history/parts/ChatItem.vue#L46), [activity source](../app/Http/Resources/User/Chat/ChatResource.php#L28)।

করণীয়: direct presence থেকে last seen, নতুন conversation-এ “এখনও কোনো মেসেজ নেই”, group-এ group-উপযোগী status।

**M35 · P2 · কিছু click control খুঁজে পাওয়া ও keyboard দিয়ে ব্যবহার কঠিন।**

Desktop message menu মূলত right-click-এ খোলে; দৃশ্যমান more/ellipsis button নেই। Hover controls-এর ভেতরের visibility class keyboard focus-এর সঙ্গে পুরোপুরি মেলে না। Mobile bubble-এ text selection বন্ধ এবং long-press menu-নির্ভর। Forward dialog-এ media viewer-এর মতো focus trap/Escape handling নেই।

প্রমাণ: [desktop controls](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatMessage.vue#L134), [mobile long-press](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatMessage.vue#L2), [forward dialog](../resources/js/spa/kernel/vue/components/chat/ForwardMessageDialog.vue#L1)।

করণীয়: discoverable message actions button, aria labels, focus-visible আচরণ, keyboard dismissal এবং touch-friendly copy flow।

**M36 · P2 · Narrow desktop composer প্রায় লেখার অযোগ্য — browser test-এ নিশ্চিত।**

Existing browser test-এ mobile layout-এর compact/multiline/keyboard-sized viewport checks পাস করেছে। Desktop composer-কে ৩২০px viewport-এ নিয়ে খালি করলে input-এর width হয়েছে ২০px; existing usability assertion fail করেছে। এটি mobile layout fail হওয়ার দাবি নয়; desktop mode/narrow window-এর edge case।

প্রমাণ: [composer sizing](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatForm.vue#L15), [browser regression](../tests/browser/chat-composer.mjs#L49)।

করণীয়: breakpoint অনুযায়ী controls overflow menu-তে নেওয়া এবং device-mode switching-এর সঙ্গে width response পরীক্ষা।

**M37 · P2/P3 · ভাষা, feedback ও tests-এর মধ্যে অসামঞ্জস্য আছে।**

Attachment labels, media upload states এবং অনেক error English hardcoded; Bengali locale-এর সঙ্গে মিশে যায়। Mobile text send-এ success sound request-এর আগেই বাজে। Mobile textarea-তে Enter-to-send handler নেই, কিন্তু staging test Enter দিয়েই mobile send আশা করে। একই test এমন `message-actions-dropdown` test ID খোঁজে যা বর্তমান bubble-এ নেই। তাই tests পাস করার সংখ্যা দিয়ে সব click flow covered বলা যায় না।

প্রমাণ: [mobile send feedback](../resources/js/spa/apps/mobile/views/messenger/children/chat/parts/ChatEditor.vue#L372), [media status strings](../resources/js/spa/kernel/vue/components/chat/PendingMediaActions.vue#L31), [staging expectations](../tests/browser/messenger-staging.spec.js#L60)।

করণীয়: locale key, queued/accepted/sent-এর আলাদা feedback, Enter-এর platform preference নির্ধারণ, বাস্তব control-ভিত্তিক staging tests এবং উপরের failure cases-এর regression coverage।

**যেসব সুবিধা reviewed Messenger flow-তে পাওয়া যায়নি; এগুলো product decision, সবগুলো bug নয়**

- Conversation-এর ভেতরের text search, ফল থেকে নির্দিষ্ট message-এ jump। Inbox search মূলত chat/user খোঁজে।
- Sent text edit ও edit history/edited indicator। Message resource-এ `can_edit=true` থাকলেও reviewed messenger route/UI-তে edit flow নেই।
- Shared photos/videos/files/links-এর এক জায়গার gallery এবং media viewer-এ previous/next navigation। বর্তমান viewer এক message খোলে।
- Conversation pin, starred/saved message এবং unread-only filter। প্রয়োজন হলে আলাদা scope হিসেবে যোগ করা উচিত।
- Voice record করে শোনার preview/pause/resume; বর্তমান recorder প্রধানত record/send/cancel flow।
- Video call ও group call। বর্তমান API audio call এবং direct chat-এর মধ্যে সীমিত; recorded video message আলাদা বিষয়।
- Forward করার সময় নতুন recipient খোঁজা, archived conversation সহজে পাওয়া এবং multiple destination। বর্তমান dialog দেওয়া chats list-এর ওপর single selection করে।

Feature evidence: [messenger routes](../routes/api/user/messenger.php#L17), [message permissions](../app/Http/Resources/User/Chat/MessageResource.php#L61), [chat info](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatInfo.vue#L1), [media viewer](../resources/js/spa/kernel/vue/components/chat/ChatMediaViewer.vue#L1), [forward dialog](../resources/js/spa/kernel/vue/components/chat/ForwardMessageDialog.vue#L77), [audio-only call validation](../app/Http/Controllers/Api/User/Chat/CallController.php#L173)।

**যে ব্যবস্থাগুলো ইতিমধ্যে আছে**

Optimistic text/media bubble, stable client UID দিয়ে duplicate reconciliation, viewer অনুযায়ী cache scope, persisted text outbox, older-message pagination, direct-chat read/delivered status, mute/block controls, reply/forward/reactions, resumable direct R2 upload, media Retry/Cancel, media viewer zoom/download/reply, image preview sizing এবং realtime reconnect refresh রয়েছে। এগুলো নতুন করে অনুপস্থিত feature হিসেবে গণনা করা হয়নি। মূল প্রয়োজন হলো বিভিন্ন path-এর identity, state ও failure handling এক নিয়মে আনা।

**যাচাইয়ের ফল**

| পরীক্ষা | ফল | সীমা |
| --- | --- | --- |
| নির্বাচিত ১০টি Messenger Node test file | ৩০/৩০ পাস | helper ও কিছু template/compile checks |
| Browser publication Node tests | ৩৫/৩৫ পাস | mocked transport/storage; বাস্তব R2 নয় |
| Chat backend feature tests | ২৭টির মধ্যে ২৬ পাস, ১ skipped | isolated temporary SQLite; skipped case পুরোনো video worker transcoding test |
| Media publication ও audio-call backend tests | ২৪২/২৪২ পাস | backend আচরণ; বাস্তব camera/mic/CDN বা দুই ডিভাইসের media quality নয় |
| অতিরিক্ত isolated PHP audit probes | ৩টি diagnostic test-এ ১৫ assertions | block send, outsider reaction, group receipts/leave-এর সমস্যাগুলো নিশ্চিত করার assertions |
| Existing composer browser regression | mobile checks পাস; narrow desktop assertion fail | desktop viewport ৩২০px-এ input ২০px |
| স্থানীয় browser probes | draft carryover, Send lock, late failure, cache gap, delete false success, stale preview, failed search নিশ্চিত | synthetic data; final fixture run-এ render error নেই |
| Outbox routing probes | desktop ও mobile দুইটিতেই A-এর message B-এর queue/request-এ গেছে | mocked network; আসল ব্যবহারকারীকে কোনো send নয় |
| Live URL read-only visit | login page-এ redirect | authenticated production audit হয়নি |

**বাকি runtime যাচাই**

নিচেরগুলো এখনো সমস্যা হিসেবে নিশ্চিত নয়; representative test accounts/devices দিয়ে যাচাই দরকার:

- প্রথম chat open, warm chat switch এবং message acknowledgement-এর median/p95 সময়; network waterfall ও long task।
- দুই account-এ actual text/image/video/audio send, recipient visibility, read/delivered, reconnect এবং multiple tab।
- iPhone HEVC/MOV, Android MP4/WebM, বড় portrait video, unsupported audio codec ও slow network playback।
- Signed URL/CDN expiry, CORS, document download response headers; cross-origin `download` attribute সব পরিস্থিতিতে যথেষ্ট কি না।
- Microphone permission denied, permission prompt চলাকালে navigation, ১২০ সেকেন্ড recording boundary, interrupted upload ও recovery।
- Native Android/iOS background push, locked-screen call, speaker/earpiece এবং দুই দিকের বাস্তব audio quality।

**কাজের প্রস্তাবিত ক্রম**

প্রথমে M01–M06-এর recipient/history/privacy সমস্যাগুলো। তারপর M07–M18-এর Send, error, read ও retry consistency। এরপর desktop list/history performance, attachment UX এবং playback compatibility। নতুন product features যোগ করার আগে এই state ও recovery সমস্যাগুলো ঠিক করলে বর্তমান messenger-ই অনেক বেশি নির্ভরযোগ্য হবে।

এই কাজের অংশ হিসেবে application source পরিবর্তন, branch switch, merge, push বা deploy করা হয়নি। এই report-ই workspace-এ যোগ করা deliverable; diagnostic harness ও ফল temporary directory-তে রাখা হয়েছে।
