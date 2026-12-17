# Zulors Audio Call — Full-screen Experience ও Implementation Plan

১৭ ডিসেম্বর ২০২৬ · `zulors-main` · `main` · Commit `03363ddc`

পূর্ববর্তী [সম্পূর্ণ audio call audit](audio-call-system-audit-bn.md)-এর উপর ভিত্তি করে এই পরিকল্পনায় incoming/outgoing call interface, notification delivery, boot/navigation, background call, audio controls ও ringtone behaviour নির্ধারণ করা হয়েছে। প্রথম release-এর scope দুইজনের audio call।

## ১. প্রস্তাবিত চূড়ান্ত experience

ব্যবহারকারীর দেওয়া প্রথম ছবিতে iPhone-এর system incoming-call UI এবং দ্বিতীয় ছবিতে app-এর চলমান outgoing call screen দেখা যাচ্ছে। Zulors-এ এই দুই ধরনের অভিজ্ঞতা দরকার। Android-এ OS-supported incoming notification ও দ্রুত native call screen থাকবে। Website-এ পুরো app viewport জুড়ে call screen থাকবে। উভয়ের visual design ও interaction Zulors-এর নিজস্ব পরিচয়ের সঙ্গে মিলবে।

**সেরা architecture হলো একটি call session-এর একাধিক presentation state এবং প্রতিটি device-এ একটিমাত্র media engine।** Android-এ native calling layer, website/PWA-তে global Vue call controller, আর ভবিষ্যৎ native iOS-এ CallKit-integrated calling layer ব্যবহার করা হবে। Laravel call session-এর authoritative state এবং Agora audio transport আগের audit অনুযায়ী চলবে।

প্রধান সিদ্ধান্তগুলো

- নতুন কল আসলে বা কল দিলে default expanded full-screen।
- Caller এবং receiver প্রত্যেকেই অপর পক্ষের Zulors display name ও profile photo দেখবে। Profile photo অনুপস্থিত হলে initials, নাম অনুপস্থিত হলে username।
- Speaker/output route, Volume, Mute, Chat, Minimize এবং End control থাকবে। Incoming অবস্থায় Accept, Decline, Chat ও Silence ring action থাকবে। Video control সরানো হবে।
- Call চলা অবস্থায় Chat-এ যাওয়া, Feed, Profile, Search বা Settings দেখা এবং আগের scroll/draft বজায় রাখা যাবে। একটি persistent call bar থাকবে, যেখান থেকে full-screen-এ ফেরা যাবে।
- Notification-এর body tap করলে verified call screen খুলবে। Accept action সরাসরি answer করবে এবং Connecting screen দেখাবে। Decline action ringing session শেষ করবে।
- Ring sound-এর behaviour ফোনের silent/vibrate/DND, ring volume এবং notification permission/channel settings অনুসরণ করবে। In-call voice volume আলাদাভাবে পরিচালিত হবে।
- End action দুজনের একই call session terminal করবে। UI, notification, ringtone, microphone, speaker focus, native service এবং call history একই lifecycle-এর সঙ্গে synchronized থাকবে।

## ২. Full-screen call design

নিচের তিনটি wireframe screen-এর তথ্য বিন্যাস বোঝায়। Layout Zulors-এর বর্তমান Messenger-এর **Mute notifications** card ও dialog-এর visual language অনুসরণ করবে। ১৪ নম্বর অংশে actual component, theme, font, icons, dimensions ও call-specific UI specification সংযুক্ত রয়েছে।

```text
 INCOMING CALL              OUTGOING CALL             CONNECTED CALL
 ┌───────────────────┐      ┌───────────────────┐     ┌───────────────────┐
 │    Zulors Audio   │      │ ⌄ Minimize  Chat  │     │ ⌄ Minimize  Chat  │
 │                   │      │                   │     │                   │
 │   Md Sumon Hossen │      │   Md Sumon Hossen │     │   Md Sumon Hossen │
 │   Incoming call   │      │     Ringing…      │     │       02:14       │
 │                   │      │                   │     │                   │
 │      ╭─────╮      │      │      ╭─────╮      │     │      ╭─────╮      │
 │      │Photo│      │      │      │Photo│      │     │      │Photo│      │
 │      ╰─────╯      │      │      ╰─────╯      │     │      ╰─────╯      │
 │                   │      │                   │     │                   │
 │                   │      │                   │     │  Speaker active   │
 │  Chat    Silence  │      │ Speaker Vol  Mute │     │ Speaker Vol  Mute │
 │                   │      │                   │     │                   │
 │  Decline  Accept  │      │      Cancel       │     │       End         │
 └───────────────────┘      └───────────────────┘     └───────────────────┘

 MINIMIZED ACTIVE CALL — available while browsing any Zulors page
 ┌────────────────────────────────────────────────────┐
 │ ●  Sumon Hossen    02:14     Mute   End   ↗ Open │
 └────────────────────────────────────────────────────┘
```

### Visual design specification

| Element | Design ও behaviour |
|---|---|
| Background | Messenger Information page-এর `bg-fill-fv` base surface এবং `bg-bg-pr` card/header surface। Light theme-এ clean white ও soft neutral fill, dark theme-এ existing dark palette। |
| Top controls | বামে minimize chevron, ডানে chat icon। Incoming screen-এর header-এ ছোট Zulors Audio label ও clear caller identity। Active call-এর route actionable। |
| Name | Top-center existing `text-title-1` (28px) ও `font-bold`। Long names gracefully wrap এবং accessible full name। Phone number-এর জায়গায় Zulors নাম। |
| Profile photo | Screen-এর মাঝামাঝি বড় 112–144px circular avatar, cached/placeholder দ্রুত render। Ringing state-এ restrained animation, reduced-motion preference respect। |
| Status | Name-এর নিচে status line। Caller-এর জন্য Calling, Ringing, Connecting, তারপর duration। Receiver-এর জন্য Incoming call, Connecting, duration। Network দুর্বল হলে সংক্ষিপ্ত reconnect/status। |
| Audio controls | নিচে `rounded-2xl` bordered tray-তে 3টি equal rounded rectangular tiles — Speaker, Volume, Mute। `rounded-lg` icon surface, Zulors line SVG, actual state icon ও visible label। Chat top action। |
| End/Accept/Decline | Existing `red-900` এবং `brand-900` theme accent সহ rounded card-style primary actions এবং readable neutral labels। Active call-এ End আলাদা row, ভুল tap কমাতে যথেষ্ট spacing। |
| Responsive | Mobile full viewport, safe area এবং dynamic screen height support, 320px narrow device ও landscape tested। Desktop-এ একই hierarchy সহ full app viewport, centered content ও wider spacing। |
| Accessibility | Minimum 48px touch target, keyboard navigation, screen reader labels, focus restoration, timer per second announce না করে meaningful status changes announce। |

Incoming screen-এ Chat action এই plan-এ call-কে compact ringing bar-এ রেখে conversation খুলবে। User বার থেকে Accept/Decline করতে পারবেন। চাইলে Silence ring action দিয়ে কেবল নিজের device-এর incoming ringtone বন্ধ করতে পারবেন। Decline করে message পাঠানোর option প্রয়োজনে স্পষ্ট `Decline and message` নামে যোগ করা যাবে।

### Call status এবং screen behaviour

| Server/media state | Caller screen | Receiver screen | Allowed controls |
|---|---|---|---|
| Start request pending | Calling… | — | Cancel, Minimize |
| Ringing created, delivery pending | Calling… | — | Cancel, Chat, Minimize |
| Receiver ring shown ACK | Ringing… | Incoming Zulors audio call | Caller Cancel/Chat, receiver Accept/Decline/Chat/Silence |
| Answer requested | Ringing… বা Connecting… | Connecting… | Cancel/End, Minimize, duplicate Accept disabled |
| Accepted, media negotiating | Connecting… | Connecting… | End, Chat, Speaker/route, desired Mute |
| Bidirectional media ready | 00:00 → timer | 00:00 → timer | Speaker, Volume, Mute, Chat, Minimize, End |
| Transport temporarily degraded | Reconnecting… + timer | Reconnecting… বা call timer | Active controls retained |
| Remote audio missing | Waiting for audio… | সংশ্লিষ্ট media status | Recovery automatically, End available |
| Declined / canceled / missed / busy / failed / ended | Specific final label | Matching final label | Auto-dismiss to prior valid screen, history update |

