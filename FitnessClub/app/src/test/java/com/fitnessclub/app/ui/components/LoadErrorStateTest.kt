package com.fitnessclub.app.ui.components

import com.fitnessclub.app.data.api.NO_CONNECTION_MESSAGE
import com.fitnessclub.app.data.api.SLOW_CONNECTION_MESSAGE
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class LoadErrorStateTest {
    @Test
    fun connectionMessagesAreRecognized() {
        assertTrue(isConnectionError(NO_CONNECTION_MESSAGE))
        assertTrue(isConnectionError(SLOW_CONNECTION_MESSAGE))
        assertFalse(isConnectionError("Не удалось загрузить тарифы"))
    }
}
