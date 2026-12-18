package com.zulors.app;

import android.content.Context;
import android.graphics.drawable.LayerDrawable;
import android.view.View;
import android.widget.FrameLayout;
import java.lang.reflect.Field;
import java.lang.reflect.Method;
import org.junit.Test;
import org.junit.runner.RunWith;
import org.robolectric.Robolectric;
import org.robolectric.RobolectricTestRunner;
import org.robolectric.annotation.Config;
import static org.junit.Assert.*;

@RunWith(RobolectricTestRunner.class)
@Config(sdk = 28)
public class StartupLaunchCoverTest {
    @Test public void launchCoverShowsOnlyLogoEvenWithLegacyCachedPosts() throws Exception {
        MainActivity activity = Robolectric.buildActivity(MainActivity.class).get();
        activity.getSharedPreferences("zulors_home_preview_v1", Context.MODE_PRIVATE).edit()
            .putString("snapshot", "{\"viewer\":\"17\",\"timestamp\":" + System.currentTimeMillis()
                + ",\"posts\":[{\"hash\":\"Post123\",\"author\":\"Friend\",\"text\":\"Cached post\"}]}").commit();

        FrameLayout root = new FrameLayout(activity);
        Field rootField = MainActivity.class.getDeclaredField("rootLayout");
        rootField.setAccessible(true);
        rootField.set(activity, root);
        Method attach = MainActivity.class.getDeclaredMethod("attachStartupLaunchCover");
        attach.setAccessible(true);
        attach.invoke(activity);

        assertEquals(1, root.getChildCount());
        FrameLayout cover = (FrameLayout) root.getChildAt(0);
        assertTrue(cover.getBackground() instanceof LayerDrawable);
        assertEquals(2, ((LayerDrawable) cover.getBackground()).getNumberOfLayers());
        assertEquals(2, cover.getChildCount());
        for (int i = 0; i < cover.getChildCount(); i++) {
            assertEquals(View.GONE, cover.getChildAt(i).getVisibility());
        }
    }
}