Caller ringback start হবে delivery/ringing confirmation অনুযায়ী। Incoming notification পৌঁছানোর আগেই peer-এর কাছে ring হচ্ছে ধরে নেওয়ার প্রয়োজন নেই। Call duration actual connected timestamp থেকে চলে, তাই slow permission/connecting period duration-এ ঢুকবে না।

## ৩. Full-screen, mini call এবং background-এর সম্পর্ক

```mermaid
flowchart TD
    I[Incoming invite or outgoing call] --> F[Expanded full-screen call]
    F -->|Minimize or Chat| M[Persistent call bar]
    M -->|Open| F
    M -->|Browse or chat| M
    F -->|App background| O[OS ongoing call notification]
    M -->|App background| O
    O -->|Tap return to call| F
    F -->|End| E[Terminal call state]
    M -->|End| E
    O -->|Hang up| E
    E --> R[Return to previous page or call history]
```

Presentation state (`expanded`, `minimized`, `system notification`) এবং actual media/lifecycle state আলাদাভাবে পরিচালনা হবে। Call UUID, mute, actual route, timer এবং network state একই থাকবে।

- **Back/Minimize:** Full-screen থেকে আগের page দেখা যাবে। Call session চলবে। Android back button প্রথমে call screen minimize করবে। Desktop Escape অথবা minimize একই কাজ করবে।
- **Chat:** অপর পক্ষের existing private chat খুলবে, persistent call bar থাকবে। Message পাঠানো, পড়া, image দেখা যাবে। কলের microphone ব্যবহৃত হলে voice-message recording-এর conflict user-visible হবে।
- **Browse:** Feed, Profile, Reels, Search ও Settings navigate করা যাবে। Active call চলতে থাকলে autoplay media sound pause/mute করে voice communication prioritise করতে হবে। Call শেষে media playback user-এর preference অনুযায়ী restore হবে।
- **Open mini bar:** একই session-এর full-screen control ফিরে আসবে। Call শুরু থেকে duration, actual mute ও route preserved থাকবে।
- **Return after ending:** Caller তার মূল chat বা prior page-তে, receiver কল আসার আগের route-এ ফিরবে। Notification থেকে cold start হলে call history/chat sensible destination হবে। User-এর draft, scroll এবং navigation state সংরক্ষণ করতে হবে।
- **Interruptions:** Incoming cellular call, headset disconnection, network loss, alarm ও process recreation-এর সময় native manager current media state reconcile করবে। পুরোনো UI খোলার কারণে নতুন media join হবে না।

## ৪. কোন অবস্থায় কোথায় call notification দেখাবে

| Receiver-এর অবস্থা | Android app | Website / PWA |
|---|---|---|
| Messenger chat খোলা | Native full-screen incoming CallActivity, profile ও controls | Global full-viewport incoming call screen |
| Feed/Profile/অন্য page খোলা | একই native CallActivity আগের page-এর উপর | একই global screen, current route preserved |
| App minimized, phone unlocked বা অন্য app চালু | OS heads-up incoming CallStyle notification, Answer ও Decline, tap করলে call screen | Browser/OS Web Push notification, tap করলে existing client focus বা new call entry |
| Phone locked | OS policy ও permission অনুযায়ী native incoming full-screen intent অথবা lock-screen call notification | Supported installed PWA-তে system notification, user tap করলে call screen |
| App process cold start | FCM event থেকে native call notification/screen যত দ্রুত সম্ভব, WebView boot independent | Permission-enabled Web Push থেকে lightweight call deep link |
| User already talking | Existing call অক্ষুণ্ণ রেখে নতুন caller-কে busy response, initial scope-এ single active call | একই server/active-device busy rule |
| Ringing call expiry/cancel | Incoming sound, notification, call UI ও OS Connection immediately dismiss on authoritative state | Browser notification tag, ringing sound ও mini/full screen dismiss |
| App background during connected call | Native foreground service, ongoing CallStyle notification with End/return control | Browser-supported ongoing page media, visibility/resume reconciliation এবং return entry |

