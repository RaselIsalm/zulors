# Zulors company virtual cards

## Provisioning

Leave ordering disabled until the issuer confirms the commercial use case and provides a dedicated account or isolated callback scope. Remote authorization applies to the issuing account. Sharing a callback with unrelated card programs could decline other cards.

Configure each environment independently. Use server configuration for membership and the existing encrypted Admin settings for credentials. Never commit values.

| Server configuration | Meaning |
| --- | --- |
| ISSUING_TEST_COMPANY_ACCOUNT / ISSUING_LIVE_COMPANY_ACCOUNT | Approved issuing account open ID, matching the account selected in Admin |
| ISSUING_TEST_COMPANY_USERS / ISSUING_LIVE_COMPANY_USERS | Comma-separated Zulors user IDs from the company's authorized roster. Empty denies all. Active status and verified email are also required. |
| ISSUING_TEST_WEBHOOK_ACCOUNT / ISSUING_LIVE_WEBHOOK_ACCOUNT | Optional exact numeric webhook account ID confirmed for that issuing account |

Refresh Laravel configuration and restart queue workers after changing the roster. Removing membership denies new authorizations and reveals. Freeze a revoked card with the issuer too. Do not remove the account binding or callback configuration while settlements are open.

In Acquiring Settings save the credentials, webhook secret and account selection. Save the COMMERCIAL program, order fee and monthly ceiling with ordering off first. Configure both callback URLs displayed for the chosen mode. Use Remote Authorization v2 with DECLINED fallback, store the shared secret, then check the connection. The presence of a saved secret alone does not verify webhook delivery. Test signed callbacks in the sandbox before enabling orders. A previously saved price for personalized cards does not set the new company card price.

## Checkout and reconciliation

- POST /api/wallet/virtual-cards/draft validates billing and optional nickname. The encrypted review expires after 30 minutes and is bound to the owner, session, mode, wallet, contact and issuer. Saved addresses are local billing records. Airwallex receives the verified delegate email.
- POST /api/wallet/virtual-cards takes only request_id from the review. Reuse it after a connection failure. Issuance is asynchronous. Review the order status before starting another order.
- USD purchases only. Monthly limits use UTC calendar months. The local ceiling counts gross debits and outstanding holds for that period. Refunds credit the wallet without increasing the monthly ceiling. The issuer can impose a lower remaining limit.
- Sandbox company cards use a separate simulated $10 opening balance per wallet. They cannot debit or credit the production ledger. Financial integration tests must target the sandbox. Do not use random identities on a live account.
- Keep queue workers and the ten-minute virtual-cards:reconcile schedule running. Check processing orders, webhook history, account mismatches and settlement exceptions. An uncertain issue stays reserved until reconciliation matches the original request and delegate. Investigate unresolved cases with the issuer before any manual adjustment.
- Disable ordering to pause new applications. Leave settlement workers, callbacks and existing records intact. Do not roll back the schema after issuance.
