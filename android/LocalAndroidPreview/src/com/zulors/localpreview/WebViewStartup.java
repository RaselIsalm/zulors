package com.zulors.app;

import android.content.Context;
import android.os.Handler;
import android.os.Looper;
import androidx.webkit.WebViewCompat;
import androidx.webkit.WebViewOutcomeReceiver;
import androidx.webkit.WebViewStartUpConfig;
import androidx.webkit.WebViewStartUpResult;
import androidx.webkit.WebViewStartupException;
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/** Application and Activity share one async provider startup, never a kept-alive service. */
final class WebViewStartup {
    interface Listener { void ready(Throwable error); }
    private static boolean started, finished;
    private static Throwable failure;
    private static final List<Listener> listeners = new ArrayList<>();
    private static final Handler MAIN = new Handler(Looper.getMainLooper());

    static void prepare(Context context) { whenReady(context, null); }
    static synchronized void whenReady(Context context, Listener listener) {
        if (finished) { if (listener != null) MAIN.post(() -> listener.ready(failure)); return; }
        if (listener != null) listeners.add(listener);
        if (started) return;
        started = true;
        ExecutorService executor = Executors.newSingleThreadExecutor();
        try {
            WebViewCompat.startUpWebView(context.getApplicationContext(), new WebViewStartUpConfig.Builder(executor).build(),
                new WebViewOutcomeReceiver<WebViewStartUpResult, WebViewStartupException>() {
                    @Override public void onResult(WebViewStartUpResult result) { complete(null); executor.shutdown(); }
                    @Override public void onError(WebViewStartupException error) { complete(error); executor.shutdown(); }
                });
        } catch (Throwable error) { complete(error); executor.shutdown(); }
    }
    private static synchronized void complete(Throwable error) {
        if (finished) return;
        failure = error; finished = true;
        for (Listener listener : listeners) MAIN.post(() -> listener.ready(error));
        listeners.clear();
    }
}
