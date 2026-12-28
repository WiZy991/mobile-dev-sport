package com.fitnessclub.app.ui.startup

/** Если сеть не ответила за это время, показываем главный экран и QR из кэша. */
const val STARTUP_SLOW_LOAD_MS = 5_500L

const val SLOW_LOAD_NOTICE_TITLE = "Нет подключения."
const val SLOW_LOAD_NOTICE_MESSAGE =
    "Слабый сигнал или нет сети. Пожалуйста, проверьте сеть на смартфоне или подключитесь к WiFi. Вы можете войти в клуб по QR-коду."

fun shouldRevealApp(
    localSessionReady: Boolean,
    bootstrapFinished: Boolean,
    elapsedMs: Long,
): Boolean {
    if (!localSessionReady) return false
    return bootstrapFinished || elapsedMs >= STARTUP_SLOW_LOAD_MS
}

fun shouldShowSlowLoadNotice(
    bootstrapFinished: Boolean,
    elapsedMs: Long,
): Boolean = !bootstrapFinished && elapsedMs >= STARTUP_SLOW_LOAD_MS
