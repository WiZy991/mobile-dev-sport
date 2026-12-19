package com.fitnessclub.app.ui.screens.auth

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class CredentialAutofillHintsTest {
    @Test
    fun newPassword_advertisesCreateAndSaveHint() {
        assertArrayEquals(
            arrayOf("newPassword"),
            CredentialKind.NewPassword.androidAutofillHints(),
        )
    }

    @Test
    fun loginPassword_advertisesPasswordHint() {
        assertArrayEquals(
            arrayOf("password"),
            CredentialKind.Password.androidAutofillHints(),
        )
    }

    @Test
    fun username_advertisesUsernameAndEmail() {
        val hints = CredentialKind.Username.androidAutofillHints().toList()
        assertTrue(hints.contains("username"))
        assertTrue(hints.contains("emailAddress"))
    }
}
