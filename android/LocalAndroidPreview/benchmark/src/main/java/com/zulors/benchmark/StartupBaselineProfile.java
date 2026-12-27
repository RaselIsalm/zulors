package com.zulors.benchmark;

import static org.junit.Assert.assertTrue;
import androidx.benchmark.macro.junit4.BaselineProfileRule;
import androidx.test.ext.junit.runners.AndroidJUnit4;
import androidx.test.platform.app.InstrumentationRegistry;
import androidx.test.uiautomator.By;
import androidx.test.uiautomator.Until;
import org.junit.Rule;
import org.junit.Test;
import org.junit.runner.RunWith;
import kotlin.Unit;

@RunWith(AndroidJUnit4.class)
public final class StartupBaselineProfile {
    @Rule public final BaselineProfileRule rule = new BaselineProfileRule();
    @Test public void collectReturningHome() {
        String target = InstrumentationRegistry.getArguments().getString("targetPackage", "com.zulors.app");
        // Run separately from timing tests; collect real executed methods, never hand-written profiles.
        rule.collect(target, scope -> {
            scope.pressHome();
            scope.startActivityAndWait();
            assertTrue("Home did not become interactive", scope.getDevice().wait(
                Until.hasObject(By.desc("Home feed ready")), 30000L));
            return Unit.INSTANCE;
        });
    }
}
