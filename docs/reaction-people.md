# Post and Reels reaction people

The emoji/heart control still changes a reaction. Its adjacent count opens a searchable people dialog. Chat and Story reaction lists are unchanged. Mobile and desktop use the same lazily loaded list, existing icon maps, avatar, follow buttons and theme tokens.

## API and storage

`GET /api/timeline/post/{hashId}/reactions` requires Sanctum authentication and an active viewer. It accepts `q` (name/username, up to 100 characters), `reaction` (emoji ID), `cursor`, `limit` (default 30, maximum 50), and optional `user_id` for refreshing a displayed person's permissions after following.

`data` contains identity, avatar URL, profile URL, verified state, reaction IDs, relationship, permissions and visible active Story metadata. `meta` contains unique visible `people_count`, filtered `matching_count`, per-emoji counts, separate `test_count` and `next_cursor`. Aggregate reaction counts can exceed unique people when multiple reactions are enabled, and blocked/inactive people do not appear. Automatic test assignments are not represented as people who actually reacted.

The reader uses indexed `post_reaction_memberships`; the legacy reaction JSON remains compatible with older apps. New posts start ready. Post reaction toggles lock the parent and update both stores transactionally; a Reaction observer also indexes the existing bulk engagement writers, which already hold the parent lock. Legacy posts are indexed in chunks under the same lock:

```sh
php artisan reactions:backfill-people --no-interaction
# Optional reconciliation; repeatable and leaves legacy reactions unchanged:
php artisan reactions:backfill-people --force --no-interaction
```

Membership is unique by post/user/emoji and pagination orders by user ID, not an invented historical reaction time. An unindexed post returns 503 until prepared. Deployment runs the migration and backfill before reopening the site. Set `POST_REACTION_PEOPLE_ENABLED=false` and rebuild the configuration cache to disable the feature; retain the additive table during rollback.

Message requires an accepted outgoing follow plus the same server contact policy used by chat. Chat creation/send continues to recheck current access. Story rings include only active, unexpired, audience-accessible frames; selected-user Stories currently have no persisted recipient list, so remain owner-only. Profile identity remains visible for private accounts where the existing profile rules permit it.

Each compact row shows avatar, name, verified badge and username, with a centered Follow/Requested action or a privacy-permitted Message action on the right. The viewer's own row has no action. Avatar, name and username all open the profile, including avatars with a Story ring. The profile provides its normal Story entry. Fresh relationship responses include `observed_at`, so state cached by another page cannot incorrectly hide Message. A confirmed Follow refreshes only that person's permission without resetting the list.

Reaction counts prefetch the lazy dialog on hover, focus and touch, and show a closeable loading state immediately while its code loads. Count tap/hold opens people; emoji tap toggles, while holding an emoji/heart for 350 ms opens the picker and suppresses the release click. Movement cancels the hold for scrolling.

## Verification

```sh
php -d memory_limit=1G vendor/bin/phpunit tests/Feature/PostReactionPeopleTest.php tests/Feature/AutoTestReactionsTest.php tests/Feature/StoryRailTest.php tests/Feature/StoryLikesTest.php tests/Feature/StoryProcessingVisibilityTest.php tests/Feature/BulkTestAccountFollowPublisherTest.php
php -d memory_limit=1G vendor/bin/phpunit tests/Feature/PublicationFinalizerTest.php tests/Feature/ChatMessageIdempotencyAndForwardingTest.php
npm run build
PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH='/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' node tests/browser/reaction-people.mjs
```

The API suite covers 100,000 real membership rows, whole-list search, indexed keyset pagination, bounded query count, permissions, audience privacy, legacy backfill and add/change/remove consistency. Browser fixtures render the actual Vue components and icons with controlled API responses, rather than claiming to authenticate into production.

| Environment | Cases |
| --- | --- |
| Chromium mobile/tablet/desktop | 320×568, 390×844, 430×932, 768×600, 1280×800; light/dark |
| Short viewport/landscape | 390×440, 844×390; header/search/filter/list and close remain reachable |
| Enlarged text | 200% font with a short viewport; long Bengali names wrap |
| Interactions | Count does not toggle; search/reset/empty; next page; fresh cached follow state; Follow → Message; privacy-denied/requested/self rows; avatar/name/username profile routing; centered action label; emoji tap/hold/movement; count hold; Close/Escape; media visibility events |
| Production | Deployed source/assets, schema/readiness/index consistency, authenticated read-only controller requests, public HTTP authentication checks |
| Signed Android release | Signature, packaged modules/CSS, install without clearing user data, cold launch, actual viewport and reaction list when device input is available |
| iOS Safari/WKWebView | Requires an available iOS device/browser; Chromium emulation does not count as a pass |

Before Play publication, manually verify keyboard search, Android Back, real Story return, playback pause/resume (including an already paused Reel), and successful/denied Follow/Message using disposable accounts. A device that rejects injected input cannot be reported as passing those native interaction cases. Provide the signed APK for user testing before creating/publishing the Play release.
