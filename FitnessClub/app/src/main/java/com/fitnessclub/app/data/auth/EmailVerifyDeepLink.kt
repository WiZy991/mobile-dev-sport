package com.fitnessclub.app.data.auth

import android.net.Uri
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.asSharedFlow

fun emailLoginTicketFromUri(uri: String): String? {
    val query = uri.substringAfter('?', missingDelimiterValue = "")
    if (query.isEmpty()) return null
    val ticket = query.split('&')
        .map { it.split('=', limit = 2) }
        .firstOrNull { it.firstOrNull() == "email_ticket" }
        ?.getOrNull(1)
        ?.let { java.net.URLDecoder.decode(it, Charsets.UTF_8.name()) }
        ?.trim()
        .orEmpty()
    return ticket.takeIf { it.isNotEmpty() }
}

object EmailVerifyDeepLinkBus {
    private val _events = MutableSharedFlow<Uri>(replay = 1, extraBufferCapacity = 1)
    val events = _events.asSharedFlow()

    fun publish(uri: Uri) {
        _events.tryEmit(uri)
    }
}
