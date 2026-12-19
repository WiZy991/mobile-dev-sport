package com.fitnessclub.app.push

import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.platform.LocalContext
import androidx.core.content.ContextCompat

/**
 * Автозапрос системного диалога уведомлений.
 * На регистрации сначала показывается объяснение, системный запрос — только по кнопке.
 */
fun shouldAutoRequestNotificationPermission(
    loggedIn: Boolean,
    currentRoute: String?,
    setupPromptHandled: Boolean,
): Boolean {
    if (!loggedIn || setupPromptHandled) return false
    if (currentRoute?.startsWith("register") == true) return false
    return true
}

object NotificationPermissionPrompt {
    @Volatile
    var setupHandled: Boolean = false
}

/**
 * На Android 13+ запрашивает разрешение на показ уведомлений.
 * Без него FCM-токен может прийти, но баннеры не отобразятся.
 */
@Composable
fun RequestNotificationPermission(enabled: Boolean = true) {
    if (!enabled || Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return

    val context = LocalContext.current
    val launcher = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestPermission(),
    ) { /* granted or not — токен всё равно регистрируем */ }

    LaunchedEffect(Unit) {
        val granted = ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.POST_NOTIFICATIONS,
        ) == PackageManager.PERMISSION_GRANTED
        if (!granted) {
            launcher.launch(Manifest.permission.POST_NOTIFICATIONS)
        }
    }
}
