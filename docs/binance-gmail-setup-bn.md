# Binance Exchange → Gmail → Zulors: A–Z সংযোগ নির্দেশনা

## বর্তমান অবস্থা

- Workspace: `zulors-testing`, branch `testing`; production পরিবর্তনের অনুমোদন নয়।
- নতুন deposit-এ শুধু USDT, BSC (BEP20) receiving address ব্যবহার হবে।
- Testing website-এ QR/address checkout, TxID submission, history এবং independent admin review আছে। নতুন order-এ ১ USDT = $১ wallet credit; minimum $৫, অতিরিক্ত Zulors fee শূন্য। পুরোনো BNB order সংরক্ষিত থাকবে।
- Gmail capture, Binance API reconciliation এবং automatic ownership matching এখনও implement/connect করা হয়নি।
- Read-only server inspection-এ Exim ও Dovecot active এবং zulors.com-এর MX mail.zulors.com পাওয়া গেছে। নির্দিষ্ট mailbox, তার credentials, IMAP TLS ও actual delivery এখনও যাচাই করা হয়নি।

## প্রস্তাবিত পথ

Existing mail server ব্যবহার করে আলাদা mailbox → Gmail-এর filtered forwarding → backend mailbox reader → durable receipt verification → existing admin review/ledger → user notification। Mailgun প্রথম ধাপের জন্য বাধ্যতামূলক নয়।

### ১. Binance-এর account ও address যাচাই — account owner

Binance Exchange → Deposit → নির্বাচিত coin → BSC থেকে address আবার কপি করে Admin → Acquiring → Binance-এর address-এর সঙ্গে মিলান। Receiving address, coin, network এবং email একই Binance account-এর কি না নিশ্চিত করুন। Website শুধু address format যাচাই করে; Binance account ownership যাচাই করে না।

Binance-এ deposit history এবং সংশ্লিষ্ট notification settings দেখুন। Actual deposit email না দেখে sender বা subject অনুমান করে filter করবেন না। Email delivery দেরি হতে পারে বা notification না-ও আসতে পারে; backend reconciliation তার ওপর নির্ভর করবে না।

### ২. Website configuration — account owner

USDT/BSC receiving address নিশ্চিত করে address confirmation checkbox ও enable সেভ করুন। Coin/rate input নেই: নতুন deposit-এ ১ USDT = $১ wallet credit, minimum $৫, wallet maximum পর্যন্ত বেশি গ্রহণযোগ্য। প্রেরকের network fee বাদ দিয়ে required USDT পৌঁছাতে হবে। পুরোনো configuration migration-এর পর gateway বন্ধ থাকবে; address পুনরায় যাচাই করে enable করতে হবে।

### ৩. Deposit mailbox তৈরি — hosting mail administrator

Hosting mail panel-এ উদাহরণস্বরূপ `binance-deposits-testing@zulors.com` mailbox তৈরি করুন। এটি প্রস্তাবিত নাম, বর্তমানে তৈরি আছে বলা হচ্ছে না। Mailbox-এর জন্য আলাদা password, quota এবং tested encrypted IMAP connection দিন। Gmail password ব্যবহার করবেন না। Existing MX record বদলাবেন না। প্রথমে সাধারণ test mail পাঠিয়ে delivery এবং mailbox reader access যাচাই করুন।

Mailbox credentials শুধু server secret storage-এ থাকবে; Git, frontend বা chat-এ নয়। Mailbox তৈরি বা Gmail forwarding চালু করার আগে backend reader/configuration তৈরি করতে হবে। Mailbox alone ওয়েবসাইটের সঙ্গে সংযোগ নয়।

### ৪. Gmail forwarding — Gmail account owner

1. Binance account-এর সংশ্লিষ্ট Gmail খুলুন।
2. Settings → See all settings → Forwarding and POP/IMAP → Add a forwarding address।
3. তৈরি করা deposit mailbox address যোগ করুন।
4. Mailbox-এ আসা Gmail verification message দিয়ে forwarding address verify করুন।
5. Global forwarding বন্ধ রাখুন। আসল Binance deposit email খুলে original sender/subject দেখে Gmail search filter পরীক্ষা করুন।
6. Create filter → Forward it to → verified deposit mailbox। আলাদা `Zulors/Binance Deposits` label দিলে troubleshooting সহজ হবে।
7. শুধু deposit notification forward করুন। OTP, password-reset, withdrawal/security message forward করবেন না।

### ৫. Backend email reader — development কাজ

প্রতি মিনিটে isolated scheduled job চলবে; overlap lock থাকবে। IMAP UIDVALIDITY ও UID দিয়ে cursor রাখতে হবে, শুধু unread flag নয়। Persistent inbox-এ message সংরক্ষণের পর cursor এগোবে। Mail আবার এলে duplicate processing হবে না। প্রথম সংযোগের সময় bounded lookback নিতে হবে; পুরোনো mailbox-এর সব email credit করার চেষ্টা করা যাবে না।

