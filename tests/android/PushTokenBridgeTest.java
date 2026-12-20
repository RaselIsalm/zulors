package com.zulors.app;

import android.content.Context;
import org.junit.Before;
import org.junit.Test;
import org.junit.runner.RunWith;
import org.robolectric.RobolectricTestRunner;
import org.robolectric.RuntimeEnvironment;
import org.robolectric.annotation.Config;
import java.io.ByteArrayInputStream;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import static org.junit.Assert.*;

@RunWith(RobolectricTestRunner.class)
@Config(manifest = Config.NONE, sdk = 28)
public class PushTokenBridgeTest {
    private Context context;

    @Before public void reset() {
        context = RuntimeEnvironment.getApplication();
        context.getSharedPreferences("zulors_push", Context.MODE_PRIVATE).edit().clear().commit();
    }

    @Test public void syncMarksSuccessOnlyAfterHttpSuccessAndSendsWebViewSessionCookies() throws Exception {
        FakeConnection connection = new FakeConnection(200);
        assertTrue(PushTokenBridge.postToken(context, "test-token", "session=abc; XSRF-TOKEN=csrf%2Bvalue", connection));
        assertNotNull(context.getSharedPreferences("zulors_push", Context.MODE_PRIVATE).getString("sync_signature", null));
        assertEquals("session=abc; XSRF-TOKEN=csrf%2Bvalue", connection.getRequestProperty("Cookie"));
        assertEquals("csrf+value", connection.getRequestProperty("X-XSRF-TOKEN"));
        assertNotNull(connection.getRequestProperty("Origin"));
        assertFalse(connection.getInstanceFollowRedirects());
        assertTrue(connection.output.toString("UTF-8").contains("test-token"));
    }

    @Test public void unauthorizedOrFailedSyncDoesNotCreateSuccessSignature() throws Exception {
        for (int status : new int[] {401, 419, 500, 302}) {
            assertFalse(PushTokenBridge.postToken(context, "test-token", "session=abc", new FakeConnection(status)));
            assertNull(context.getSharedPreferences("zulors_push", Context.MODE_PRIVATE).getString("sync_signature", null));
        }
    }

    private static class FakeConnection extends HttpURLConnection {
        final ByteArrayOutputStream output = new ByteArrayOutputStream();
        final int status;
        FakeConnection(int status) throws Exception {
            super(new URL("https://zulors.com/api/settings/devices/push-token"));
            this.status = status;
        }
        @Override public int getResponseCode() { return status; }
        @Override public OutputStream getOutputStream() { return output; }
        @Override public InputStream getInputStream() { return new ByteArrayInputStream(new byte[0]); }
        @Override public InputStream getErrorStream() { return getInputStream(); }
        @Override public void disconnect() {}
        @Override public boolean usingProxy() { return false; }
        @Override public void connect() {}
    }
}
