# Binance wallet deposits — testing release

This release adds a shared-address **manual review** gateway. It does not connect to Gmail or Binance APIs and never approves a deposit from email or a submitted TxID. It is built and deployed from `zulors-testing`, branch `testing`.

## Configure the website

1. Open **Admin → Acquiring → Binance** (`/admin/acquiring/edit/binance`).
2. Select BNB or USDT; the network is fixed to BSC (BEP20). Confirm that Binance currently accepts that asset on this network for your receiving account.
3. Enter your verified receiving address and the USD value of one coin. The rate is manually maintained, not fetched from the market; USDT is not silently assumed to equal USD. Recheck it before enabling deposits. Every order snapshots its address, coin and rate for 30 minutes. There is no added gateway fee in this release; the existing wallet USD deposit limits apply.
4. Enable only after reviewing configuration. The QR is generated locally from the same address; uploading a second image is unnecessary and cannot introduce a mismatched address.
5. Users choose Binance in the existing wallet deposit form and receive an authenticated checkout, QR, amount, address, copy/save controls and history (`/payment/binance`). Only USD wallets are supported initially. Direct campaign top-ups retain the existing Stripe restriction; this feature is a general wallet deposit gateway.
6. A submitted BSC transaction hash becomes **Under review**. Admin → Payments → payment details displays the review. Independently verify receipt, exact asset/network/address/amount/time and ownership, document the evidence and confirm the checkbox before approving. A separate administrator must review an admin's own deposit. Ambiguous ownership stays under review. The first claimant is never automatically considered the sender.
7. Approval uses the existing wallet ledger and notification pipeline. The same BSC transaction can be credited at most once across orders. This conservative policy deliberately does not split one multi-transfer transaction across multiple orders. Rejection does not refund any on-chain funds; resolve transferred funds with the sender separately.

Expired quotes stop showing the QR and payment controls. Already sent payments can still be submitted for review. A rejected claim is closed; corrections must go through support, not repeated automatic submissions. Status/history remain available even if the gateway is subsequently disabled.

## Gmail setup — next stage, not connected in this release

Prepare a dedicated receiving address such as `binance-deposits@inbound.zulors.com` using an inbound mail provider. Use a separate inbound subdomain so existing mail delivery is not replaced.

In Gmail, add and verify this forwarding address, leave global forwarding disabled and create a filter for the verified Binance deposit notification sender and the actual asset-specific subjects. Forward only deposit notifications, never OTP/security/password-reset mail. Do not paste Gmail passwords or Binance API secrets into chat, browser code or Git.

The inbound receiver will authenticate the mail provider webhook, enforce timestamp/replay checks, persist the message identifier and enqueue verification. Email fields are **hints**: coin, amount, notification time and, when present, transaction hash, network, receiving address/tag. Missing fields do not become fabricated values. Sender/display name/subject, a screenshot or an email saying “successful” cannot credit the wallet.

Then connect a minimally privileged Binance API credential on the server, with withdrawal/trading permissions disabled and IP restrictions where supported. Query deposit history, cross-check successful receipt and match it to an independently established order owner. Add scheduled reconciliation for delayed email/API failures and durable retry for notification dispatch. Mail should be a wake-up signal, never the payment authority.

**Shared addresses do not prove which Zulors user paid.** Full automatic approval requires a verified order-specific payment channel, e.g. an eligible Binance Pay merchant integration with unique merchant order references and authenticated provider verification. Fetching an ordinary Binance deposit address is not a promise of a new unique address for every user. Do not invent a memo/tag for BSC transfers.

Official references:

- [Gmail forwarding and filters](https://support.google.com/mail/answer/10957?hl=en)
- [Mailgun inbound HTTP delivery](https://documentation.mailgun.com/docs/mailgun/user-manual/receive-forward-store/receive-http)
- [Binance deposit history/address APIs](https://developers.binance.com/en/docs/catalog/core-trading-wallet/api/rest-api/capital)
- [Binance Pay merchant order creation](https://developers.binance.com/en/docs/products/binance-pay-merchant/api-order-create-v3)

## Verification

Run `vendor/bin/phpunit tests/Feature/BinanceDepositsTest.php`, `npm run test:binance` and the frontend build. The tests cover decimal quote snapshots, ownership isolation, invalid hashes, late claims, independent admin review, duplicate receipt protection, notification dispatch and legacy callback bypasses. Browser QA must cover mobile/desktop checkout, QR generation, copy/save, history and admin review. Use disposable QA accounts and synthetic receipts only; do not configure a fake global receiving address or change real users' funds. A real Binance transfer and email integration remain separate acceptance checks after credentials and ownership handling are configured.
