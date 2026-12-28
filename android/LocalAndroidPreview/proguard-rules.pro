-keep class com.tiktok.** { *; }
-keep class com.android.billingclient.api.** { *; }
-keep class com.android.installreferrer.api.** { *; }
-keep class androidx.lifecycle.** { *; }

# JavaScript interfaces and the Application callback are invoked by WebView/reflection.
-keepclassmembers class * {
    @android.webkit.JavascriptInterface <methods>;
}
-keep class com.zulors.app.ZulorsApplication { public void onFirstVisualReady(); }
-keep class io.agora.** { *; }
-keep class com.zulors.app.* extends android.app.Service { *; }
-keep class com.zulors.app.* extends android.content.BroadcastReceiver { *; }
