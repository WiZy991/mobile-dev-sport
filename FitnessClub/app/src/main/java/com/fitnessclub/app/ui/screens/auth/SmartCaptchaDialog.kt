package com.fitnessclub.app.ui.screens.auth

import android.annotation.SuppressLint
import android.graphics.Color as AndroidColor
import android.os.Handler
import android.os.Looper
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.JavascriptInterface
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.TextButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.compose.ui.zIndex
import com.fitnessclub.app.BuildConfig

/**
 * Невидимая SmartCaptcha: без кнопки «Я не робот».
 * Пока Яндекс не открыл задание, WebView уведён за экран.
 * Когда задание есть — на экране только оно и одна строка, без своей карточки.
 * https://yandex.cloud/ru/docs/smartcaptcha/concepts/invisible-captcha
 */
@SuppressLint("SetJavaScriptEnabled")
@Composable
fun SmartCaptchaDialog(
    siteKey: String,
    onToken: (String) -> Unit,
    onDismiss: () -> Unit,
) {
    var revealed by remember { mutableStateOf(false) }
    var gotToken by remember { mutableStateOf(false) }
    var loadError by remember { mutableStateOf<String?>(null) }
    val mainHandler = remember { Handler(Looper.getMainLooper()) }
    val bridge = remember {
        SmartCaptchaJsBridge(
            onToken = { token ->
                mainHandler.post {
                    gotToken = true
                    onToken(token)
                }
            },
            onChallengeVisible = { mainHandler.post { revealed = true } },
            onChallengeHidden = {
                mainHandler.post {
                    if (!gotToken) onDismiss()
                }
            },
            onFailed = {
                mainHandler.post {
                    loadError = VPN_CAPTCHA_ERROR
                    revealed = true
                }
            },
        )
    }
    DisposableEffect(bridge) {
        val timeout = Runnable {
            if (!revealed && loadError == null) {
                loadError = VPN_CAPTCHA_ERROR
                revealed = true
            }
        }
        mainHandler.postDelayed(timeout, 12_000)
        onDispose { mainHandler.removeCallbacks(timeout) }
    }
    if (revealed) {
        BackHandler(onBack = onDismiss)
    }

    Box(
        modifier = if (revealed) {
            Modifier
                .fillMaxSize()
                .zIndex(2f)
                .then(
                    if (loadError != null) Modifier.background(Color(0xE61A1A1A)) else Modifier,
                )
        } else {
            Modifier
                .width(320.dp)
                .height(280.dp)
                .offset(y = (-4000).dp)
        },
    ) {
        AndroidView(
            modifier = when {
                loadError != null -> Modifier.width(1.dp).height(1.dp)
                revealed -> Modifier.fillMaxSize().padding(top = 56.dp).statusBarsPadding()
                else -> Modifier.fillMaxSize()
            },
            factory = { context ->
                WebView(context).apply {
                    setBackgroundColor(AndroidColor.TRANSPARENT)
                    layoutParams = ViewGroup.LayoutParams(
                        ViewGroup.LayoutParams.MATCH_PARENT,
                        ViewGroup.LayoutParams.MATCH_PARENT,
                    )
                    settings.javaScriptEnabled = true
                    settings.domStorageEnabled = true
                    settings.loadWithOverviewMode = false
                    settings.useWideViewPort = true
                    settings.setSupportZoom(false)
                    CookieManager.getInstance().setAcceptCookie(true)
                    CookieManager.getInstance().setAcceptThirdPartyCookies(this, true)
                    addJavascriptInterface(bridge, "NativeClient")
                    webChromeClient = WebChromeClient()
                    webViewClient = object : WebViewClient() {
                        override fun onReceivedError(
                            view: WebView?,
                            request: WebResourceRequest?,
                            error: WebResourceError?,
                        ) {
                            val url = request?.url?.toString().orEmpty()
                            if (request?.isForMainFrame == true || url.contains("captcha.js")) {
                                bridge.onLoadFailed()
                            }
                        }
                    }
                    val base = BuildConfig.SITE_URL.trimEnd('/') + "/"
                    loadDataWithBaseURL(base, invisibleCaptchaHtml(siteKey), "text/html", "UTF-8", null)
                }
            },
        )
        if (revealed && loadError == null) {
            Row(
                modifier = Modifier
                    .align(Alignment.TopCenter)
                    .fillMaxWidth()
                    .background(Color.White)
                    .statusBarsPadding()
                    .padding(start = 16.dp, end = 4.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Text(
                    text = "Подтвердите, что код запрашиваете вы. Проверку выполняет Яндекс.",
                    modifier = Modifier.weight(1f).padding(vertical = 10.dp),
                    textAlign = TextAlign.Start,
                )
                IconButton(onClick = onDismiss) {
                    Icon(Icons.Default.Close, contentDescription = "Закрыть")
                }
            }
        }
        loadError?.let { msg ->
            Column(
                modifier = Modifier
                    .align(Alignment.Center)
                    .padding(horizontal = 32.dp)
                    .fillMaxWidth(),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                Text(
                    text = msg,
                    color = Color.White,
                    textAlign = TextAlign.Center,
                )
                TextButton(onClick = onDismiss) {
                    Text("Закрыть", color = Color.White)
                }
            }
        }
    }
}

private const val VPN_CAPTCHA_ERROR = "Капча не запустилась. Выключите VPN."

class SmartCaptchaJsBridge(
    private val onToken: (String) -> Unit,
    private val onChallengeVisible: () -> Unit,
    private val onChallengeHidden: () -> Unit,
    private val onFailed: () -> Unit,
) {
    @JavascriptInterface
    fun onGetToken(token: String?) {
        val value = token?.trim().orEmpty()
        if (value.isNotEmpty()) onToken(value)
    }

    @JavascriptInterface
    fun onChallengeVisible() = onChallengeVisible.invoke()

    @JavascriptInterface
    fun onChallengeHidden() = onChallengeHidden.invoke()

    @JavascriptInterface
    fun onLoadFailed() = onFailed()
}

private fun invisibleCaptchaHtml(siteKey: String): String {
    val jsKey = siteKey
        .replace("\\", "\\\\")
        .replace("\"", "\\\"")
        .replace("<", "\\u003c")
        .replace("\n", "")
        .replace("\r", "")
    return """
        <!DOCTYPE html>
        <html lang="ru">
        <head>
          <meta charset="UTF-8"/>
          <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1"/>
          <style>
            html,body{margin:0;padding:0;background:transparent}
            #captcha-container{width:100%}
          </style>
          <script>
            window.onSmartCaptchaSuccess = function(token) {
              if (window.NativeClient && token) window.NativeClient.onGetToken(token);
            };
            function onSmartCaptchaReady() {
              if (!window.smartCaptcha) {
                if (window.NativeClient) window.NativeClient.onLoadFailed();
                return;
              }
              var id = window.smartCaptcha.render('captcha-container', {
                sitekey: "$jsKey",
                invisible: true,
                hideShield: true,
                hl: 'ru',
                webview: true,
                callback: window.onSmartCaptchaSuccess
              });
              window.smartCaptcha.subscribe(id, 'challenge-visible', function() {
                if (window.NativeClient) window.NativeClient.onChallengeVisible();
              });
              window.smartCaptcha.subscribe(id, 'challenge-hidden', function() {
                if (window.NativeClient) window.NativeClient.onChallengeHidden();
              });
              window.smartCaptcha.subscribe(id, 'network-error', function() {
                if (window.NativeClient) window.NativeClient.onLoadFailed();
              });
              window.smartCaptcha.subscribe(id, 'javascript-error', function() {
                if (window.NativeClient) window.NativeClient.onLoadFailed();
              });
              window.smartCaptcha.execute(id);
            }
            (function loadCaptcha(index) {
              var urls = [
                'https://smartcaptcha.yandexcloud.net/captcha.js?render=onload&onload=onSmartCaptchaReady',
                'https://smartcaptcha.cloud.yandex.ru/captcha.js?render=onload&onload=onSmartCaptchaReady'
              ];
              if (index >= urls.length) {
                if (window.NativeClient) window.NativeClient.onLoadFailed();
                return;
              }
              var s = document.createElement('script');
              s.src = urls[index];
              s.async = true;
              s.onerror = function() { loadCaptcha(index + 1); };
              document.head.appendChild(s);
            })(0);
          </script>
        </head>
        <body><div id="captcha-container"></div></body>
        </html>
    """.trimIndent()
}
