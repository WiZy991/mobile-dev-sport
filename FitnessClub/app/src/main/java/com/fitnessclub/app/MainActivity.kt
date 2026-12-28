package com.fitnessclub.app

import android.content.Intent
import android.os.Bundle
import androidx.appcompat.app.AppCompatDelegate
import com.fitnessclub.app.BuildConfig
import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.auth.EmailVerifyDeepLinkBus
import com.fitnessclub.app.data.auth.PaymentDeepLinkBus
import com.fitnessclub.app.data.auth.SberAuthDeepLinkBus
import com.fitnessclub.app.data.auth.emailLoginTicketFromUri
import androidx.activity.compose.setContent
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.fragment.app.FragmentActivity
import androidx.core.view.WindowCompat
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.core.os.LocaleListCompat
import com.fitnessclub.app.data.local.AppLanguage
import com.fitnessclub.app.data.local.AppSettingsStore
import com.fitnessclub.app.data.local.ThemeMode
import androidx.navigation.compose.rememberNavController
import com.fitnessclub.app.data.network.NetworkMonitor
import com.fitnessclub.app.data.repository.AuthRepository
import com.fitnessclub.app.data.repository.ClubRepository
import com.fitnessclub.app.push.PushTokenRegistrar
import com.fitnessclub.app.ui.components.ForceUpdateGate
import com.fitnessclub.app.ui.navigation.NavGraph
import com.fitnessclub.app.ui.startup.SLOW_LOAD_NOTICE_MESSAGE
import com.fitnessclub.app.ui.startup.SLOW_LOAD_NOTICE_TITLE
import com.fitnessclub.app.ui.startup.STARTUP_SLOW_LOAD_MS
import com.fitnessclub.app.ui.startup.shouldRevealApp
import com.fitnessclub.app.ui.startup.shouldShowSlowLoadNotice
import com.fitnessclub.app.ui.theme.FitnessClubTheme
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject

@AndroidEntryPoint
class MainActivity : FragmentActivity() {
    
    @Inject
    lateinit var authRepository: AuthRepository

    @Inject
    lateinit var appSettingsStore: AppSettingsStore

    @Inject
    lateinit var pushTokenRegistrar: PushTokenRegistrar

    @Inject
    lateinit var clubRepository: ClubRepository

    @Inject
    lateinit var networkMonitor: NetworkMonitor
    
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Edge-to-edge: на API 35+ система игнорирует decorFits=true; хэдер должен заходить под статус-бар.
        WindowCompat.setDecorFitsSystemWindows(window, false)
        @Suppress("DEPRECATION")
        window.statusBarColor = android.graphics.Color.TRANSPARENT
        WindowCompat.getInsetsController(window, window.decorView).isAppearanceLightStatusBars = false
        dispatchDeepLinks(intent)

