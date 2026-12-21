package com.fitnessclub.app.ui.startup

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class StartupLoadPolicyTest {
    @Test
    fun keepsSplashUntilLocalSessionIsReady() {
        assertFalse(
            shouldRevealApp(
                localSessionReady = false,
                bootstrapFinished = true,
                elapsedMs = 100,
            ),
        )
    }

    @Test
    fun revealsAppWhenBootstrapFinishesBeforeTimeout() {
        assertTrue(
            shouldRevealApp(
                localSessionReady = true,
                bootstrapFinished = true,
                elapsedMs = 1_200,
            ),
        )
        assertFalse(
            shouldShowSlowLoadNotice(
                bootstrapFinished = true,
                elapsedMs = 1_200,
            ),
        )
    }

    @Test
    fun revealsOfflineMainScreenAfterFiveAndHalfSeconds() {
        assertFalse(
            shouldRevealApp(
                localSessionReady = true,
                bootstrapFinished = false,
                elapsedMs = 5_400,
            ),
        )
        assertTrue(
            shouldRevealApp(
                localSessionReady = true,
                bootstrapFinished = false,
                elapsedMs = 5_500,
            ),
        )
        assertTrue(
            shouldShowSlowLoadNotice(
                bootstrapFinished = false,
                elapsedMs = 5_500,
            ),
        )
    }
}
