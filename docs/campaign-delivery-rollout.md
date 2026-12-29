# Goal-based campaign delivery (testing only)

Develop, commit, push and deploy only from `zulors-testing` / `testing`. Production requires separate approval. Existing billing policy/rates, post interaction components and creator earnings remain authoritative. No per-comment pricing is added.

## Stages

Deploy additive migrations and frontend with `CAMPAIGN_DELIVERY_ENABLED=false`. Run regressions and preserve a private database backup. Enable `php artisan ads:delivery-rollout diagnostics` on the testing site only. It enables immutable traffic classes, bounded acknowledgment retries, measurements and goal reporting. Existing deliveries stay `historical_unknown`; do not relabel unknown history as real reach or rewrite financial history.

Real traffic excludes owner previews and feed-test accounts. QA deliveries can emit diagnostics but cannot charge or train relevance. Frontend event queues preserve actor scoping; telemetry is validated against actor, delivery, placement and approved creative version, deduplicated per stage/delivery, and never invokes billing. Observed exposure is explicitly distinct from an accepted billable/viewable impression. Network/429/5xx acknowledgments retry at 750/1500/3000 ms with the same delivery.

For real pilot participants, obtain explicit opt-in through existing user preference UI; configure `ADS_CAMPAIGN_RANKING_PILOT_USERS` with only the agreed participants. The command does not alter consent or enrol accounts. Anonymous/history/QA results are excluded from real performance. Enable `shadow` and observe at least 24 hours. Shadow does not attach a challenger delivery or charge it. Then `pilot10` uses stable user buckets across devices/placements. Organic feed flags stay unchanged, and the older ranking-v2 flag stays disabled.

`ads:report-delivery --days=14` reports objective/cohort/placement, real qualified reach and viewer-cluster bootstrap lift per 1000 eligible slots. Each objective needs 7 observed days, 1000 qualified exposures and 100 unique viewers per arm. Insufficient samples return `insufficient_data`, never a claimed improvement. The bootstrap uses 2000 resamples with a fixed seed and a 95% interval. Multiple objective comparisons are exploratory; operator review is mandatory and there is no automatic production promotion.

`pilot25` / `pilot50` refuse without sufficient, positive objective lift and `--reviewed`; review hide/report rates, playback failures, p95 selection latency <=100 ms, spend reconciliation and cost/result first. Any audience leak, duplicate charge, overspend or post interaction regression fails the gate. Use `off` to restore baseline ranking; retain schema, measurements, receipts and the monetary ledger. Restart only staging Horizon/Reverb on the current release after flag changes.

## Ranking and outcomes

Reuse the existing ranker, scoring weights, pacing and 30-impression smoothing/minimum. Awareness prioritises unseen candidates; engagement outcomes are distinct real viewers with a share, surviving attributed comment, or currently active post bookmark. Likes are auxiliary signals. Capture comment entity IDs for text and media publication paths so removed comments stop qualifying. Existing 7-day attribution authorization remains; organic post totals are not campaign outcomes. Hard audience/consent/moderation/funding constraints always precede ranking; 10% exploration never expands location/language. Existing 24-hour / 7-day caps and cross-placement cooldown remain enforced. Jobs/Marketplace keep their sector policies; new personalised ranking is initially limited to Feed/Reels/sidebar.

## Verification

- PHP: CampaignDeliveryMeasurementTest, CampaignRelevanceTest, PostEngagementIntegrityTest, FixedViewCampaignBudgetTest, AdBuilderWorkflowTest, MediaPublicationApiTest, CreatorMonetizationTest.
- Node: full `npm run test:ws`, including lost acknowledgment retry.
- Browser: `npm run test:campaign-delivery`, with FFmpeg available on PATH; covers mobile/desktop, CTA/no CTA, actual post actions, comments, share replay and tab refresh.
- Live testing: verify schema, public health, frozen cohorts, telemetry ACK, budget audit, Horizon, Reverb, report and cleanup disposable users/sessions. A new pilot cannot legitimately finish 24-hour shadow observation or a 7-day real-data performance gate in one implementation session.