পড়বে: original sender/header, message identifier, received time, subject ও sanitized text body। Body থেকে coin, amount এবং থাকলে TxID/network/address নেওয়া হবে। Original email time-এর timezone সংরক্ষণ হবে। Missing values পূরণ করে বানানো হবে না। Attachments/HTML links execute করা হবে না। Gmail verification message payment event হবে না। Mailbox/provider authentication ইমেইলের payment claim সত্য প্রমাণ করে না।

### ৬. Binance API সংযোগ — account owner + development

Deposit History পড়ার ন্যূনতম API permission দিন; withdrawal ও trading বন্ধ রাখুন। Actual server outbound IP যাচাই করে IP restriction দিন। Secret server-side encrypted storage-এ থাকবে। UI-তে masked connection status ও connection test থাকবে; credentials user-এর কাছে যাবে না।

Backend signed Deposit History request দিয়ে provider receipt ID, transaction, successful status, asset, BSC network, receiving address, amount এবং time যাচাই করবে। Unsuccessful/locked/additional-action-required deposit credit হবে না। Polling pagination, bounded overlapping time windows, rate limits, clock offset এবং backoff রাখতে হবে। Email না এলেও polling দিয়ে receipt পাওয়া যাবে।

### ৭. মালিকানা ও approval

একই receiving address সবার জন্য হলে Binance deposit history শুধু receipt দেখায়, Zulors user ID নয়। Exact amount, সময়, screenshot, email বা আগে TxID জমা দেওয়া—কোনোটিকেই একা মালিকানার প্রমাণ ধরা যাবে না।

এই ব্যবস্থায় receipt verification automate হবে; ambiguous ownership admin review-তে থাকবে। Review-এ successful API receipt, amount/network/address এবং independently established sender ownership আলাদা দেখাতে হবে। প্রথম claimant-কে automatic owner করা যাবে না।

পূর্ণ auto-approval চাইলে eligible Binance Pay merchant-এর unique order reference ও authenticated verification, অথবা সত্যিকার supported user/order-specific receiving ব্যবস্থা প্রয়োজন। Ordinary deposit-address API প্রতিবার নতুন address দেবে এমন নিশ্চয়তা নেই। BSC transfer-এ নিজের মতো memo/tag যোগ করা যাবে না। Binance Pay merchant eligibility account owner-এর dashboard-এ যাচাই করতে হবে; এটি বর্তমান Spot QR-এর বিকল্প checkout।

### ৮. একবার credit, তারপর notification

Approved owner/order + final provider receipt → একই database transaction-এ globally unique receipt reserve এবং existing wallet ledger posting। Retry/concurrent claim-এ দ্বিতীয় credit হবে না। Crypto precision decimal string/atomic units-এ; wallet amount USD cents-এ। Wrong amount, expired quote, over/underpayment admin resolution-এ থাকবে।

Transaction commit-এর পর durable notification outbox থেকে existing in-app/push flow চলবে। Push failure balance revert করবে না; retry হবে। Admin ফোন offline থাকলেও server চলবে। Recipient offline থাকলে immediate push নিশ্চয়তা নেই; wallet/history authoritative থাকবে।

### ৯. Testing acceptance

Forwarding verification, আসল sanitized email parsing, missing TxID, forged email, duplicate message, email delay, API outage, wrong coin/network/address, failed receipt, two-user same-TxID claim, simultaneous approval, quote expiry, notification failure এবং restart recovery পরীক্ষা করতে হবে।

Automated fixtures পাসের পর account owner-এর স্পষ্ট অনুমোদনে controlled real deposit test হবে। Synthetic test real receipt verification-এর বিকল্প নয়। Real amount/fees/minimum deposit API/account থেকে যাচাই করতে হবে; screenshot থেকে hardcode নয়।

## এখন account owner-এর প্রয়োজনীয় কাজ

1. Mail panel-এ deposit mailbox তৈরি করার access আছে কি না জানান; না থাকলে hosting administrator-কে mailbox তৈরি করতে বলুন।
2. একটি আসল Binance deposit notification-এর sanitized sample দিন—body ও original sender/header, ব্যক্তিগত তথ্য ঢেকে; OTP/password নয়। Gmail inbox-এর blanket access লাগবে না।
3. Binance-এর API Management-এ deposit-history access পাওয়া যায় কি না ও Binance Pay merchant enabled কি না জানান। API secret chat-এ দেবেন না। Secure configuration field প্রস্তুত হলে সেখানেই বসাতে হবে।

এই account-specific তথ্য ছাড়া mail/API connection live হয়েছে বলে দাবি করা যাবে না। প্রথমে mailbox এবং connection test; তারপর forwarding; তারপর receipt verification; সবশেষে eligible ownership matching ও approval automation।

## Official references

- Gmail forwarding: https://support.google.com/mail/answer/10957?hl=en
- Binance Deposit History / Deposit Address: https://developers.binance.com/en/docs/catalog/core-trading-wallet/api/rest-api/capital
- Binance Pay merchant orders: https://developers.binance.com/en/docs/products/binance-pay-merchant/api-order-create-v3
- বিকল্প Mailgun inbound delivery: https://documentation.mailgun.com/docs/mailgun/user-manual/receive-forward-store/receive-http
- বিকল্প Gmail API push (OAuth + Pub/Sub; watch renewal ও authorization requirements আছে): https://developers.google.com/workspace/gmail/api/guides/push
