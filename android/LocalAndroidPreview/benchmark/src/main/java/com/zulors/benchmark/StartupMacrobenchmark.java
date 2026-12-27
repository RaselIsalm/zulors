package com.zulors.benchmark;

import static org.junit.Assert.assertTrue;

import androidx.benchmark.macro.CompilationMode;
import androidx.benchmark.macro.BaselineProfileMode;
import androidx.benchmark.macro.StartupMode;
import androidx.benchmark.macro.StartupTimingMetric;
import androidx.benchmark.macro.TraceSectionMetric;
import androidx.benchmark.macro.junit4.MacrobenchmarkRule;
import androidx.test.ext.junit.runners.AndroidJUnit4;
import androidx.test.uiautomator.By;
import androidx.test.uiautomator.Until;

import org.junit.Rule;
import org.junit.Test;
import androidx.test.platform.app.InstrumentationRegistry;
import org.junit.runner.RunWith;

import java.util.Arrays;
import java.util.Collections;
import java.util.concurrent.TimeUnit;

import kotlin.Unit;

@RunWith(AndroidJUnit4.class)
public final class StartupMacrobenchmark {
    private static final String TARGET_PACKAGE = "com.zulors.app";
    private static final long USABLE_SCREEN_TIMEOUT_MS = TimeUnit.SECONDS.toMillis(30);

    @Rule
    public final MacrobenchmarkRule benchmarkRule = new MacrobenchmarkRule();

    @Test
    public void coldLaunchMeasuresInitialDisplayAndFirstUsableScreen() {
        measureHomeStartup(StartupMode.COLD);
    }

    @Test
    public void warmLaunchMeasuresReturnToHome() {
        measureHomeStartup(StartupMode.HOT);
    }

    /** Diagnose the installed production path, including a live-site fallback.
     * This does not replace the stricter cached-Home acceptance tests above. */
    @Test
    public void coldLaunchOfInstalledProductionBuild() {
        String target = InstrumentationRegistry.getArguments().getString("targetPackage", TARGET_PACKAGE);
        assertTrue("Invalid target package", target.matches("[A-Za-z0-9_.]+"));
        int iterations = Integer.parseInt(InstrumentationRegistry.getArguments().getString("iterations", "5"));
        assertTrue("Expected between 1 and 30 iterations", iterations >= 1 && iterations <= 30);
        benchmarkRule.measureRepeated(target, Collections.singletonList(new StartupTimingMetric()),
            new CompilationMode.Partial(BaselineProfileMode.UseIfAvailable, 0), StartupMode.COLD, iterations,
            scope -> { scope.pressHome(); return Unit.INSTANCE; },
            scope -> {
                scope.startActivityAndWait();
                try {
                    String pid = scope.getDevice().executeShellCommand("pidof " + target).trim();
                    assertTrue("App process missing", pid.matches("[0-9]+"));
                    long deadline = android.os.SystemClock.elapsedRealtime() + USABLE_SCREEN_TIMEOUT_MS;
                    boolean contentReady = false;
                    while (android.os.SystemClock.elapsedRealtime() < deadline) {
                        String log = scope.getDevice().executeShellCommand("logcat -d --pid=" + pid + " -s ZulorsApp:D");
                        if (log.contains("startup:home_content_ready @") || log.contains("startup:home_interactive_ready @")) {
                            contentReady = true;
                            break;
                        }
                        android.os.SystemClock.sleep(100);
                    }
                    assertTrue("Home readiness signal missing", contentReady);
                    String homeLabel = InstrumentationRegistry.getArguments().getString("homeLabel", "Home");
                    assertTrue("Home navigation is missing", scope.getDevice().wait(
                        Until.hasObject(By.desc(homeLabel).clickable(true)), USABLE_SCREEN_TIMEOUT_MS));
                    assertTrue("Launch cover remains", scope.getDevice().wait(
                        Until.gone(By.desc("Loading Zulors")), USABLE_SCREEN_TIMEOUT_MS));
                } catch (java.io.IOException error) {
                    throw new AssertionError("Cannot observe production startup", error);
                }
                return Unit.INSTANCE;
            });
    }

    private void measureHomeStartup(StartupMode mode) {
        String homeLabel = InstrumentationRegistry.getArguments().getString("homeLabel", "Home");
        benchmarkRule.measureRepeated(
            InstrumentationRegistry.getArguments().getString("targetPackage", TARGET_PACKAGE),
            Arrays.asList(
                new StartupTimingMetric(),
                new TraceSectionMetric("ZulorsInitialScreen", TraceSectionMetric.Mode.First.INSTANCE)
            ),
            new CompilationMode.Partial(BaselineProfileMode.UseIfAvailable, 0),
            mode,
            30,
            scope -> {
                scope.pressHome();
                return Unit.INSTANCE;
            },
            scope -> {
                scope.startActivityAndWait();
                boolean homeControlVisible = scope.getDevice().wait(
                    Until.hasObject(By.desc(homeLabel).clickable(true)),
                    USABLE_SCREEN_TIMEOUT_MS
                );
                assertTrue("The signed-in Home control did not become usable", homeControlVisible);
                assertTrue("Cached Home card did not become interactive", scope.getDevice().wait(
                    Until.hasObject(By.desc("Home feed ready")), USABLE_SCREEN_TIMEOUT_MS));
                assertTrue("The Android launch screen is still covering Home",
                    scope.getDevice().wait(Until.gone(By.desc("Loading Zulors")), USABLE_SCREEN_TIMEOUT_MS));
                return Unit.INSTANCE;
            }
        );
    }
}