        setContent {
            val themeMode by appSettingsStore.themeMode.collectAsState(initial = ThemeMode.SYSTEM)
            val appLanguage by appSettingsStore.appLanguage.collectAsState(initial = AppLanguage.SYSTEM)
            val darkTheme = when (themeMode) {
                ThemeMode.DARK -> true
                ThemeMode.LIGHT -> false
                ThemeMode.SYSTEM -> isSystemInDarkTheme()
            }

            LaunchedEffect(appLanguage) {
                val locales = if (appLanguage == AppLanguage.SYSTEM) {
                    LocaleListCompat.getEmptyLocaleList()
                } else {
                    LocaleListCompat.forLanguageTags(appLanguage.tag)
                }
                AppCompatDelegate.setApplicationLocales(locales)
            }

            FitnessClubTheme(darkTheme = darkTheme) {
                Surface(
                    modifier = Modifier.fillMaxSize(),
                    color = MaterialTheme.colorScheme.background
                ) {
                    var sessionReady by remember { mutableStateOf(false) }
                    var showSlowLoadNotice by remember { mutableStateOf(false) }
                    val navController = rememberNavController()
                    val isLoggedIn by authRepository.isLoggedIn().collectAsState(initial = false)

                    LaunchedEffect(Unit) {
                        authRepository.hydrateLocalSession()
                        val startedAt = System.currentTimeMillis()
                        var bootstrapFinished = false
                        var bootstrapOk = false
                        val bootstrapJob = launch {
                            bootstrapOk = authRepository.bootstrapSession()
                            bootstrapFinished = true
                        }
                        while (!shouldRevealApp(true, bootstrapFinished, System.currentTimeMillis() - startedAt)) {
                            delay(100)
                        }
                        sessionReady = true
                        if (shouldShowSlowLoadNotice(bootstrapFinished, System.currentTimeMillis() - startedAt)) {
                            showSlowLoadNotice = true
                        }
                        bootstrapJob.join()
                        if (networkMonitor.online.value && !bootstrapOk) {
                            bootstrapOk = authRepository.bootstrapSession()
                        }
                        var wasOnline = networkMonitor.online.value
                        networkMonitor.online.collect { online ->
                            if (online && !wasOnline && !bootstrapOk) {
                                bootstrapOk = authRepository.bootstrapSession()
                            }
                            wasOnline = online
                        }
                    }

                    LaunchedEffect(sessionReady) {
                        if (!sessionReady) return@LaunchedEffect
                        EmailVerifyDeepLinkBus.events.collect { uri ->
                            val ticket = emailLoginTicketFromUri(uri.toString()) ?: return@collect
                            authRepository.loginWithEmailTicket(ticket)
                        }
                    }

                    LaunchedEffect(sessionReady, isLoggedIn) {
                        if (!sessionReady || isLoggedIn) return@LaunchedEffect
                        if (authRepository.peekEmailWaitToken().isNullOrBlank()) return@LaunchedEffect
                        while (!authRepository.peekEmailWaitToken().isNullOrBlank()) {
                            when (authRepository.claimEmailWait()) {
                                is ApiResult.Success -> break
                                else -> kotlinx.coroutines.delay(3_000)
                            }
                        }
                    }

                    if (!sessionReady) {
                        Box(
                            modifier = Modifier.fillMaxSize(),
                            contentAlignment = Alignment.Center,
                        ) {
                            CircularProgressIndicator()
                        }
                    } else {
                        LaunchedEffect(isLoggedIn) {
                            if (isLoggedIn) {
                                pushTokenRegistrar.register()
                            }
                        }

                        Box(Modifier.fillMaxSize()) {
                            NavGraph(
                                navController = navController,
                                isLoggedIn = isLoggedIn
                            )
                            ForceUpdateGate(clubRepository = clubRepository)
                            if (showSlowLoadNotice) {
                                AlertDialog(
                                    onDismissRequest = { showSlowLoadNotice = false },
                                    title = { Text(SLOW_LOAD_NOTICE_TITLE) },
                                    text = { Text(SLOW_LOAD_NOTICE_MESSAGE) },
                                    confirmButton = {
                                        TextButton(onClick = { showSlowLoadNotice = false }) {
                                            Text("Закрыть")
                                        }
                                    },
                                )
                            }
                        }
                    }
                }
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        dispatchDeepLinks(intent)
    }

    override fun onResume() {
        super.onResume()
        dispatchDeepLinks(intent)
    }

    private fun dispatchDeepLinks(intent: Intent?) {
        val data = intent?.data ?: return
        // Только схема своего flavor — иначе при двух APK на телефоне callback уходит в чужое приложение.
        if (data.scheme != BuildConfig.DEEP_LINK_SCHEME) return
        if (data.host == "auth" && data.path == "/callback") {
            if (!emailLoginTicketFromUri(data.toString()).isNullOrBlank()) {
                EmailVerifyDeepLinkBus.publish(data)
            } else {
                SberAuthDeepLinkBus.publish(data)
            }
        }
        if (data.host == "payment" && data.path == "/callback") {
            PaymentDeepLinkBus.publish(data)
        }
    }
}
