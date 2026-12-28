package com.fitnessclub.app.ui.screens.auth

import org.junit.Assert.assertEquals
import org.junit.Test

class RegisterFlowStepsTest {
    @Test
    fun emailRegistration_countsSurveyAndClubBeforePersonalData() {
        assertEquals(4, registerFlowSteps(phoneRegistration = false))
        assertEquals(2, registerClubStep(phoneRegistration = false))
        assertEquals(3, registerPersonalStep())
        assertEquals(4, registerAccountStep())
    }

    @Test
    fun phoneRegistration_countsEmailThenClubLast() {
        assertEquals(5, registerFlowSteps(phoneRegistration = true))
        assertEquals(2, registerEmailStep())
        assertEquals(3, registerPersonalStep())
        assertEquals(4, registerAccountStep())
        assertEquals(5, registerClubStep(phoneRegistration = true))
    }
}
