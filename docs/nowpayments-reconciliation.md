# NOWPayments deposits on Zulors testing

Only the staging and testing environments expose this gateway. Use Admin → Acquiring → NOWPayments to configure separate encrypted live and sandbox credentials. Switching profiles preserves the previous keys for orders issued in that mode. Blank credential fields retain stored values. Confirm the account, branding, payout destination, supported networks and notification settings in the intended merchant dashboard before accepting funds. Never enter a merchant password in the app.

## Settlement

1. Store a USD principal and the fee breakdown when creating the hosted invoice. Reuse the same idempotency key only for the same request. The total includes the configured application charge. Optional fixed rate and customer-paid provider fees are configured separately.
2. Send the exact current crypto amount on the checkout network. For a $20 principal, a quote of 19.97837595 USDT is an example only. Check the amount that will reach the address after sender fees.
3. A signed IPN or authenticated provider lookup must match the order, invoice, USD total, provider ID and asset. Only a fully paid finished attempt can credit the principal. The ledger entry, state and balance change together. Duplicate deliveries, wallet refreshes and return links cannot add another credit. Provider net settlement is recorded separately from wallet credit.
4. Multiple funded attempts, short payments, mismatches and money on closed attempts need review. Excess funds are flagged and do not increase the principal. For refunds, a root operator must verify the credited attempt against a fresh provider response, enter a reason, confirm and reauthenticate before posting a full reversal. This records a wallet adjustment and never sends a provider payout.

The private wallet event fires after commit. The open wallet also polls pending transactions and matches the receipt by order UUID. A return link can show pending until verification finishes. Closing checkout does not cancel the order.

## Recovery and audit

Run `php artisan payments:reconcile-nowpayments --inspect` to list due orders. The scheduler runs `php artisan payments:reconcile-nowpayments` every five minutes with the default queue. It retries failed or pending authenticated receipts up to eight attempts and dispatches unique checks for pending deposits regardless of age. Inspect exhausted receipts in payment_webhook_events. Check attempts, provider IDs, transaction hashes, errors and operator notes in Admin → Payments.

The payment status endpoint uses the API key. Invoice-only lookup additionally requires a bearer token on this account. Renew it in Admin for the appropriate profile. Environment fallbacks are `NOWPAYMENTS_RECONCILIATION_TOKEN` and `NOWPAYMENTS_SANDBOX_RECONCILIATION_TOKEN`. A missing or expired token may cause http_401. If the payment ID is available, provide it in the order review form and recheck. The server must verify the provider response before credit. A TXID helps locate the payment at the merchant but cannot authorize credit.

Successful lookups normally retry in five minutes and failures in one hour. Only a complete authenticated empty invoice result after seven days can expire an unpaid invoice locally. A verified late payment can still settle. Incomplete or inaccessible results remain unresolved.

## Release checks

Run the NOWPayments and Binance feature suites, build assets and verify the manifest. Run `npm run test:nowpayments` with Playwright Chromium or set `AD_TEST_CHROMIUM` to the local Chrome executable. The browser test uses a loopback server, temporary SQLite database, simulated checkout and signed local notifications. Check both migrations, scheduler, worker, admin forms, private wallet refresh, mobile and desktop receipt views after deployment. Use disposable test wallets for simulated events. For a live acceptance check, reconcile an authorized real transfer with the merchant record, a single ledger entry and the final USD balance. Keep credentials and payment data out of logs and screenshots.
