package com.fitnessclub.app.ui.util

import android.content.Context
import android.content.Intent
import android.net.Uri

/**
 * Срочная помощь: сначала телефон клуба, почта только если номера нет.
 */
fun urgentSupportUri(phone: String?, email: String?): String? {
    val tel = phone
        ?.filter { it.isDigit() || it == '+' }
        ?.takeIf { it.isNotEmpty() }
    if (tel != null) return "tel:$tel"
    val mail = email?.trim()?.takeIf { it.isNotEmpty() }
    if (mail != null) return "mailto:$mail"
    return null
}

fun openUrgentSupport(context: Context, phone: String?, email: String?) {
    val uri = urgentSupportUri(phone, email) ?: return
    val action = if (uri.startsWith("tel:")) Intent.ACTION_DIAL else Intent.ACTION_SENDTO
    runCatching { context.startActivity(Intent(action, Uri.parse(uri))) }
}
