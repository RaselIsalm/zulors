# Zulors company virtual cards

## Wallet-linked checkout

New orders default to Remote Authorization v2. Set the company order fee in cents. A successful order posts the fee once. A declined issue releases the fee hold. Purchases share the available USD cash ledger across all cards, transfers and campaigns. Ad credits only fund eligible campaigns. A signed approval creates a pending activity record and a cash hold under the same wallet lock. Clearing converts the hold to a posted debit. Reversals release the remaining hold and confirmed credits post once. Investigate unreserved issuer debits in settlement exceptions before resuming spending.

The wallet and card dashboard refresh on private card events. Run the queue worker and broadcaster. The dashboard takes the lower of cash available and remaining issuer controls. Airwallex shows its own monthly ceiling. Deposits increase available cash without writing a new monthly limit. Use a saved country or the optional trusted web server variable `ZULORS_TRUSTED_COUNTRY` (ISO alpha-2) for location hints. Set it at the trusted proxy boundary, independently of client headers.

## Order gates and rollout

Run the wallet-owner migration while writes are quiescent. A duplicate user ID stops the migration before any DDL. Reconcile each wallet history and restart the migration after resolving duplicate owners. Never combine balances automatically. The unique owner key enforces the existing one-wallet relationship. Funded spending controls are separate reservations in that wallet.

The COMMERCIAL program uses a company issuer account and per-user DELEGATE profiles. An authorized company roster service can call `php artisan virtual-cards:member live USER_ID approve` after issuer approval or use `revoke` to deny new access. Use `test` for the sandbox roster. Explicit decisions are scoped by issuer and mode and override the original server list. Revoke queues a freeze. Verify the resulting issuer status. After importing the approved roster, remove the old environment list and refresh configuration. Personal self-service requires written program approval, the appropriate individual cardholder type, consent, verified identity and eligibility decisions from the approved onboarding service.

Use Remote Authorization v2 with a dedicated scope, signed requests and a DECLINED fallback for shared wallet spending. Verify timeout, card-present exceptions, offline and forced settlements with the issuer. Review any unreserved clearing against the master ledger. The legacy linked limit update is asynchronous and can race a withdrawal. `ISSUING_LIVE_ALLOW_LEGACY_LINKED_ORDERS` and `ISSUING_TEST_ALLOW_LEGACY_LINKED_ORDERS` default to false. These compatibility switches affect new orders. Keep them off for real-time wallet protection. The linked profile permits one open card per owner. Closing a card preserves transaction history and outstanding merchant holds.

Run `php artisan config:cache`, reload Horizon and queue workers, then run `php artisan virtual-cards:readiness` on the deployed release. Verify the scheduler runs every minute, and use a shared cache across web, worker and scheduler nodes. Probe results expire after 180 seconds. An unavailable check stops new issuance and preserves pending orders. The admin ordering URL with Accept application/json exposes the active policy and latest provider check. Only approved company members with an active verified account, eligible USD wallet and sufficient spendable funds can proceed. The wallet API returns order_blocker and order_message. Keep legacy orders disabled when a provider check fails.

For an ambiguous order, match the original request and delegate. Never retry as a second application or remove the fee hold based only on age. The 10-minute reconciler recovers missing queue deliveries and reports orders older than 30 minutes. Investigate events without a matching card by mode and issuer program. Never match by email, name or last four digits.

## Provisioning

Leave ordering disabled until the issuer confirms the commercial use case and provides a dedicated account or isolated callback scope. Remote authorization applies to the issuing account. Sharing a callback with unrelated card programs could decline other cards.

Configure each environment independently. Use server configuration for membership and the existing encrypted Admin settings for credentials. Never commit values.

| Server configuration | Meaning |
| --- | --- |
| ISSUING_TEST_COMPANY_ACCOUNT / ISSUING_LIVE_COMPANY_ACCOUNT | Approved issuing account open ID, matching the account selected in Admin |
| ISSUING_TEST_COMPANY_USERS / ISSUING_LIVE_COMPANY_USERS | Comma-separated Zulors user IDs from the company's authorized roster. Empty denies all. Active status and verified email are also required. |
| ISSUING_TEST_WEBHOOK_ACCOUNT / ISSUING_LIVE_WEBHOOK_ACCOUNT | Optional exact numeric webhook account ID confirmed for that issuing account |

Refresh Laravel configuration and restart queue workers after changing the roster. Removing membership blocks new orders and card detail reveals. In Remote Authorization mode it also blocks new authorizations. Freeze a revoked card with the issuer too. Do not remove the account binding or callback configuration while settlements are open.

