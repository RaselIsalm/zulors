# Android packaged Home: implementation and release gates

Returning users-এর Home প্রথমে APK-এর HTML/CSS/JS ও একই viewer-এর সর্বোচ্চ তিনটি safe cached card দিয়ে আসে। Fresh API data পরে আসে। Website-এর existing Home components, logo, fonts ও colors পুনর্ব্যবহার করা হয়েছে। Startup code/API package version আলাদা: packaged frontend বদলাতে APK update লাগবে।

## Runtime

- `GET /api/bootstrap/app-shell` returns schema 1, enabled switch, public runtime embeds, current authenticated viewer, feed-policy version and public realtime configuration. It is `private, no-store`. Blocked/suspended = 403; onboarding = 409 with a same-origin destination. Existing bootstrap API remains compatible.
- Website and API use `RuntimeEmbeds`; APK export is guest-only. No session, CSRF token, user records or signing secret is exported.
- APK-owned files are intercepted only under `/__zulors_app__/` on the configured HTTPS origin. API, OAuth and native media preview paths bypass the asset loader. Service worker interception uses the same allowlist.
- Cached viewer is display state. API requests and realtime subscriptions wait for live session verification. Viewer/policy changes clear the startup snapshot and load the live site once. Session rejection clears remembered data. Offline returning Home remains visible; online/focus retries validation. No cached permissions authorize actions.
- First visual and interactive Home are separate signals. Home readiness requires a rendered card and text; Android `reportFullyDrawn` waits for interactive Home during packaged startup. Neither signal claims fresh network data or decoded video is ready.
- WebView provider startup is shared between Application and Activity. Credential setup, legacy cleanup, updates, analytics, sockets, sound engine, upload outbox and noninitial editor modules run on demand or after the initial visual.

## Build

```sh
npm run build:android-shell
VERSION_NAME=1.0.28 BUILD_MACROBENCHMARK_TESTS=true \
  zsh android/LocalAndroidPreview/build-play-production.command
```

The packaged JS graph (including the packaged entry and mobile application static imports) has a 200,000 byte gzip gate. All emitted mobile route chunks and dependencies are included. The gate checks bundle size, not actual startup time. `PACKAGED_SHELL_ENFORCE_BUDGET=false` is only for diagnostic builds; it must not be used for release sign-off.

Release uses R8, explicit bridge/SDK keep rules and the existing upload key. The TikTok Billing dependency was aligned with the SDK's Billing 8 adapter. TikTok event reporting still requires its own configured secret; startup work does not enable reporting.

## Device acceptance

The installed Xiaomi Play build uses a different signing certificate from the upload key. Update through a Play internal testing track to preserve app data. Do not uninstall or clear the existing app without explicit data-loss authorization. Samsung must also be connected before claiming results for it.

1. Publish compatible backend/web assets to the test environment first. Run the cached, offline, empty/stale cache, guest, blocked, account/policy-change, theme, notification, OAuth, Messenger and upload scenarios.
2. Collect a baseline profile with the separate `StartupBaselineProfile` instrumentation class. Copy the **generated** baseline/startup profiles to `android/LocalAndroidPreview/profiles/baseline-prof.txt` and `startup-prof.txt`, then rebuild. The build consumes these files when present; no measured profile is fabricated.
3. Run `StartupMacrobenchmark` against the signed, signed-in candidate on both physical devices. The test performs 30 cold and 30 hot launches, records initial and full display timing, and requires the cached Home card and navigation controls to appear. Preserve Perfetto traces; verify actual taps and visual parity.
4. Supplemental installed-build diagnostics:

```sh
python3 scripts/android/measure-startup.py --serial DEVICE_SERIAL \
  --runs 30 --output /tmp/zulors-startup-candidate.json
```

Acceptance: process-start to interactive Home p75 ≤ 1,000 ms, p95 ≤ 1,500 ms; hot resume p95 ≤ 300 ms; tap response p95 ≤ 100 ms. The supplemental script's Activity-relative markers alone cannot pass the process-start target.

