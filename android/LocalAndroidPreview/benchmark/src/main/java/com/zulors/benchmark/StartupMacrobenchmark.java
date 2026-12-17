package com.zulors.benchmark;

import static org.junit.Assert.assertTrue;

import androidx.benchmark.macro.CompilationMode;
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

    private void measureHomeStartup(StartupMode mode) {
        String homeLabel = InstrumentationRegistry.getArguments().getString("homeLabel", "Home");
        benchmarkRule.measureRepeated(
            TARGET_PACKAGE,
            Arrays.asList(
                new StartupTimingMetric(),
                new TraceSectionMetric("ZulorsInitialScreen", TraceSectionMetric.Mode.First.INSTANCE)
            ),
            new CompilationMode.None(),
            mode,
            15,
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
                assertTrue("The Android launch screen is still covering Home",
                    scope.getDevice().wait(Until.gone(By.desc("Loading Zulors")), USABLE_SCREEN_TIMEOUT_MS));
                return Unit.INSTANCE;
            }
        );
    }
}
