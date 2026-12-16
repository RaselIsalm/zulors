# Home Feed startup reliability

## What this release changes

- Mobile and desktop clients share an in-flight first-page request across startup, `pageshow`, focus, online, and refresh activity. An explicit refresh or user retry can replace that request; an older request cannot clear the newer request's state.
- First-page requests make up to three attempts for transient network, timeout, 425, 429, and 5xx failures, with short jitter between attempts. A long `Retry-After` is respected by stopping automatic retries and leaving recovery to the Retry action.
- Home keeps cached posts visible while refreshing. A valid empty feed gets the existing empty state plus a Discover people action; a failed feed gets a distinct error and Retry action.
- Story suggestions and Follow recommendations load independently from Home posts. Cached content stays visible; empty rows get skeletons, failures get Retry, and both reload when the signed-in account changes.
- Sampled client telemetry records time to first visible post, initial failures and cancellations, and Story/Follow suggestion outcomes. Payloads contain no user IDs or post IDs.

The `home_feed_startup_v1` feature is disabled by default in configuration. The request coalescing and bounded initial retry protections are always active. The flag controls the optional warm-first-page behavior when a later refresh finds no posts; enabling it can be canaried per viewer through `FeatureRolloutService`.

## Rollout and rollback

Deploy this code with the feature disabled, inspect the new `home_feed_first_post`, `home_feed_initial_failure`, `home_feed_initial_abort`, `story_suggestions_failure`, and `recommendations_failure` events, then enable a small viewer cohort:

```sh
php artisan features:rollout home_feed_startup_v1 --percentage=1
php artisan features:rollout home_feed_startup_v1 --percentage=5
php artisan features:rollout home_feed_startup_v1 --percentage=25
php artisan features:rollout home_feed_startup_v1 --percentage=50
php artisan features:rollout home_feed_startup_v1 --percentage=100
```

At each step compare first-visible-post latency, initial failure rate, cancellation rate, API p95/status counts, and client reports by platform, network, and device-memory bucket. Pause expansion if errors or latency rise against the pre-release baseline. Roll back the optional warm behavior with:

```sh
php artisan features:rollout home_feed_startup_v1 --disable
```

The release rollback for the request-coordination code itself is the previous frontend/backend release. Do not use production load tests; run capacity tests against staging with synthetic accounts and representative peak traffic.

## Verification

```sh
npm run build:vite
npm run test:ws
./vendor/bin/phpunit tests/Feature/ColdStartTimelineFeedTest.php
node tests/browser/home-feed-startup.mjs
```

The browser regression holds the initial Feed response while firing browser lifecycle refreshes, checks one first-page request, then tests three transient failures followed by user Retry. It runs Android-sized Chromium and desktop Chromium, and runs iPhone WebKit when that Playwright runtime is installed. Release acceptance still requires hands-on checks in Samsung production WebView, Android Chrome, iPhone Safari/PWA, and desktop Safari/Chrome, including fresh sign-up, cached sign-in, empty feed, slow/offline recovery, account switching, and back navigation.
