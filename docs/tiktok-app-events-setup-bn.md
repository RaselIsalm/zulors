# TikTok App Events SDK (Android)

Only production builds include TikTok App Events SDK, its repository, manifest permission, and initialization. Local preview builds do not include or initialize TikTok SDK.

## Credentials

The TikTok App ID is the public app identifier from Events Manager. The App Secret must be a newly rotated value because the previous value was exposed in a chat. Do not put the secret in Git, screenshots, or messages.

After rotating the secret, build signed production APK and AAB with the same version code. This reads the existing Play signing values from the ignored local file and prompts for the TikTok secret without displaying it:

```bash
set -a
source "$PWD/LocalAndroidPreview/.env.play-upload-key"
set +a
read -rs 'TIKTOK_APP_SECRET?New TikTok App Secret (hidden): '
export TIKTOK_APP_SECRET
export TIKTOK_APP_ID=7723528191532613640
export EXTERNAL_APP_DIR="$PWD/LocalAndroidPreview"
export APP_MODE=production BUILD_TYPE=release RUN_UPLOAD_TESTS=false
export VERSION_NAME=1.0.9 VERSION_CODE="$(date +%s)"
ARTIFACT_TYPE=apk bash android/LocalAndroidPreview/build-local.sh
ARTIFACT_TYPE=bundle bash android/LocalAndroidPreview/build-local.sh
unset TIKTOK_APP_SECRET
```

The build script writes these values into the generated Android `BuildConfig` so the SDK can initialize. Generated Android build files and artifacts are ignored by Git. The secret is still present inside any APK/AAB built with it, as required by TikTok's SDK configuration.

## Verify in Events Manager

After installing the production-ID APK on an Android device, open the app and check the app's **Test event** and **Diagnostics** tabs in TikTok Events Manager. SDK install and launch events need a build containing the SDK and a real app launch. This setup does not publish or upload the app to Google Play.

TikTok SDK setup guide: https://business-api.tiktok.com/gateway/docs/index?doc_id=1739585434183746&language=ENGLISH
