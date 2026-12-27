package com.zulors.app;

import android.content.Context;
import android.net.Uri;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import androidx.webkit.WebViewAssetLoader;
import java.io.ByteArrayInputStream;
import java.util.Collections;
import java.util.HashSet;
import java.util.Set;
import org.json.JSONArray;

/** Only APK-owned files on the configured HTTPS origin may use this loader. */
final class PackagedWebShell {
    static final String PREFIX = "/__zulors_app__/";
    private final WebViewAssetLoader loader;
    private final String host;
    private final int port;
    private final Set<String> files = new HashSet<>();
    private boolean available;

    PackagedWebShell(Context context) {
        Uri origin = Uri.parse(BuildConfig.APP_URL);
        host = origin.getHost();
        port = origin.getPort() == -1 ? 443 : origin.getPort();
        try (java.io.InputStream stream = context.getAssets().open("files.json")) {
            java.io.ByteArrayOutputStream bytes = new java.io.ByteArrayOutputStream();
            byte[] buffer = new byte[4096]; int size;
            while ((size = stream.read(buffer)) != -1) bytes.write(buffer, 0, size);
            JSONArray entries = new JSONArray(bytes.toString("UTF-8"));
            for (int i = 0; i < entries.length(); i++) files.add(entries.getString(i));
            available = "https".equals(origin.getScheme()) && files.contains("index.html");
        } catch (Exception ignored) { available = false; }
        loader = new WebViewAssetLoader.Builder().setDomain(host)
            .addPathHandler(PREFIX, new WebViewAssetLoader.AssetsPathHandler(context)).build();
    }

    void installServiceWorkerLoader() {
        if (androidx.webkit.WebViewFeature.isFeatureSupported(androidx.webkit.WebViewFeature.SERVICE_WORKER_BASIC_USAGE)) {
            androidx.webkit.ServiceWorkerControllerCompat.getInstance().setServiceWorkerClient(new LocalWorkerClient(this));
        }
    }
    private static final class LocalWorkerClient extends androidx.webkit.ServiceWorkerClientCompat {
        private final PackagedWebShell shell;
        LocalWorkerClient(PackagedWebShell shell) { this.shell = shell; }
        @Override public WebResourceResponse shouldInterceptRequest(WebResourceRequest request) {
            return shell.intercept(request);
        }
    }

    boolean isAvailable() { return available && BuildConfig.ENABLE_PACKAGED_SHELL; }
    String launchUrl() { return Uri.parse(BuildConfig.APP_URL).buildUpon().path(PREFIX + "index.html").clearQuery().fragment(null).build().toString(); }
    WebResourceResponse intercept(WebResourceRequest request) {
        Uri uri = request.getUrl();
        int actualPort = uri.getPort() == -1 ? 443 : uri.getPort();
        if (!"GET".equals(request.getMethod()) || !"https".equals(uri.getScheme())
            || !host.equals(uri.getHost()) || actualPort != port || uri.getUserInfo() != null
            || uri.getPath() == null || !uri.getPath().startsWith(PREFIX)) return null;
        String file = uri.getPath().substring(PREFIX.length());
        if (!isAvailable() || !files.contains(file) || file.contains("..") || file.contains("\\")) {
            return new WebResourceResponse("text/plain", "UTF-8", 404, "Not Found", Collections.emptyMap(), new ByteArrayInputStream(new byte[0]));
        }
        return loader.shouldInterceptRequest(uri);
    }
}