Roll out only after device acceptance. `PACKAGED_SHELL_ENABLED=false` disables local boot after the next configuration refresh and selects the live site on subsequent launches. Older APKs continue using the website. Record source revision, APK/AAB hashes, profile provenance, device/provider versions, network/cache conditions, fallback rate and crash/ANR results with every release.

No production deployment, Play Console upload, new-candidate installation or one-second performance sign-off is implied by a successful local build or browser fixture.

## Local verification — 2026-12-27

Production candidate: **1.0.28 / 1798319408**. Signed APK and Play-upload AAB are in `android/LocalAndroidPreview/build/latest/`. Their 336 packaged assets and application DEX are identical; APK signature verification, AAB signature verification and bundletool validation passed. The AAB and APK store the merged dependency profiles in different standard locations. A device-generated Zulors startup profile has **not** been collected.

- Initial packaged JavaScript: **199,182 bytes gzip**, within the 200,000 byte gate.
- Node: **390 passed**. Android release unit tests: **52 passed**. Browser fixture: **13 scenarios passed**, including offline cache, session rejection, account/policy change, runtime disable, storage denial, legacy-provider compatibility and dark theme.
- App-shell API/performance checks: **9 tests / 32 assertions passed**. Broader PHP checks: **49 tests / 221 assertions**, with **4 existing environment-dependent skips**.
- Full website production build passed. Benchmark APK builds successfully and is self-instrumenting (`com.zulors.benchmark`), as required to measure the target app externally.

The new candidate has not replaced the Xiaomi Play-installed app because its Play signing certificate differs from this upload key. Existing app data remains intact. Use Play internal testing for the update after deploying the compatible endpoint/web assets. Samsung is not connected. The earlier **3.84 / 3.33 / 3.35 s** readings belong to the installed **1.0.25** build, not this candidate.

**Remaining release gates:** compatible backend deployment, internal-track installation, actual baseline-profile collection, physical Xiaomi/Samsung cold/hot/tap and visual checks, and crash/ANR observation. The one-second goal and final production sign-off remain unverified.

### Xiaomi production APK check — 2026-12-27

The user authorized removal of the old Play-signed app and its local data. Production-signed **1.0.28 / 1798319408** installed on Xiaomi M2010J19CI (Android 12, Google WebView 159.0.8154.107). Login succeeded and the Home/feed was visibly rendered. Fresh install initially landed at login; that launch did not contain a saved feed.

Four signed-in cold launches measured `home_content_ready` at **5.10 s, 4.90 s, 4.55 s, and 4.39 s** (median **4.73 s**, mean **4.74 s**). The native logo cover was removed at **2.12 s, 2.09 s, 2.17 s, and 2.10 s** (median **2.11 s**). Android `am start -W` Activity totals were **778, 754, 723, 775 ms**. Three process-preserving resumes were **174, 169, and 160 ms**. Activity markers start in Activity `onCreate`, so those are device diagnostics, not system process-start measurements.

All four cold runs logged `packaged_shell_fallback`; the last isolated run reported `no_cached_home`. Thus the local shell did not serve a saved feed in these samples, and live-site startup plus network/rendering extended Home readiness. There are no production cookies or credentials in this report.

An external Macrobenchmark diagnostic was attempted on the same device. Android Studio Device Mirroring was active, and Macrobenchmark intentionally rejected timing because screen mirroring skews results. No device-mirroring suppression was applied. A process-start-to-Home Macrobenchmark result remains unavailable. Xiaomi timing JSON and marker logs are in the ignored `android/LocalAndroidPreview/build/device-startup-check/` directory.

**Outcome:** the requested production APK is installed and Home works after login, but it does **not** meet the one-second goal. Investigate why the signed-in device has no reusable shell snapshot and test again without Android Studio screen mirroring before performance sign-off.
