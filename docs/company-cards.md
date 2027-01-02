# Zulors company virtual cards

## Wallet-linked checkout

In Wallet-linked mode Airwallex authorizes purchases against each card's USD spending limits and settles them against the issuing account. Each card maps to its member's Zulors wallet. For a $10 spendable wallet and a $1 issue fee, Zulors reserves the fee, sets a $9 lifetime cap and posts the fee once the issuer confirms the controls. A $5 authorization webhook places a $5 hold in that member's wallet. Clearing posts the $5 and releases the hold, leaving $4 available. A reversal of the pending authorization releases the hold and restores $9. Ad credits only fund eligible campaigns.

The wallet and card dashboard refresh on private card events. Run the queue worker and broadcaster. The dashboard takes the lower of cash available and remaining issuer controls. Deposits increase available cash and queue a lifetime cap refresh. A fully used lifetime cap leaves no spendable funds. For a card with no prior spend and no available cash, Zulors requests a $0.01 lifetime cap with all transactions blocked because [Airwallex requires positive limits](https://www.airwallex.com/docs/api/issuing/cards/create). The card stays active with $0 spendable once that block is confirmed. A deposit can lift this wallet block after the limits sync. A user freeze stays in place until the user requests reactivation. Unverified controls, account restrictions and settlement exceptions can still require a protective freeze. A wallet withdrawal, send or balance reduction waits for a confirmed lower issuer limit before posting. Admins can see the debit amount, status and confirmed issuer remainder on the card detail page. Use a saved country or the optional trusted web server variable `ZULORS_TRUSTED_COUNTRY` (ISO alpha-2) for location hints. Set it at the trusted proxy boundary, independently of client headers.

The order button requires available cash at least equal to the configured fee. A zero fee permits a free order with an empty wallet. For a paid order, the fee is reserved once. The issuer must confirm a USD monthly ceiling and a lifetime cap no higher than the available cash after reservation. The issuer can also return a default per-transaction ceiling. Duplicate intervals or an ambiguous cap fail verification.

## Order gates and rollout

Run the wallet-owner migration while writes are quiescent. A duplicate user ID stops the migration before any DDL. Reconcile each wallet history and restart the migration after resolving duplicate owners. Never combine balances automatically. The unique owner key enforces the existing one-wallet relationship. Funded spending controls are separate reservations in that wallet.

The COMMERCIAL program uses a company issuer account and per-user DELEGATE profiles. In **Ordering, limits and callbacks → Company member list**, choose the correct mode, look up a Zulors user ID, verify the identity and record the approved membership. Only record approval for people covered by the issuer program. An authorized company roster service can call `php artisan virtual-cards:member live USER_ID approve` after issuer approval or use `revoke` to deny new access. Use `test` for the sandbox roster. Explicit decisions are scoped by issuer and mode and override the original server list. Revoke queues a freeze. Verify the resulting issuer status. After importing the approved roster, remove the old environment list and refresh configuration. Personal self-service requires written program approval, the appropriate individual cardholder type, consent, verified identity and eligibility decisions from the approved onboarding service.

New orders default to Remote Authorization v2, which uses a dedicated scope, signed requests and a DECLINED fallback. Wallet-linked orders use issuer controls and signed transaction webhooks. Offline, late or forced settlements still need reconciliation against the master ledger. Review unreserved clearing in Settlement exceptions. Both funding methods permit one open card per member. Closing a card preserves transaction history and outstanding merchant holds.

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
- **Wallet-linked card limits** uses the dedicated issuing account's spending controls and the signed issuing webhook. `ISSUING_LIVE_ALLOW_LEGACY_LINKED_ORDERS` and `ISSUING_TEST_ALLOW_LEGACY_LINKED_ORDERS` default to false and control new orders. After setting the switch for the intended environment, refresh Laravel configuration and restart the workers. In Acquiring Settings → Ordering, limits and callbacks, select the mode and save **Wallet-linked card limits** with ordering unchecked. Run **Check Live setup** or **Check Test setup** and verify the spending controls and required reads. After validating the signed webhook and issue lifecycle in the sandbox, check **Enable card ordering** and save. Approve members through the existing company roster. Allow one open card per member across applications and retries in each environment.
- **Reserved wallet funds** is a legacy alternative for separate installations. New orders in this mode require the explicit server switch `ISSUING_LIVE_ALLOW_RESERVED_ORDERS` or `ISSUING_TEST_ALLOW_RESERVED_ORDERS` (off by default). Existing funded cards retain their holds and controls. This method uses a user-selected allocation and issuer-enforced monthly and lifetime limits in USD. The account must support both limits without active remote authorization. No platform-wide issuing configuration is written. Test create, update, remaining limits, signed transactions and closure with your issuer before rollout. Changing methods with outstanding cards is blocked.

The presence of a saved secret alone does not verify webhook delivery. Test signed callbacks in the sandbox before enabling orders. A previously saved price for personalized cards does not set the new company card price.

## Reserved funds

Apply the schema migration before the updated application and workers. The encrypted draft includes a positive budget in cents, up to the monthly ceiling. The wallet locks that amount separately from the fee. A wallet deposit never silently increases a card budget. The available wallet balance excludes both card budgets and pending payments. Issuer refunds replenish the budget and may restore issuer monthly limits.

Use POST `/api/wallet/virtual-cards/{id}/move` with a unique UUID request_id, current_password, positive integer amount_cents and direction add, return or transfer. A transfer requires destination, another active card owned by the same wallet in the same environment. The per-user quota must permit two cards. An open card retains a lifetime ceiling of at least one cent. These are changes to spending limits within a wallet, not transfers on card networks.

The worker verifies the lifetime ceiling and remaining amount after each update. An ambiguous response leaves the reservation pending for reconciliation. A rejected destination returns released funds to the wallet. Check the move ID, phase and provider request ID on the admin card page. For an unresolved update compare issuer records before changing any hold. Closing returns only confirmed unused funds. If remaining limits are unavailable after closure, request issuer reconciliation. Pending merchant holds stay reserved.

Freeze revoked cards immediately at the issuer. The scheduled check is a backup. A membership change or local freeze request alone cannot stop issuer approvals until the issuer applies it. Monitor delayed events, overcaptures and review flags. Test signed callbacks on a sandbox account before rollout.

## Checkout and reconciliation

- POST /api/wallet/virtual-cards/draft validates billing and snapshots the current profile full name into the billing and nickname fields. A profile rename invalidates open drafts. The encrypted review expires after 30 minutes and is bound to the owner, session, mode, wallet, contact and issuer. Saved addresses are local billing records. Airwallex receives the verified delegate email.
- POST /api/wallet/virtual-cards takes only request_id from the review. Reuse it after a connection failure. Linked orders attempt issuance in the request. Pending or uncertain results continue through the queue and reconciler. Review the order status before starting another order.
- USD purchases only. In Remote Authorization mode monthly limits use UTC calendar months. The local ceiling counts gross debits and outstanding holds for that period. Refunds credit the wallet without increasing the monthly ceiling. The issuer can impose a lower remaining limit.
- Sandbox company cards use a separate simulated $10 opening balance per wallet. They cannot debit or credit the production ledger. Financial integration tests must target the sandbox. Do not use random identities on a live account.
- Keep queue workers and the ten-minute virtual-cards:reconcile schedule running. Check processing orders, webhook history, account mismatches and settlement exceptions. An uncertain issue stays reserved until reconciliation matches the original request and delegate. Investigate unresolved cases with the issuer before any manual adjustment.
- Disable ordering to pause new applications. Leave settlement workers, callbacks and existing records intact. Do not roll back the schema after issuance.

## Card management and history

The Replace card action is a two-step close and reorder. It requires password confirmation and the current issue fee quote. The original card closes permanently. After confirmed closure the member reviews the billing details, nickname and a fresh budget and explicitly submits a new order. The new order has its own ID and issue fee. There is no guarantee that it will be accepted. Do not use this action to test a card you want to keep.

The wallet records the issue fee once the issuer confirms issuance. Authorizations move funds to pending holds. Cleared amounts and refunds post only their previously unposted differences. Zero-value verifications and declines remain in card history. A private wallet.card.changed event after commit requests a fresh read without sending card details. Webhook and worker delays affect when the change is visible.
