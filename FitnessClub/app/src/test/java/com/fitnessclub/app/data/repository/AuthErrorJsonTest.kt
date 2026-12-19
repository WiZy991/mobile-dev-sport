package com.fitnessclub.app.data.repository

import com.google.gson.annotations.SerializedName
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Test

class AuthErrorJsonTest {
    @Test
    fun apiJsonError_keepsServerFieldNamesForReleaseBuilds() {
        assertSerializedName("com.fitnessclub.app.data.repository.ApiJsonError", "error", "error")
        assertSerializedName("com.fitnessclub.app.data.repository.ApiJsonError", "message", "message")
        assertSerializedName("com.fitnessclub.app.data.repository.ApiJsonError", "code", "code")
        assertSerializedName("com.fitnessclub.app.data.repository.ApiJsonError", "waitToken", "wait_token")
        assertSerializedName("com.fitnessclub.app.data.repository.CaptchaPayload", "id", "id")
        assertSerializedName("com.fitnessclub.app.data.repository.CaptchaPayload", "question", "question")
    }

    private fun assertSerializedName(className: String, fieldName: String, jsonName: String) {
        val field = Class.forName(className).getDeclaredField(fieldName)
        val annotation = field.getAnnotation(SerializedName::class.java)
        assertNotNull("$className.$fieldName must keep JSON name $jsonName in release", annotation)
        assertEquals(jsonName, annotation!!.value)
    }
}