Android OS নিজের notification presentation নির্ধারণ করতে পারে। Unlocked device-এ heads-up দেখানো স্বাভাবিক। Android 14+ এ full-screen intent-এর eligibility এবং user permission check করতে হবে। অনুমতি unavailable হলে কার্যকর Answer/Decline সহ heads-up/lock-screen notification থাকবে। Website viewport full-screen CSS দিয়ে পাওয়া যাবে এবং browser chrome browser পরিচালনা করবে। Browser Fullscreen API-এর জন্য user activation প্রয়োজন। [Android time-sensitive notifications](https://developer.android.com/develop/ui/views/notifications/time-sensitive), [Android 14 full-screen intent](https://developer.android.com/about/versions/14/behavior-changes-14), [MDN Fullscreen API](https://developer.mozilla.org/en-US/docs/Web/API/Element/requestFullscreen)।

Force-stopped app, restricted background delivery, revoked notification permission, browser suspension ও disconnected device-এর জন্য delivery OS/browser/network-এর উপর নির্ভর করবে। Server ring expiry ও missed-call record যথাযথ থাকবে। User app পুনরায় খুললে active call state reconcile করতে হবে।

## ৫. Notification থেকে call screen, Answer ও Chat handoff

```mermaid
sequenceDiagram
    participant A as Caller
    participant S as Laravel call service
    participant D as Reverb / Push
    participant B as Receiver call controller
    participant E as Agora media
    A->>S: Start audio call
    S->>S: Create call UUID, participant, expiry, revision
    S-->>A: Ringing session
    S->>D: Incoming event + deadline
    D-->>B: Invite
    B->>S: Validate and acknowledge visible ringing
    S-->>A: Ringing confirmed
    B->>S: User accepts, device claimed
    S-->>A: Accepted
    S-->>B: Accepted
    Note over B: Dismiss incoming alert, keep call session
    A->>E: Join and publish audio
    B->>E: Join and publish audio
    E-->>A: Remote audio
    E-->>B: Remote audio
    A->>S: Media readiness
    B->>S: Media readiness
    S-->>A: Connected
    S-->>B: Connected
    B->>S: End call
    S-->>A: Final state
    S-->>B: Final state
```

### Receiver-side action contract

| Action | কী করবে |
|---|---|
| Notification body/Open | Current call UUID ও authenticated membership verify, active/valid call হলে full-screen show। User Accept tap করলে answer হবে। |
| Accept | Exact session ও expiry verify, microphone permission ও OS eligibility handle, atomic answer, incoming ringtone stop, connecting surface, media join, actual ready হলে timer। |
| Decline | শুধুমাত্র ringing call-এ idempotent decline, দ্রুত local alert stop, backend/remote caller notified। Already answered/ended হলে current state reconcile। |
| Chat / Message | Verified chat খুলবে, incoming compact bar অথবা ongoing bar visible থাকবে। Pending call state preserved। |
| Silence | শুধু ঐ device-এর ring sound/vibration থামাবে, ringing notification/Accept/Decline available থাকবে। |
| Ongoing notification tap | Existing native/browser active call session restore/expand। |
| Hang up | Exact call UUID end command, immediate local microphone/playback stop ও remote convergence, temporary network failure হলে durable retry। |
| Expired notification tap | Expired/missed status এবং appropriate chat/history দেখাবে। অন্য একটি নতুন call-এ পুরোনো action প্রয়োগ ঠেকাতে call UUID/expiry/version যাচাই। |

### Transport ও deduplication

1. Laravel `calls/start` response-এ UUID, chat UUID, display identity, server timestamps/expiry এবং media provider contract। Reverb private user event ও FCM/Web Push একই logical invite বহন করবে।
2. Push payload-এ short-lived call/action identity, caller name/avatar URL, issued/expires time, call revision, event type এবং notification tag। RTC token media-token API থেকে শুধু authorized participant device পাবে।
3. FCM high-priority event ও TTL ring deadline-এর সঙ্গে সামঞ্জস্য হবে। Retry deadline-aware। Push received/visible ACK caller-এর ring status ও latency telemetry-তে ব্যবহৃত হবে।
4. Foreground Reverb invite ও একই FCM invite UUID/revision/device অনুযায়ী dedupe। একটিমাত্র incoming screen, ringtone এবং OS connection তৈরি হবে। Duplicate notification body tap/result safe।
5. Answer হলে আলাদা `ring dismissed` event, terminal হলে আলাদা `call ended` event। Winning receiver device-এর active Agora session চলবে, অন্য receiver devices-এর ring বন্ধ হবে। Sender/receiver উভয়ে terminal event ও current state পাবে। পুরোনো APK-এর accepted cancel handler-এর সঙ্গে compatibility design প্রয়োজন।
6. Push decline/answer token replay প্রতিরোধ, one winning device, timeout state guard, missed call notification once এবং stale push tombstone। Call notification-এর tag stable call ID থেকে derive হবে।

বর্তমান Android incoming notification-এ FCM high priority এবং 40-second TTL আছে। Native show timeout 45-second, কিন্তু server expiry 40-second। Absolute expiry অনুযায়ী UI, notification এবং ringtone একই সময় শেষ করা হবে। [IncomingCallNotification.php](../app/Notifications/User/Call/IncomingCallNotification.php#L59), [ZulorsFirebaseMessagingService.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsFirebaseMessagingService.java#L131), [Firebase priority](https://firebase.google.com/docs/cloud-messaging/android-message-priority)।

## ৬. Android-এর native calling experience

আমার প্রস্তাব হলো একটি lightweight native audio `CallActivity` যোগ করা, যা foreground incoming, outgoing, connected এবং permitted lock-screen incoming-এর একই expanded surface হবে। Activity কেবল native session snapshot দেখাবে, controls পাঠাবে এবং minimize করলে আগের MainActivity/WebView ফেরত দেবে। Camera বা video-related UI যোগ করার প্রয়োজন নেই।

### কীভাবে existing Android architecture ব্যবহার করা হবে

| Existing file/layer | পরিবর্তনের পরিকল্পনা |
|---|---|
| [ZulorsCallSessionManager.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsCallSessionManager.java) | Native session owner হিসেবে HTTP answer/start/end, token, heartbeat, reconnect, ready, actual route, mute, terminal state এবং observable snapshot সম্পূর্ণ করা। |
| [NativeAgoraCallManager.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/NativeAgoraCallManager.java) | Agora engine একটিমাত্র থাকবে। Explicit call UUID/attempt generation gating, actual route callback, microphone and playout state, supported echo cancellation এবং audio cleanup। |
| Proposed `CallActivity` | Native UI, safe-area/edge-to-edge layout, caller avatar/name, Accept/Decline/Chat/Silence, Speaker/Volume/Mute/End, connection state ও timer। Existing native session-এর snapshot attach, configuration/recreation-safe। |
| [ZulorsTelecomCallManager.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsTelecomCallManager.java), [ZulorsTelecomConnection.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsTelecomConnection.java) | Incoming/outgoing self-managed Telecom calls, system answer/decline/disconnect, OS audio endpoints, remote accessories। Existing integration harden এবং Core-Telecom migration feasibility যাচাই। |
| [ZulorsFirebaseMessagingService.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsFirebaseMessagingService.java) | Incoming `CallStyle`, person name/avatar, immutable per-call PendingIntent, expired/duplicate handling, allowed full-screen intent, status-aware cancel। Older Android-এ compatible notification। |
| [ZulorsCallForegroundService.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsCallForegroundService.java) | Active call `CallStyle` notification, End এবং Return action, accurate call state, microphone foreground service lifecycle। Background media, wake lock cleanup। |
| [MainActivity.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java) | Native call bridge থেকে open/minimize/chat intent এবং active snapshot WebView-এ। Native audio control এক owner-এ আনা। General notifications cleanup থেকে live call notification বাদ। |
| [AndroidManifest.xml](../android/LocalAndroidPreview/AndroidManifest.xml) | Native CallActivity ও platform-specific incoming/ongoing notification, microphone/phoneCall permissions এবং full-screen intent eligibility handling। |

### Android foreground ও lock-screen flow

- User যখন Zulors-এ থাকেন, Reverb/FCM invite native call manager-এ পৌঁছাবে এবং process visible হলে CallActivity সামনে আসবে। Existing feed/chat WebView পিছনে থাকবে।
- App minimized বা অন্য app foreground হলে Android-এর incoming call notification যাবে। Unlocked screen-এ heads-up Answer/Decline। CallStyle notification tap করলে native call screen, explicit Answer করলে permission/server answer এবং Agora connection।
- Device locked থাকলে permitted high-priority call intent থেকে CallActivity show করতে হবে এবং OS security rules অনুসরণ করতে হবে। App-এর full-screen eligibility unavailable হলেও call notification actions থাকবে।
- Cold start notification-এর identity data দিয়ে native UI দ্রুত দেখাবে। Native status validation, authenticated answer/token ও SDK setup background-safe path-এ হবে। Feed বা Messenger JavaScript bundle load-এর জন্য call answer অপেক্ষা করবে না।
- Android 12+ system CallStyle native notification, older OS compatibility এবং Android 13+ notification permission ও Android 14+ full-screen eligibility যাচাই। Microphone foreground service শুরু করতে runtime permission ও Android background/while-in-use constraints মেনে user-visible answer path ব্যবহার। [Android CallStyle API](https://developer.android.com/reference/android/app/Notification.CallStyle), [Core-Telecom](https://developer.android.com/develop/connectivity/telecom/voip-app/telecom), [Foreground service types](https://developer.android.com/about/versions/14/changes/fgs-types-required)।

**বর্তমান কোডের একটি গুরুত্বপূর্ণ handoff defect।** MainActivity-র `clearZulorsNotifications()` app open/new intent/resume-এ upload ছাড়া সব active notification cancel করে। এর ফলে incoming বা ongoing call notification-ও সরানো হতে পারে। Screen open এবং actual answer/end state অনুযায়ী শুধুমাত্র relevant notification সরাতে হবে। [MainActivity.java:3590](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java#L3590)

Native app-এর WebView অংশ global mini call bar-এ native session snapshot ব্যবহার করবে। CallActivity Minimize হলে MainActivity-র পূর্বের scroll/route দেখাবে। Chat action verified `chat_id` দিয়ে app router-এ যাবে। Video SDK বা browser peer engine দ্বিতীয়বার join করার প্রয়োজন হবে না।

## ৭. Website / desktop / PWA implementation

### বর্তমান সীমাবদ্ধতা

`CallOverlay.vue`-তে hidden audio element ও fixed backdrop থাকলেও মূল UI 390px popup card। Mobile ও desktop Messenger layout component-এর ভিতরে mount করা হয় এবং unmount হলে audio element detach/pause হয়। Main page incoming notification store-এ route করলেও global call presenter নেই। [CallOverlay.vue](../resources/js/spa/kernel/vue/components/calls/CallOverlay.vue#L1), [mobile MessengerLayout.vue](../resources/js/spa/apps/mobile/layouts/MessengerLayout.vue#L18), [desktop ApplicationMessengerLayout.vue](../resources/js/spa/apps/desktop/layouts/ApplicationMessengerLayout.vue#L20), [mobile MainLayout.vue](../resources/js/spa/apps/mobile/layouts/ApplicationMainLayout.vue#L109)।

### Recommended website layout architecture

1. Mobile [ZulorsMobile.vue](../resources/js/spa/apps/mobile/bootstrap/boot/ZulorsMobile.vue#L1) ও desktop [ZulorsDesktop.vue](../resources/js/spa/apps/desktop/bootstrap/boot/ZulorsDesktop.vue#L1)-এর authenticated app root-এ একটি lazy-loaded global call host থাকবে। Main/Flat/Messenger/Story/editor layout বদলালেও host mounted থাকবে।
2. `create-call-store.js` lifecycle ও presentation state update করবে। একটি root-level persistent remote `<audio>` element media session-এর পুরো জীবনকালে থাকবে। Full-screen view/mini bar বদল শুধু UI update করবে।
3. Existing CallOverlay redesign pure presentation component হিসেবে। CSS fixed viewport, safe-area padding এবং Teleport/body-level stacking ব্যবহার। Main route-এর scroll position/draft preserved, modal stacking/focus ও Back/Escape actual call minimize করে। Logout/session change-এ safe current call cleanup।
4. User-এর private incoming-call channel listener global হবে। Layout-specific duplicate listeners remove করে normal notification routing preserve করতে হবে। Initial authenticated boot/resume/realtime reconnect-এ latest active call query (chat ID optional) থেকে missed invite/current call recover।
5. Web tab/device owner election, server-side accepted device ID, same-origin tab dedupe। Other tab active state display করতে পারবে এবং owning tab focus করতে পারবে। Active engine rejoin/transfer শুধু explicit or authorized recovery flow।
6. Mobile browser-এ physical audio routing support capability-dependent। `setSinkId`/device picker supported হলে user-selected output, unsupported হলে system default audio route ও OS volume controls ব্যবহার। WebRTC/Agora player single output, autoplay block হলে user-facing `Tap to enable audio`। [MDN output device](https://developer.mozilla.org/en-US/docs/Web/API/HTMLMediaElement/setSinkId), [MDN autoplay](https://developer.mozilla.org/en-US/docs/Web/Media/Guides/Autoplay)।

### Web Push এবং notification click

বর্তমান [service-worker.js](../public/pwa/service-worker.js#L651)-এ same-origin notification click, existing client focus, in-app navigation এবং নতুন window খোলার fallback আছে। পূর্ণ web push subscription এবং incoming call-specific push handler এখনও প্রয়োজন।

- User settings-এ call notifications enable করার সময় browser permission ও Push subscription register/revoke। HTTPS, service worker এবং supported browser capability check। Device-specific subscription server-এ persist।
- Foreground visible tab-এ global call screen এবং page ringer। Background browser/PWA-তে system notification priority/user permissions অনুযায়ী দেখানো হবে। একই visible invite থেকে duplicate alert আটকাতে service worker এবং browser call controller presence/dedup coordination।
- Notification body tap-এ service worker call intent dispatch করবে এবং existing in-app client focus করবে। Client ACK দেবে intent safely গ্রহণ/validate করার পরে। Cold start হলে lightweight call entry খুলবে।
- Supported browser notification actions-এ Answer/Decline। Answer action user-initiated intent হিসেবে page-এ পৌঁছাবে এবং explicit media permission/autoplay gesture প্রয়োজন হলে সেই screen দেখাবে। Decline action scoped credential দিয়ে server command করতে পারবে। Browser action support না থাকলে notification tap করে full-screen Accept/Decline।
- Push service worker call media চালাবে না। Browser page/foreground web app microphone এবং RTC session পরিচালনা করবে। Background tab suspend/discard হলে resume/recovery state থাকবে।
- Same-origin trusted deep link, authentication এবং call UUID validation, expired action terminal UI এবং per-call notification tag close। Call identity বা action token arbitrary URL navigation query-তে প্রকাশ করা যাবে না।

iOS/iPadOS Home Screen web apps-এ user interaction থেকে Web Push permission নেওয়া যায় এবং supported browser-গুলো notification click event দিয়ে existing client focus/new window খুলতে পারে। Browser capability ভিন্ন থাকায় buttons, sounds ও background delivery real-device test করা প্রয়োজন। [WebKit Web Push](https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/), [MDN notificationclick](https://developer.mozilla.org/en-US/docs/Web/API/ServiceWorkerGlobalScope/notificationclick_event), [MDN clients.openWindow](https://developer.mozilla.org/en-US/docs/Web/API/Clients/openWindow)।

## ৮. Notification tap-এর পরে boot ও page loading strategy

বর্তমানে FCM call URL `/messenger/c/{chat_uuid}?call={call_uuid}&intent=incoming` এবং existing mobile route bootstrap chat layout-এর সঙ্গে যুক্ত। Android MainActivity notification launch-এ WebView route navigate করে। App root-এর initial visual readiness ও deferred realtime startup-এর কারণে full Messenger/feed load-এর আগে call identity দেখানোর ব্যবস্থা প্রয়োজন। [Call push URL](../app/Notifications/User/Call/IncomingCallNotification.php#L62), [call bootstrap](../resources/js/spa/kernel/stores/calls/create-call-store.js#L349), [MainActivity notification navigation](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java#L3468), [mobile bootstrap](../resources/js/spa/apps/mobile/bootstrap/boot/ZulorsMobile.vue#L129)।

### Warm start

1. Notification/source event global session manager-এ call intent দেয়।
2. Current authenticated app root থেকে full-screen open হয়। URL/route পরিবর্তনের প্রয়োজন থাকলে Vue router navigation ব্যবহার। Feed reload বা splash show করার প্রয়োজন নেই।
3. Existing call snapshot current UUID/revision-এর সঙ্গে validate। Native engine active থাকলে UI attach।
4. Notification press যদি Chat হয়, prior page থেকে chat load হয় এবং mini call bar persist করে।

### Cold start

1. Android lightweight native call UI প্রথমে caller identity ও state দেখাবে। App boot parallel-এ চলবে। Website-এ lightweight authenticated SPA call entry route, প্রস্তাবিত `/messenger/call/{call_uuid}`, fallback-compatible legacy link থেকে একই intent resolver।
2. Call UUID parse ও syntax validation, authenticated user/session check, `calls/{call_uuid}` server request, expires/terminal/revision যাচাই। UI কারও microphone চালাবে কেবল explicit call start/answer-এর পরে।
3. Valid ringing call-এ available Accept/Decline। Already accepted/current device session হলে Connecting/ongoing snapshot। Terminal call-এ missed/ended state এবং Chat action।
4. App-এর home-feed preload, Reels/stories warmup এবং Messenger message history loading call UI/answer-এর critical path থেকে সরিয়ে defer করা হবে। Chat user tap করলে সেই chat route load।
5. Deep link one-time consume এবং route cleanup। Login প্রয়োজন হলে login শেষে bounded valid call intent resume, expiry আবার check। Failed call fetch retry within ring deadline। পুরোনো notification অন্য active call-কে reset করবে না।

### Proposed experience performance targets

Stable network ও authenticated warm app-এ backend invite receiver-এ পৌঁছানোর পর full-screen display p95 ≤500ms। Cold-start native call surface visible p95 ≤2s এবং lightweight browser call entry p95 ≤3s লক্ষ্য। Push delivery latency ও permission dialog waiting আলাদা measure হবে। Answer থেকে bidirectional media p95 ≤3s এবং incoming notification delivery p95 ≤3s stable-network target আগের audit অনুযায়ী। এগুলো project release targets, measured baseline Phase 0-তে নিতে হবে।

## ৯. Ringtone, vibration, Speaker, Volume এবং Mute

### Ringtone policy

| Phone state / setting | Incoming receiver experience |
|---|---|
| Ring mode, ringtone volume > 0 | Phone-selected ringtone, system call-notification sound policy অনুযায়ী loop/alert এবং allowed vibration |
| Vibrate mode | System-configured vibration, audible ring suppressed |
| Silent mode বা ring volume 0 | Sound suppressed, vibration OS preference অনুযায়ী |
| Do Not Disturb / Focus | System interruption policy যেভাবে অনুমতি দেয় সেভাবে alert। Visual notification available হলে দেখাবে |
| Zulors call notification disabled/silent channel | Settings ও OS permission সম্মান করবে। App visible থাকলে visual incoming state এবং user-controlled permitted ring experience |
| User Silence action/volume key silences ring | ঐ call-এর local ring থামবে। Accept/Decline available থাকবে এবং caller পর্যন্ত ringing state preserved |
| Answer/Decline/Cancel/Timeout | Recipient ring ও vibration promptly বন্ধ, caller ringback বন্ধ, ringtone audio focus release |

Android-এ `RingtoneManager` ও `USAGE_NOTIFICATION_RINGTONE`-এর existing foundation আছে, একই সময়ে FCM notification call ringtone সেট করে এবং Vue store নিজস্ব Web Audio ring tone fallback চালাতে পারে। Refactor-এ choose-one ringer policy হবে — background/locked incoming OS-managed alert বা Telecom-compatible native ringer, foreground native call manager coordinated ringtone। OS notification sound এবং native loop একই সময় duplicate budget পাবে না। Silent/DND/channel mute অবস্থায় generic web tone দিয়ে bypass করা যাবে না। [MainActivity.java](../android/LocalAndroidPreview/src/com/zulors/localpreview/MainActivity.java#L2812), [FCM ringtone](../android/LocalAndroidPreview/src/com/zulors/localpreview/ZulorsFirebaseMessagingService.java#L124), [JS ringing feedback](../resources/js/spa/kernel/stores/calls/create-call-store.js#L2865), [Android AudioAttributes](https://developer.android.com/reference/android/media/AudioAttributes), [Android AudioManager](https://developer.android.com/reference/android/media/AudioManager)।

Caller-এর ringback পৃথক low-level local tone। এটি receiver-এর microphone-এ বা Agora media stream-এ যাবে না। Receiver-এর actual ring shown state থেকে চালু, accepted/declined/expired/failure-এ বন্ধ। Web-এ media autoplay permission ও page lifecycle অনুযায়ী ringer বাজবে। Browser-এর system notification sound OS নিয়ন্ত্রণ করবে।

### Control behaviour

| Button | Expected behaviour |
|---|---|
| Speaker / Audio output | Android actual endpoint receiver ↔ loudspeaker, available headset/Bluetooth route picker। User chooses route, OS/Agora acknowledgement-এর পরে icon update। Browser supported output selection/display system default। |
| Volume | Android/iOS native-এ communication stream-এর hardware/system volume controls। Android Volume button system volume UI দেখাতে পারে। Browser-এ supported media element-এর remote playback volume slider, unavailable হলে OS volume guidance। User-selected amplification একবার apply হবে। |
| Mute | Local mic publish immediately muted/unmuted, button state confirmed by engine, peer indicator synchronized। Connecting stage-এ mute দিলে publish muted শুরু হবে। |
| Silence ring | Pending incoming alert-এর sound/vibration stop, mic state untouched। |
| Chat | Existing chat open while call owner persists। |
| End | Immediate local media release এবং idempotent server end, remote both-side terminal sync। |

Speaker route, volume এবং mute তিনটি স্বতন্ত্র controls। Speaker বোতাম দিয়ে ফোনের physical route পরিবর্তন এবং Volume দিয়ে শোনার level পরিবর্তন হবে। Mute দিয়ে নিজের microphone বন্ধ বা চালু করা হবে। Native route selection ও volume manipulation এক কেন্দ্রীভূত owner করবে, echo cancellation/AGC/gain tuning আগের audit-এর real-device quality plan অনুসরণ করবে।

## ১০. iOS-এর জন্য first screenshot-এর মতো system experience

বর্তমান repository-তে iOS native target plan আছে। iPhone-এ native incoming-call experience পেতে Swift Agora, CallKit `CXProvider` এবং PushKit VoIP notification integration করতে হবে। Incoming call report-এ caller-এর Zulors display name ব্যবহার করা হবে এবং system UI নিজে Answer/Decline presentation পরিচালনা করবে। Accepted call-এর expanded Zulors in-app screen একই design spec অনুসরণ করবে। System CallKit actions ও native Agora session manager থেকে timer, mute, route, end state sync হবে। OS controls-এর availability ও appearance iOS version/user settings দ্বারা নির্ধারিত।

VoIP PushKit দিয়ে incoming call report দ্রুত হবে, established signaling connection থেকে subsequent cancellation/end updates যাবে। Audio activation/interruption এবং system call sound/focus CallKit ও AVAudioSession-এর সঙ্গে coordinated থাকবে। [Apple PushKit](https://developer.apple.com/documentation/pushkit/responding-to-voip-notifications-from-pushkit), [Apple CallKit](https://developer.apple.com/documentation/callkit), [repository iOS plan](native-ios-audio-call-plan.md)।

## ১১. অন্যান্য messaging app-এর product behaviour থেকে সিদ্ধান্ত

WhatsApp-এর public voice call guidance-এ unlocked phone-এ incoming call pop-up/answer/decline এবং call চলাকালীন conversation-এ যাওয়ার সুবিধা বর্ণিত। X-এর public guide-এ DM থেকে call, incoming/missed notification, speaker, mute, end এবং caller permission settings রয়েছে। Zulors-এর proposed user flow এই established interaction patterns গ্রহণ করে। Instagram/Messenger-এর screenshot, public behaviour ও OS-supported calling surfaces design benchmark হিসেবে ধরা হবে। তাদের internal implementation ও private infrastructure সরাসরি পর্যবেক্ষণের সুযোগ নেই। [WhatsApp 1:1 voice call](https://faq.whatsapp.com/1153602608602452/?cms_platform=android), [X Audio and Video Calls](https://help.x.com/en/using-x/direct-messages/audio-video-calls)।

## ১২. Implementation-এর recommended order

| Phase | নির্দিষ্ট deliverable | Completion criteria |
|---|---|---|
| 0. Audit baseline | Existing call UI/media paths, current production non-secret configuration, design tokens, notification ingress timing, platform capabilities, existing QA baseline। | একই current call UUID দিয়ে দুই device-এর event timeline দেখা যায়। Existing audit-এর P0 dependencies agreed। |
| 1. Call contract ও global host | Authoritative state/device ownership, incoming vs terminal event split, durable signaling/end, current-call endpoint, global listener/audio host। Fix stale decline, premature connected, duplicate call ও stale cancel। | Call state monotonic। Route change/remount media engine recreate করে না। Older APK compatibility verified। |
| 2. Full-screen website UI | তিনটি full-screen presentation, mini bar, responsive design, actual route/mute/volume display, Chat এবং Back/Escape behaviour। | User-এর requested controls, no Video control, mobile ও desktop full viewport, name/avatar এবং history/scroll preserved। |
| 3. Android native call screen | Native CallActivity, Telecom actions, background-native media ownership, foreground/lock-screen incoming and ongoing CallStyle, ringer ownership, OS route/unmute/end। | App foreground, background, locked, cold start, notification Accept/Decline/Chat, native full-screen, minimized ongoing and either-side hangup pass। |
| 4. Website/PWA notification ও boot | Web Push subscription, call-specific worker event, notification actions, open/focus/handoff, lightweight `/messenger/call/{uuid}` route, expired and auth handling। | Existing tab reuse, fresh cold start, notification click fast render, stale links safe, tabs/devices dedupe, fallback to visible user action when browser needs permission। |
| 5. Audio quality ও device reliability | Previous full audit-এর audio health, actual two-way readiness, speaker/echo, native token renewal, ICE/Agora recovery, OS interruptions, telemetry ও physical-device tests। | Incoming to audio quality, background control, first greeting, volume and mute, no duplicate sound, cleanup ও weak network thresholds pass। |
| 6. iOS native | CallKit, PushKit, AVAudioSession, Swift Agora, same call contract ও Zulors custom in-app screen। | iPhone foreground/background/locked and Android/web calling interoperability। |

প্রথম release-এ Phase 1, 2, 3 এবং applicable Phase 4/5 acceptance gate পূরণ করে rollout। Initial UI development staging/feature flag-এর মাধ্যমে চালানো যাবে। Critical lifecycle fixes, especially Android accepted-cancel compatibility, পূরণ হওয়ার পরে expanded call UI enable হবে।

## ১৩. Release acceptance checklist

| Scenario | Expected result |
|---|---|
| Foreground user receives while Home/Feed/Reels/Settings | Call screen immediately visible with correct name/avatar and Accept/Decline। No double ring। |
| Incoming user taps Chat before answer | Actual chat opens, compact ring controls available, answer/decline still valid until expiry। |
| Caller starts via chat button | Full-screen Calling/Ringing, name/avatar, Speaker/Volume/Mute/Chat/Cancel। Timer begins after media-ready। |
| Accept via incoming screen or notification | One server answer, one media engine, ring stopped, connecting then both hear। |
| Notification body tap | Correct call screen visible without unintended answer, exact call ID validation। |
| App background, unlocked | Call heads-up or system notification action works where permitted। |
| Locked/cold app | Allowed system incoming presentation, native UI ready independent of feed boot, or working notification fallback। |
| Call while ring mode/vibrate/silent/DND | OS user preferences respected। Ringtone loudness follows ring volume। Silence action works। |
| Active volume buttons and route | Voice volume changes, actual Speaker/Earpiece/Bluetooth/Wired state correct। Wired/Bluetooth switching does not lose or duplicate audio। |
| Mute while connecting and active | Actual mic state matches UI, remote indicator synchronized। |
| Minimize → chat → other page → return | Same call UUID/media session, timer continuous, draft/scroll maintained। |
| Remote or local End while background/minimized | Both sides final state, no ringtone/mic/active bar/ghost notification, one history event। |
| Missed/late/duplicate notification | Same call never resurrected, correct history/status, current unrelated call stays active। |
| Multi-device answer | One device claims active call, other devices dismiss ringing, caller sees correct state। |
| Wi-Fi ↔ mobile data / weak network | Automatic bounded recovery and accurate connecting/reconnecting state, actual audible voice restored। |
| Native process recreation / website reload | Server/native snapshot rehydrated, one media join per attempt, expired/ended calls cleaned up। |

**চূড়ান্ত সিদ্ধান্ত** — full-screen audio call-কে global product experience হিসেবে তৈরি করা হবে। Android native calling screen system notification ও background execution সামলাবে। Website/PWA global call host route পরিবর্তনের মাঝেও audio session ধরে রাখবে। Laravel-এর একটি authoritative call session দুটো platform, notification ও UI-র state synchronize করবে।

## ১৪. Advanced visual design specification — Messenger Mute notifications card

ব্যবহারকারীর দেওয়া Information page-এর **Mute notifications** card-টিই Audio Calling interface-এর visual reference। এই অংশের specification incoming, outgoing, connected, minimized এবং audio settings screen-এর জন্য ২ নম্বর অংশের design-কে বিস্তারিতভাবে নির্ধারণ করে। নতুন interface-এ Zulors-এর পরিচিত card shape, typography, line icons, colors এবং interaction patterns বজায় রেখে full-screen layout তৈরি হবে।

### ১৪.১ বর্তমান Mute notifications implementation-এর বিশ্লেষণ

| অংশ | বিদ্যমান implementation |
|---|---|
| Mobile Information page | `fixed inset-0`, `bg-fill-fv` full-screen surface, `bg-bg-pr` header, `px-4` card margin, profile-এর name/avatar/presence overview। [ChatInfoPage.vue](../resources/js/spa/apps/mobile/views/messenger/children/chat/ChatInfoPage.vue#L1) |
| Desktop Information panel | একই shared `ChatMuteSettings` component, একই mute composable। Layout ভিন্ন হলেও design ও behaviour consistent। [ChatInfo.vue](../resources/js/spa/apps/desktop/views/messenger/children/chat/parts/ChatInfo.vue#L19) |
| Card container | `overflow-hidden rounded-xl border border-bord-pr bg-bg-pr`। পুরো card-এ পাতলা border, clean rounded rectangle। [ChatMuteSettings.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteSettings.vue#L2) |
| Clickable row | `min-h-14`, `gap-3`, `px-3 py-2.5`, width full। Icon leading, label/subtitle middle, chevron trailing। Hover ও brand-colored focus-visible outline। [ChatMuteSettings.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteSettings.vue#L3) |
| Icon treatment | `size-9 rounded-lg bg-fill-fv text-lab-pr2` icon tile-এর মধ্যে `bell-01` line icon `size-5`। Right side-এ `chevron-right` `size-4 text-lab-sc`। [ChatMuteSettings.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteSettings.vue#L4) |
| Text | Title `text-par-m font-normal text-lab-pr`, subtitle `text-par-s leading-relaxed text-lab-sc`, localized `$t()` labels। State change `aria-live=polite`। [ChatMuteSettings.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteSettings.vue#L8), [translation strings](../lang/en/api/chat.php#L42) |
| Modal/dialog | Headless UI `Dialog`, full viewport backdrop `bg-black/25`, `max-w-[420px]`, `rounded-2xl border bg-bg-pr`, `p-4 sm:p-5`, `shadow-sm`। Icon holder 44px rounded-xl এবং 24px icon। [ChatMuteDialog.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteDialog.vue#L2) |
| Option rows | `min-h-11 rounded-lg` rows, leading 20px line icon, regular label, selected state `border-edge-pr bg-fill-qt` ও checked indicator। [ChatMuteDialog.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteDialog.vue#L22) |
| Feedback | `aria-busy`, submitting spinner, disabled repeated click, confirm success/failure feedback। 150ms ease-out enter / ease-in leave, reduced-motion support। [ChatMuteDialog.vue](../resources/js/spa/kernel/vue/components/chat/ChatMuteDialog.vue#L34) |
| Existing state management | Shared `useChatMuteSettings` requestVersion দিয়ে stale response discard করে এবং submitting অবস্থায় duplicate request আটকায়। Chat ID change/dispose-এ reset। [useChatMuteSettings.js](../resources/js/spa/kernel/vue/composables/useChatMuteSettings.js#L3) |

বর্তমান feature click করলে mute duration dialog খোলে। ১ ঘণ্টা, ৮ ঘণ্টা, ১ সপ্তাহ বা ৩০ দিনের option থেকে একটি select করে confirm করলে `chat/{chatId}/mute` API call হয়। Server viewer-এর participant record-এ `notifications_muted_until` সংরক্ষণ করে। Store response পাওয়ার পরে metadata ও visible state update করে। Unmute-এর delete API এবং notification state update একই shared UI দিয়ে পরিচালিত হয়। [mobile chat store](../resources/js/spa/apps/mobile/store/chats/chat.store.js#L433), [ChatController.php](../app/Http/Controllers/Api/User/Chat/ChatController.php#L570)। Calling feature-এ এই confirmed-state, pending action এবং request-generation pattern কাজে লাগবে। Call-এর microphone mute, local ringtone silence ও conversation notification preference স্বতন্ত্র state হিসেবে থাকবে।

### ১৪.২ যাচাইকৃত মাপ ও typography

Existing Mute notifications markup ও workspace-এর compiled CSS দিয়ে 430×932 viewport-এ local headless Chrome fixture-এ light ও dark mode পরিমাপ করা হয়েছে। User-এর live account/page ব্যবহার করা হয়নি। মাপগুলো source-class specification-এর সঙ্গে মিলে যায়।

| Existing design property | যাচাইকৃত reference |
|---|---|
| Card width, outer margin | 430px viewport-এ 398px card width, দুই পাশে 16px margin |
| Card height ও shape | প্রায় 65.6px rendered height, 12px corner radius (`rounded-xl`), 1px border |
| Row padding ও gap | Horizontal 12px, vertical 10px, 12px gap, minimum height 56px |
| Icon tile ও icon | 36×36px tile, 8px radius, 20×20px line icon। Trailing chevron 16px |
| Primary label | 15px, weight 400, computed line height 22.5px |
| Secondary label | 13px, weight 400, relaxed line height প্রায় 21.1px |
| Font | Configured native/system sans stack `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif` |
| Spacing typography | Body `letter-spacing: -0.02em`, default system font-size 16px base |
| Mobile icon stroke | SVG viewBox 0 0 24 24, line stroke 1.8, `currentColor`, rounded line caps/joins |
| Desktop icon stroke | Existing desktop style 2, একই SVG geometry |
| Dialog/tile radius | Dialog `rounded-2xl` = 16px, selection rows `rounded-lg` = 8px, header icon holder `rounded-xl` = 12px |

Font stylesheet mobile এবং desktop SPA-তে একই config থেকে load হয়। Tailwind device theme-এ both platforms-এর text tokens `text-lg-title` 34px, `text-title-1` 28px, `text-title-2` 22px, `text-title-3` 20px, `text-par-l` 17px, `text-par-m` 15px, `text-par-n` 14px এবং `text-par-s` 13px। Calling UI existing scale inherit করবে। [fonts config](../var/config/assets/fonts.php), [font stylesheet](../resources/fonts/stylesheet.css), [mobile typography](../resources/css/themes/devices/mobile.css#L22), [desktop typography](../resources/css/themes/devices/desktop.css#L40), [mobile SVG CSS](../resources/css/spa/apps/mobile/mobile-base.css#L144), [desktop SVG CSS](../resources/css/spa/apps/desktop/desktop-base.css#L12)।

### ১৪.৩ Existing color tokens ব্যবহার করে light/dark design

| Token | Light mode | Dark mode | Calling UI-তে প্রয়োগ |
|---|---|---|---|
| `bg-bg-pr` | `#ffffff` | `#111111` | Controls tray, header, mini bar, audio settings dialog |
| `bg-fill-fv` | `rgba(116,116,128,0.04)` | `rgba(116,116,128,0.12)` | Full-screen base-এর subtle fill, icon holder, hover |
| `bg-fill-qt` | `rgba(116,116,128,0.08)` | `rgba(116,116,128,0.18)` | Active/selected control, settings selection row |
| `border-bord-pr` | `rgba(120,120,120,0.12)` | `rgba(76,76,80,0.30)` | Card/tray outline, separators |
| `border-edge-pr` | `rgba(60,60,67,0.36)` | `rgba(235,235,245,0.36)` | Selected control outline, focused route |
| `text-lab-pr` | `#101214` | White | Caller name, main text, normal control label |
| `text-lab-pr2` | `#0f1419` | White 80% | Neutral icons, secondary control text |
| `text-lab-sc` | `#6C7174` | `rgba(235,235,245,0.60)` | Call status, secondary text, chevron |
| `brand-900` | `#4A5CF9` | `#007AFF` | Accept accent, keyboard focus, meaningful active state |
| `red-900` | `#FF3B30` | `#FF3B30` | End/Decline accent, critical issue |
| `green-900` | `#19AF00` | `#19AF00` | Optional connected indicator with readable text label |

Token values [runtime.css](../resources/css/themes/runtime.css), [light colors](../resources/css/themes/light/colors.css), [dark colors](../resources/css/themes/dark/colors.css) থেকে নেওয়া। Actual UI-তে CSS variable resolve হবে। Theme switch-এ একই call session থেকে UI color পরিবর্তিত হবে। Action state বোঝাতে color-এর পাশাপাশি label, icon ও border ব্যবহার এবং text/icon contrast যাচাই করতে হবে।

### ১৪.৪ Advanced full-screen layout

এই wireframe-এ Mute notifications card-এর rounded rectangular geometry, small icon tiles, regular labels ও subtle border call-specific layout-এ প্রয়োগ করা হয়েছে।

```text
                 CONNECTED AUDIO CALL
  ┌───────────────────────────────────────┐
  │  [⌄]         Zulors Audio       [Chat] │  Header — solid bg-bg-pr
  ├───────────────────────────────────────┤
  │                                       │
  │           Md Sumon Hossen ✓           │  text-title-1, bold
  │                 02:14                 │  text-par-m, tabular nums
  │                                       │
  │                ╭─────╮                │
  │                │Photo│                │  round avatar
  │                ╰─────╯                │
  │                                       │  bg-fill-fv over bg-bg-pr
  │                                       │
  │  ╭─────────────────────────────────╮  │  tray: rounded-2xl, thin border
  │  │  ╭────────╮ ╭────────╮ ╭───────╮ │  │
  │  │  │Speaker │ │ Volume │ │ Mute  │ │  │  rounded-xl control tiles
  │  │  │  On ✓  │ │ Adjust │ │  Off  │ │  │  selected state or description
  │  │  ╰────────╯ ╰────────╯ ╰───────╯ │  │
  │  │     ╭─────────────────────╮     │  │
  │  │     │  [red icon] End call│     │  │  clear end action
  │  │     ╰─────────────────────╯     │  │
  │  ╰─────────────────────────────────╯  │
  │            safe bottom inset          │
  └───────────────────────────────────────┘

  INCOMING / RINGING CONTROL TRAY
  ╭───────────────────────────────────────╮
  │ [chat icon] Chat    [bell icon] Silence│
  │                                       │
  │ [red icon] Decline  [brand icon] Answer│
  ╰───────────────────────────────────────╯

  MINIMIZED ACTIVE CALL — same card style
  ╭───────────────────────────────────────╮
  │ (Photo) Sumon Hossen   [Mic] [End] [↗]│
  │         02:14                         │
  ╰───────────────────────────────────────╯
```

#### Screen dimensions ও components

নিচের নতুন call UI sizes প্রস্তাবিত। Mute notifications-এর actual reference মাপ আগের table-এ রয়েছে।

| Element | Proposed call design specification |
|---|---|
| Full-screen surface | `fixed inset-0` global host, `bg-bg-pr` base-এর উপর `bg-fill-fv`। Existing `--app-viewport-height` ও `--mobile-safe-top/bottom` ব্যবহার। Full-height flex layout, content small viewport-এ scroll/compact হবে। |
| Header | Existing Information toolbar-এর মতো `bg-bg-pr`, bottom thin `border-bord-pr`, 16px side inset, 44–48px tappable minimise ও Chat buttons, 22–24px SVG। `text-title-3 font-medium` title। |
| Profile block | `AvatarMedium`/existing avatar conventions-এর বড় call variant 112–144px circular image, centered। `text-title-1 font-bold text-lab-pr` caller name, actual verified flag থাকলে existing `VerificationBadge`। Fallback initials এবং username একই rendering conventions অনুসরণ। |
| Status | `text-par-m font-normal` timer/connecting, secondary notice `text-par-s text-lab-sc`। Whole timer `tabular-nums` যাতে সংখ্যা বদলালেও width না বদলায়। Network issue বা audio missing হলে meaningful status দেখাবে। |
| Controls tray | Mobile width full minus 16px side margins, desktop centered `max-w-[420px]`, `rounded-2xl border border-bord-pr bg-bg-pr`। Internal padding 12–16px, gap 8–12px। No heavy drop shadow। |
| Speaker/Volume/Mute tiles | Equal three-column grid desktop/mobile যেখানে জায়গা আছে। 12px rounded card/tile edge, 1px subtle border, `bg-fill-fv` icon holder 40–44px rounded-lg, 22–24px line icon, `text-par-m` label এবং প্রয়োজনমতো `text-par-s` state। Minimum 56px interactive area, text wrap on narrow screen। |
| Selected controls | `border-edge-pr bg-fill-qt` ও selected icon/check, explicit text (যেমন Speaker on/Microphone muted)। Focus-visible `outline-2 outline-brand-900`, pressed/disabled/pending states। |
| Primary action row | Accept/Decline দুইটি equal rounded-xl action tile, connected/outgoing-এ End/Cancel centered full-width action row। 48–56px minimum target, leading 24px icon in 36–44px accent holder। Red end/decline ও brand accept accent, readable neutral text alongside। |
| Compact call bar | Mute card-এর মতো `rounded-xl border border-bord-pr bg-bg-pr`, 12px horizontal padding, 8–12px gap, 36–40px avatar, 15px name, 13px status/timer, 44–48px action targets। Safe-area এবং keyboard-aware placement, content covering কমানো। |
| Audio settings dialog | `ChatMuteDialog`-এর centered max-width 420px panel, 16px radius, border, small shadow, 16–20px padding, backdrop 25% opacity। Call host-এর উপর correct layer এবং focus trap। Small mobile screen-এ একই card shape নিয়ে safe scrollable placement। |

### ১৪.৫ Icon inventory — Zulors registry থেকে কোন icon কোথায়

Web call UI-তে existing [SvgIcon.vue](../resources/js/spa/kernel/vue/components/icons/SvgIcon.vue#L1) ও [UIIconsMap](../resources/js/spa/assets/icons/index.js) ব্যবহার করা হবে। Line icon assets-এ `currentColor` ও rounded stroke, desktop/mobile-এর stroke CSS আগের মতো থাকবে। Common controls-এর জন্য primary line icons এবং existing small solid navigational/check glyphs ব্যবহার।

| Control | Existing asset ও proposed behaviour |
|---|---|
| Audio Call / Accept | `phone`, `type="line"`। এটি handset shape। |
| Decline / Cancel / End | Existing `phone` line icon 135° rotate, `red-900` treatment এবং স্পষ্ট label। |
| Speaker on | `volume-max`, line। Actual speaker endpoint selected হলে selected fill/border এবং `Speaker on` state। |
| Speaker off / earpiece | `phone` line endpoint icon অথবা `phone-01` handset-device icon যেখানে label `Earpiece` স্পষ্ট। Headset route selected হলে route-specific icon। `volume-x` output-mute meaning-এর জন্য reserved। |
| Volume | `settings-04`, line slider glyph, আলাদা `Volume` label। Slider sheet-এর output/audio label-এ `volume-max` এবং zero volume হলে `volume-x`। |
| Microphone unmuted | `microphone-01`, line, `Mute` label। |
| Microphone muted | Registry-তে dedicated slashed microphone glyph যোগ করা প্রয়োজন। `microphone-off` icon-টি existing microphone geometry-এর compatible 24px outline style অনুসরণ করবে। `Unmute`/`Microphone muted` state থাকবে। |
| Chat | `message-circle-02`, line অথবা `message-chat-circle`, line। একটিই canonical Chat icon হিসেবে select করা হবে। |
| Incoming ringtone / Silence | `bell-01`, line, Mute notifications-এর একই glyph। Local ring silenced state-এ matching bell-off icon registry-তে যোগ করে `Ring silenced` label। |
| Minimize / Expand | Existing `chevron-down`, solid for collapse (current call overlay), `maximize-02` existing glyph for reopen অথবা mini bar-এর `chevron-right`। |
| Network/reconnecting | `signal-01`, line for meaningful network notice, actual text। Connecting spinner existing spinner pattern। |
| Wired headphones / Bluetooth | Registry-তে dedicated headset/Bluetooth icon যোগ করার প্রয়োজন হতে পারে। Existing public asset/registry search করে verified match পাওয়া গেলে reuse হবে, একই 24px line family এবং label। |
| Audio route selection | `check`, solid এবং `chevron-right`, solid। Existing selected indicator style। |
| Sheet close / navigation | `x`, solid অথবা `chevron-left`, solid। Accessible labels। |

Registry evidence [line.js](../resources/js/spa/assets/icons/styles/line.js), [solid.js](../resources/js/spa/assets/icons/styles/solid.js), [current CallOverlay controls](../resources/js/spa/kernel/vue/components/calls/CallOverlay.vue#L91)। Current overlay mute state-এর জন্য `volume-x` ব্যবহার করে, যা speaker/output mute-এর glyph। নতুন design-এ dedicated microphone-off glyph থাকলে microphone mute ও speaker/volume semantics পরিষ্কার হবে। Icons inline registry-তে থাকায় external icon font/library download-এর প্রয়োজন হবে না। Native Android vector drawable-এ verified existing path reuse এবং platform density অনুযায়ী same viewBox/stroke convention প্রয়োগ করা হবে।

### ১৪.৬ Audio output chooser এবং Volume settings-এর detailed design

বর্তমান mute duration dialog-এর selection rows থেকে design pattern ব্যবহার হবে। `Speaker/Audio output` tap করলে supported routes picker-এ current endpoint নির্বাচিত অবস্থায় থাকবে। Native platform প্রয়োজনমতো system endpoint/volume UI ব্যবহার করবে। Web-এর supported output picker ও playback-volume sheet একই Zulors card design follow করবে।

```text
  ╭─────────────────────────────────────╮
  │ [Audio output icon]              [×]│
  │ Audio output                        │
  │                                     │
  │ ╭─────────────────────────────────╮ │
  │ │ [phone] Earpiece              ✓ │ │  Selected row: border-edge-pr, bg-fill-qt
  │ ╰─────────────────────────────────╯ │
  │   [speaker] Speaker                 │
  │   [headset] Headphones              │  when present/available
  │   [bluetooth] Bluetooth             │  connected or selectable device
  ╰─────────────────────────────────────╯

  ╭─────────────────────────────────────╮
  │ [slider icon]                    [×]│
  │ Call volume                         │
  │ [volume-x] ━━━━━━━━●──── [volume-max]│  Supported web playback volume
  │               65%                   │
  ╰─────────────────────────────────────╯
```

- Output device row uses existing 44px minimum height, 8px radius, 20px icon, 15px label ও checked indicator। Route operation pending-এ loading state রাখবে এবং actual endpoint callback এলে selected state update হবে। Unsupported/unavailable endpoint disable বা hide, active endpoint unplug হলে next valid resolved route দেখাবে।
- Volume slider শুধু supported web remote playback gain adjust করবে। Native Volume button OS communication volume control খুলবে বা hardware keys-এর behaviour দেখাবে। Ringtone volume এবং conversation audio volume আলাদা থাকবে।
- Close বা Escape/Back প্রথমে audio settings sheet বন্ধ করবে, তারপর full-screen minimize করা যাবে। Settings sheet খোলার ফলে remote audio playback, mic mute বা call timer restart হবে না।
- Sheet-এর web implementation বিদ্যমান Headless UI dialog pattern-এর focus management, `aria-busy` ও reduced-motion support অনুসরণ করবে। Call host-এর layering অনুযায়ী dialog z-index নির্ধারণ করতে হবে।

### ১৪.৭ Interaction polish ও state feedback

- Call controls trigger-এ existing `transition-colors`, hover `bg-fill-fv`/selected `bg-fill-qt`, focus-visible brand outline। Dialog open/close 150ms opacity + subtle scale, reduced motion-এ animation off। Full-screen expand/minimize calm, responsive transition-এর সাথে call lifecycle independent।
- Accept/Decline/End tap-এ duplicate action guard, pending indicator, real call/session revision validation। `useChatMuteSettings`-এর stale requestVersion pattern অনুসরণ করে call UUID/device/generation scoped callbacks।
- Actual mute state, route state ও connection state থেকে control selection। Accessibility-তে `aria-pressed`, actionable button title, `aria-live=polite` only for important status, keyboard/tab navigation ও focus restore।
- Single existing theme/native system font। Web dialog/card-এর font family বা colors পৃথক framework থেকে override না হওয়ার জন্য scoped/local CSS এবং actual resolved token verifies। Native-এ same semantic color palette, geometry in dp, font scales in sp, matching default platform sans, app theme state ও OS appearance sync। Native OS incoming call notification/CallKit controls OS নিজস্ব theme ব্যবহার করবে।
- Current Zulors chat/profile/notification components-এর label translation pattern `$t()` এবং consistent locale/direction। Long names, বাংলা লেখা, appropriate text scaling এবং RTL layout। Content অনুযায়ী status ও controls দৃশ্যমান থাকবে।

### ১৪.৮ Design integration ও acceptance gate

এই specification Phase 2 website UI এবং Phase 3 Android native CallActivity-র design implementation acceptance-এর অংশ হবে। iOS native custom call surface যোগ হলে একই call visual hierarchy ব্যবহার করবে।

| Visual/interaction verification | Expected result |
|---|---|
| 430×932 mobile reference এবং 320px small mobile | Mute notification reference-এর মতো margin, border, radius, regular body text, clean icons এবং full-screen surface। Controls visible ও usable। |
| Light/dark mode | Existing runtime token palette full screen, card tray, mini bar ও settings dialog-এ correctly resolve। Theme change active call reconnect করবে না। |
| Desktop | Existing typography ও 2px icon stroke সহ centered full viewport, equal tiles, proper focus, keyboard actions। |
| Icon inventory | Every existing glyph renders and correct controls semantics। Missing mic-off/headset/Bluetooth/bell-off icons same line family-তে add and verify। |
| Control states | Idle/selected/pending/error/disabled colors, labels, border ও actual engine state align। Speaker route ও mic mute distinctly readable। |
| Minimize/restore | Call bar same design language এবং live timer/name। Chat, Home ও other routed pages-এ pixel-safe placement। |
| Routing/volume sheet | Mute dialog-এর option-row structure, selected indicator, accessibility, correct z-order ও input focus। |
| Font sizes ও scaling | Existing 15/13px label hierarchy, 28px caller name, readable dynamic text, no clipping at elevated font scale। |
| Visual QA | Light/dark screenshots of incoming, outgoing, connecting, connected, reconnecting, muted/speaker selected, minimized and settings screens at mobile/desktop viewport। Compare current Mute card's geometry and icon family। Native physical screen comparison। |

এই design addendum অনুযায়ী Zulors audio calling interface full-screen হলেও পরিচিত Messenger Information page-এর design system-এর সঙ্গে একটানা অভিজ্ঞতা তৈরি করবে।
