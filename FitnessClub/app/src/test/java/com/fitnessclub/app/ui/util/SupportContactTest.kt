package com.fitnessclub.app.ui.util

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class SupportContactTest {
    @Test
    fun urgentSupportUri_prefersPhoneOverEmail() {
        assertEquals(
            "tel:+79147070800",
            urgentSupportUri(phone = "+7 914 707 08 00", email = "club@example.com"),
        )
    }

    @Test
    fun urgentSupportUri_usesEmailOnlyWhenPhoneMissing() {
        assertEquals(
            "mailto:club@example.com",
            urgentSupportUri(phone = "  ", email = "club@example.com"),
        )
    }

    @Test
    fun urgentSupportUri_returnsNullWhenNoContacts() {
        assertNull(urgentSupportUri(phone = null, email = null))
    }
}
