package com.zulors.app;

import android.net.Uri;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import org.robolectric.RuntimeEnvironment;
import java.util.Collections;
import java.util.Map;
import org.junit.Test;
import org.junit.runner.RunWith;
import org.robolectric.RobolectricTestRunner;
import org.robolectric.annotation.Config;
import static org.junit.Assert.*;

@RunWith(RobolectricTestRunner.class)
@Config(sdk = 34)
public class PackagedWebShellTest {
    private WebResourceRequest request(String url, String method) {
        return new WebResourceRequest() {
            @Override public Uri getUrl() { return Uri.parse(url); }
            @Override public boolean isForMainFrame() { return true; }
            @Override public boolean isRedirect() { return false; }
            @Override public boolean hasGesture() { return false; }
            @Override public String getMethod() { return method; }
            @Override public Map<String,String> getRequestHeaders() { return Collections.emptyMap(); }
        };
    }
    @Test public void onlyOwnedOriginAndPrefixMayBeIntercepted() {
        PackagedWebShell shell = new PackagedWebShell(RuntimeEnvironment.getApplication());
        assertNull(shell.intercept(request("https://evil.example/__zulors_app__/index.html", "GET")));
        assertNull(shell.intercept(request("https://zulors.com/api/bootstrap/app-shell", "GET")));
        assertNull(shell.intercept(request("https://zulors.com/__zulors_native_media__/private", "GET")));
        assertNull(shell.intercept(request("https://zulors.com/__zulors_app__/index.html", "POST")));
        assertNull(shell.intercept(request("http://zulors.com/__zulors_app__/index.html", "GET")));
    }
    @Test public void missingPackagedFilesNeverFallThroughToTheNetwork() {
        PackagedWebShell shell = new PackagedWebShell(RuntimeEnvironment.getApplication());
        WebResourceResponse result = shell.intercept(request("https://zulors.com/__zulors_app__/missing.js", "GET"));
        assertNotNull(result);
        assertEquals(404, result.getStatusCode());
        assertEquals(404, shell.intercept(request("https://zulors.com/__zulors_app__/../index.html", "GET")).getStatusCode());
    }
}
