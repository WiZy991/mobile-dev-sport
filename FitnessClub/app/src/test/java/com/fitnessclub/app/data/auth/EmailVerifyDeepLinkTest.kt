package com.fitnessclub.app.data.auth

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class EmailVerifyDeepLinkTest {
    @Test
    fun ticketFromUri_readsEmailTicketFromAuthCallback() {
        assertEquals(
            "login-ticket-1",
            emailLoginTicketFromUri("dobrozal://auth/callback?email_ticket=login-ticket-1"),
        )
    }

    @Test
    fun ticketFromUri_ignoresSberCallback() {
        assertNull(
            emailLoginTicketFromUri("dobrozal://auth/callback?code=sber-code&state=sber-state"),
        )
    }

    @Test
    fun ticketFromUri_ignoresBlankTicket() {
        assertNull(
            emailLoginTicketFromUri("dobrozal://auth/callback?email_ticket="),
        )
    }
}
