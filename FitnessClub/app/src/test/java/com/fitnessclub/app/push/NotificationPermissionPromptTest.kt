package com.fitnessclub.app.push

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class NotificationPermissionPromptTest {
    @Test
    fun autoRequest_waitsUntilRegisterExplanationIsDone() {
        assertFalse(
            shouldAutoRequestNotificationPermission(
                loggedIn = true,
                currentRoute = "register_form",
                setupPromptHandled = false,
            ),
        )
        assertFalse(
            shouldAutoRequestNotificationPermission(
                loggedIn = true,
                currentRoute = "register_setup",
                setupPromptHandled = false,
            ),
        )
    }

    @Test
    fun autoRequest_skipsAfterSetupAlreadyAsked() {
        assertFalse(
            shouldAutoRequestNotificationPermission(
                loggedIn = true,
                currentRoute = "home",
                setupPromptHandled = true,
            ),
        )
    }

    @Test
    fun autoRequest_allowsLoggedInHomeScreen() {
        assertTrue(
            shouldAutoRequestNotificationPermission(
                loggedIn = true,
                currentRoute = "home",
                setupPromptHandled = false,
            ),
        )
    }
}