In Acquiring Settings save the credentials, webhook secret and account selection. Save the COMMERCIAL program, order fee and monthly ceiling with ordering off first. Select the funding method while ordering is off. Register the signed issuing webhook and check the connection. Test connection reads configuration, cardholders, cards and transactions. It also probes GET /balances/current for optional master balance monitoring. If this alone returns 401 or 403, check the selected account and Balances Read on its scoped key in Airwallex. Retest with the same account after updating access. The diagnostic displays status only and never enables ordering. It does not verify write access, commercial approval or ledger funding. Card creation and lifecycle operations use Cardholders and Cards write scopes. Secure reveal uses PAN Tokens write.

- **Remote Authorization v2** is the default. Use an isolated callback with DECLINED fallback and store the shared secret. Avoid changing a shared issuer endpoint.
- **Reserved wallet funds** is a legacy alternative for separate installations. New orders in this mode require the explicit server switch `ISSUING_LIVE_ALLOW_RESERVED_ORDERS` or `ISSUING_TEST_ALLOW_RESERVED_ORDERS` (off by default). Existing funded cards retain their holds and controls. This method uses a user-selected allocation and issuer-enforced monthly and lifetime limits in USD. The account must support both limits without active remote authorization. No platform-wide issuing configuration is written. Test create, update, remaining limits, signed transactions and closure with your issuer before rollout. Changing methods with outstanding cards is blocked.

The presence of a saved secret alone does not verify webhook delivery. Test signed callbacks in the sandbox before enabling orders. A previously saved price for personalized cards does not set the new company card price.

## Reserved funds

Apply the schema migration before the updated application and workers. The encrypted draft includes a positive budget in cents, up to the monthly ceiling. The wallet locks that amount separately from the fee. A wallet deposit never silently increases a card budget. The available wallet balance excludes both card budgets and pending payments. Issuer refunds replenish the budget and may restore issuer monthly limits.

Use POST `/api/wallet/virtual-cards/{id}/move` with a unique UUID request_id, current_password, positive integer amount_cents and direction add, return or transfer. A transfer requires destination, another active card owned by the same wallet in the same environment. The per-user quota must permit two cards. An open card retains a lifetime ceiling of at least one cent. These are changes to spending limits within a wallet, not transfers on card networks.

The worker verifies the lifetime ceiling and remaining amount after each update. An ambiguous response leaves the reservation pending for reconciliation. A rejected destination returns released funds to the wallet. Check the move ID, phase and provider request ID on the admin card page. For an unresolved update compare issuer records before changing any hold. Closing returns only confirmed unused funds. If remaining limits are unavailable after closure, request issuer reconciliation. Pending merchant holds stay reserved.

Freeze revoked cards immediately at the issuer. The scheduled check is a backup. A membership change or local freeze request alone cannot stop issuer approvals until the issuer applies it. Monitor delayed events, overcaptures and review flags. Test signed callbacks on a sandbox account before rollout.

## Checkout and reconciliation

- POST /api/wallet/virtual-cards/draft validates billing and snapshots the current profile full name into the billing and nickname fields. A profile rename invalidates open drafts. The encrypted review expires after 30 minutes and is bound to the owner, session, mode, wallet, contact and issuer. Saved addresses are local billing records. Airwallex receives the verified delegate email.
- POST /api/wallet/virtual-cards takes only request_id from the review. Reuse it after a connection failure. Issuance is asynchronous. Review the order status before starting another order.
- USD purchases only. In Remote Authorization mode monthly limits use UTC calendar months. The local ceiling counts gross debits and outstanding holds for that period. Refunds credit the wallet without increasing the monthly ceiling. The issuer can impose a lower remaining limit.
- Sandbox company cards use a separate simulated $10 opening balance per wallet. They cannot debit or credit the production ledger. Financial integration tests must target the sandbox. Do not use random identities on a live account.
- Keep queue workers and the ten-minute virtual-cards:reconcile schedule running. Check processing orders, webhook history, account mismatches and settlement exceptions. An uncertain issue stays reserved until reconciliation matches the original request and delegate. Investigate unresolved cases with the issuer before any manual adjustment.
- Disable ordering to pause new applications. Leave settlement workers, callbacks and existing records intact. Do not roll back the schema after issuance.

## Card management and history

The Replace card action is a two-step close and reorder. It requires password confirmation and the current issue fee quote. The original card closes permanently. After confirmed closure the member reviews the billing details, nickname and a fresh budget and explicitly submits a new order. The new order has its own ID and issue fee. There is no guarantee that it will be accepted. Do not use this action to test a card you want to keep.

The wallet records the issue fee once the issuer confirms issuance. Authorizations move funds to pending holds. Cleared amounts and refunds post only their previously unposted differences. Zero-value verifications and declines remain in card history. A private wallet.card.changed event after commit requests a fresh read without sending card details. Webhook and worker delays affect when the change is visible.
