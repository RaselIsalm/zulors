package com.zulors.app;

import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import java.util.concurrent.atomic.AtomicReference;
import org.json.JSONArray;
import org.json.JSONObject;
import org.junit.Test;
import org.junit.runner.RunWith;
import org.robolectric.RobolectricTestRunner;
import org.robolectric.RuntimeEnvironment;
import org.robolectric.annotation.Config;
import static org.junit.Assert.*;

@RunWith(RobolectricTestRunner.class)
@Config(manifest = Config.NONE, sdk = 28)
public class StartupHomePreviewTest {
    private String snapshot(long timestamp) throws Exception {
        return new JSONObject().put("viewer", "17").put("timestamp", timestamp).put("posts",
            new JSONArray().put(new JSONObject().put("hash", "Post123")
                .put("author", "Friend").put("text", "Cached post"))).toString();
    }

    @Test public void savedHomeHasUsableNavigationAndCanBeCleared() throws Exception {
        StartupHomePreview preview = new StartupHomePreview(RuntimeEnvironment.getApplication());
        preview.clear();
        preview.remember(snapshot(System.currentTimeMillis()));
        assertTrue(preview.belongsTo("17"));
        assertFalse(preview.belongsTo("18"));
        AtomicReference<String> selected = new AtomicReference<>();
        LinearLayout screen = (LinearLayout) preview.create(selected::set);
        assertNotNull(screen);
        LinearLayout navigation = (LinearLayout) screen.getChildAt(screen.getChildCount() - 1);
        ((Button) navigation.getChildAt(2)).performClick();
        assertEquals("/messenger/inbox", selected.get());
        preview.clear();
        assertNull(preview.create(selected::set));
    }

    @Test public void expiredSnapshotIsNotShown() throws Exception {
        StartupHomePreview preview = new StartupHomePreview(RuntimeEnvironment.getApplication());
        preview.clear();
        preview.remember(snapshot(System.currentTimeMillis() - 48 * 60 * 60 * 1000L));
        View screen = preview.create(route -> {});
        assertNull(screen);
    }
}
