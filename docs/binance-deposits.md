# Binance wallet deposits — testing release

This release adds a shared-address **manual review** gateway. It does not connect to Gmail or Binance APIs and never approves a deposit from email or a submitted TxID. It is built and deployed from `zulors-testing`, branch `testing`.

## Configure the website

1. Open **Admin → Acquiring → Binance** (`/admin/acquiring/edit/binance`).
2. New deposits accept **USDT only on BSC (BEP20)**. Coin and manual rate controls have been removed. Confirm Binance accepts USDT on that network for your account.
3. Enter the verified **USDT/BSC receiving address**. Tick the address confirmation checkbox before enabling. The policy is fixed at **1 USDT = $1 wallet credit**, minimum **$5**, up to the existing wallet maximum, with no additional Zulors gateway fee. Sender network/withdrawal fees are external; the required USDT must reach the address. A maximum below $5 prevents enablement.
4. The additive policy migration disables the old gateway configuration for address reconfirmation, fixes the new-order coin/rate to USDT/1 and preserves the address and existing order snapshots. Do not automatically re-enable a previously configured BNB address. Older BNB orders remain readable and reviewable at their original amount/rate.
5. Users choose Binance in the existing wallet deposit form and receive an authenticated checkout, locally generated QR, exact USDT amount, address, copy/save controls and history (`/payment/binance`). Only USD wallets are supported. Direct campaign top-ups retain the existing Stripe restriction. Orders retain their 30-minute payment window; late payments can still be reported for review.
6. A submitted BSC transaction hash becomes **Under review**. Admin → Payments → payment details displays the review. Independently verify receipt, exact asset/network/address/amount/time and ownership, document the evidence and confirm the checkbox before approving. A separate administrator must review an admin's own deposit. Ambiguous ownership stays under review. The first claimant is never automatically considered the sender.
7. Approval uses the existing wallet ledger and notification pipeline. The same BSC transaction can be credited at most once across orders. This conservative policy deliberately does not split one multi-transfer transaction across multiple orders. Rejection does not refund any on-chain funds; resolve transferred funds with the sender separately.

Expired quotes stop showing the QR and payment controls. Already sent payments can still be submitted for review. A rejected claim is closed; corrections must go through support, not repeated automatic submissions. Status/history remain available even if the gateway is subsequently disabled.

## Staging checkout with Binance deposit emails

New deposits on testing.zulors.com default to a 10-minute checkout. The existing Binance address and QR remain shared across orders. This checkout does not ask the customer for a transaction hash. It polls only the signed-in customer's order. Set `BINANCE_MAIL_CHECKOUT=false` to pause the new flow. Existing checkout records retain the flow and expiry they were created with.

The staging scheduler checks the dedicated Maildir for forwarded notices every second. It keeps the Binance timestamp in UTC at whole-second precision and separately records when it first observed the message. No wallet credit, receipt claim or customer status change is made from a mail match. Payments lists these notices alongside possible orders, including the user and order ID. Same-amount, overlapping and late transfers still require independent evidence.

After verifying the completed incoming Binance record and its owner, find the exact order under Admin → Payments → Binance deposit notices. An administrator who does not own the order can record its internal transfer ID, received amount and UTC receipt time. The same canonical transfer ID cannot be used twice. Verified transfers appear as Processing and settle via the existing wallet ledger after the short processing interval. Unverified arrivals stay in the review list. A configured `BINANCE_SUPPORT_WHATSAPP` provides the help link for users; use an international number without the plus sign.

Do not enable a second environment to settle funds from the same Binance receiving account. Keep production settlement separate from testing.

## Staging reconciliation

On testing.zulors.com the scheduler polls the dedicated local Maildir for recent USDT notices. Run `php artisan binance:reconcile --inspect` to count signals without posting. Mail only affects retry frequency. Automatic settlement requires a direct personal BSC USDT transfer and independent proof of sender ownership before payment. A trusted server operator must verify the authenticated owner and signed order-specific wallet challenge independently, then run `php artisan binance:bind-sender PAYMENT_UUID OWNER_ID REVIEWER_ADMIN_ID SENDER_ADDRESS "Independent verification evidence reference"` before sending funds. Never bind a shared exchange address. The operator attests ownership, the command does not verify signatures. Bindings are immutable per order. Use manual review for exchange withdrawals or uncertain ownership.

Submit the TxID before expiry. Two RPC endpoints must agree on a finalized BSC block and successful direct token transfer. Pending bound claims retry for 24 hours. Other claims retain manual review. Check the receipt and ledger before retrying. No Binance account API credential is configured. An on-chain transfer does not establish exchange account availability.

## Future Binance account integration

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
