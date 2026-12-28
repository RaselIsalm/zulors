package com.zulors.app;

import android.app.Application;
import android.util.Log;

import com.tiktok.TikTokBusinessSdk;
import com.tiktok.TikTokBusinessSdk.TTConfig;

public final class ZulorsApplication extends Application {
    private static final String TAG = "ZulorsApplication";
    private static final String PRODUCTION_APP_ID = "com.zulors.app";

    @Override
    public void onCreate() {
        super.onCreate();
        WebViewStartup.prepare(this);
    }

    private boolean deferredStartupStarted;

    public void onFirstVisualReady() {
        if (deferredStartupStarted) return;
        deferredStartupStarted = true;
        new android.os.Handler(android.os.Looper.getMainLooper()).postDelayed(this::initializeTikTokSdk, 250L);
    }

    private void initializeTikTokSdk() {
        String appSecret = BuildConfig.TIKTOK_APP_SECRET;
        String tiktokAppId = BuildConfig.TIKTOK_APP_ID;

        if (!PRODUCTION_APP_ID.equals(BuildConfig.APPLICATION_ID)
                || appSecret == null || appSecret.trim().isEmpty()
                || tiktokAppId == null || tiktokAppId.trim().isEmpty()) {
            return;
        }

        try {
            TTConfig config = new TTConfig(getApplicationContext(), appSecret)
                    .setAppId(BuildConfig.APPLICATION_ID)
                    .setTTAppId(tiktokAppId);

            TikTokBusinessSdk.initializeSdk(config, new TikTokBusinessSdk.TTInitCallback() {
                @Override
                public void success() {
                    Log.i(TAG, "TikTok App Events SDK initialized.");
                }

                @Override
                public void fail(int code, String message) {
                    Log.w(TAG, "TikTok App Events SDK initialization failed (code " + code + ").");
                }
            });
        } catch (RuntimeException exception) {
            Log.w(TAG, "TikTok App Events SDK could not be initialized.", exception);
        }
    }
}
