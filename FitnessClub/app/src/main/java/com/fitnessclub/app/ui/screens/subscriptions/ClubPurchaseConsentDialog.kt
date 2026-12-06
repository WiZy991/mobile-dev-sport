package com.fitnessclub.app.ui.screens.subscriptions

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Card
import androidx.compose.material3.Checkbox
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.compose.ui.window.DialogWindowProvider
import androidx.core.view.WindowCompat
import android.view.WindowManager
import com.fitnessclub.app.data.config.Brand
import com.fitnessclub.app.data.config.ClubPurchaseDocuments
import com.fitnessclub.app.data.config.LegalPdfAsset
import com.fitnessclub.app.ui.theme.Primary

data class ClubPurchaseContext(
    val clubName: String,
    val clubId: Int? = null,
    val visitingRulesUrl: String? = null,
    val safetyRulesUrl: String? = null,
)

@Composable
fun ClubPurchaseConsentDialog(
    context: ClubPurchaseContext,
    onDismiss: () -> Unit,
    onConfirm: () -> Unit,
    onOpenPdf: (LegalPdfAsset) -> Unit,
    onOpenExternalUrl: (String) -> Unit = {},
    isLoading: Boolean = false,
    error: String? = null,
) {
    var safetyBriefed by remember { mutableStateOf(false) }
    var dataAccurate by remember { mutableStateOf(false) }

    Dialog(
        onDismissRequest = { if (!isLoading) onDismiss() },
        properties = DialogProperties(
            usePlatformDefaultWidth = false,
            decorFitsSystemWindows = false,
        ),
    ) {
        val dialogWindow = (LocalView.current.parent as? DialogWindowProvider)?.window
        SideEffect {
            dialogWindow?.let { w ->
                w.setLayout(
                    WindowManager.LayoutParams.MATCH_PARENT,
                    WindowManager.LayoutParams.MATCH_PARENT,
                )
                WindowCompat.setDecorFitsSystemWindows(w, false)
            }
        }
        Box(
            modifier = Modifier
                .fillMaxSize()
                .windowInsetsPadding(WindowInsets.safeDrawing)
                .padding(16.dp),
            contentAlignment = Alignment.Center,
        ) {
            BoxWithConstraints(modifier = Modifier.fillMaxWidth()) {
                val dialogMaxHeight = this.maxHeight
                Card(
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(max = dialogMaxHeight),
                    shape = RoundedCornerShape(16.dp),
                ) {
                    Column(
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(max = dialogMaxHeight)
                            .verticalScroll(rememberScrollState())
                            .padding(20.dp),
                        verticalArrangement = Arrangement.spacedBy(8.dp),
                    ) {
                    Text(
                        text = "Подтвердите согласие перед покупкой",
                        style = MaterialTheme.typography.titleMedium,
                        fontWeight = FontWeight.Bold,
                    )
                    Text(
                        text = "Вы покупаете абонемент у клуба «${Brand.name}».",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    Text(
                        text = "Нажимая «Согласен, приобрести абонемент», Вы подтверждаете, что ознакомились с тарифом и условиями приобретения абонемента, согласны с условиями нижеуказанных документов, а также прочитали Правила техники безопасности в Клубе и Правила использования тренажёров.",
                        style = MaterialTheme.typography.bodySmall,
                    )
                    ConsentLinkText(
                        text = "Публичная оферта",
                        onClick = { onOpenPdf(ClubPurchaseDocuments.offer) },
                    )
                    ConsentLinkText(
                        text = "Политика обработки и защиты персональных данных Клуба",
                        onClick = { onOpenPdf(ClubPurchaseDocuments.privacy) },
                    )
                    context.visitingRulesUrl?.takeIf { it.isNotBlank() }?.let { url ->
                        ConsentLinkText(
                            text = "Правила посещения",
                            onClick = { onOpenExternalUrl(url) },
                        )
                    }
                    context.safetyRulesUrl?.takeIf { it.isNotBlank() }?.let { url ->
                        ConsentLinkText(
                            text = "Правила техники безопасности",
                            onClick = { onOpenExternalUrl(url) },
                        )
                    }
                    Text(
                        text = "Приобретая абонемент, Вы заключаете договор напрямую с Клубом.",
                        style = MaterialTheme.typography.bodySmall,
                    )
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(top = 8.dp),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(12.dp),
                    ) {
                        Switch(
                            checked = safetyBriefed,
                            onCheckedChange = { safetyBriefed = it },
                            enabled = !isLoading,
                        )
                        Text(
                            text = "Я проинструктирован по технике безопасности в Клубе",
                            style = MaterialTheme.typography.bodySmall,
                            modifier = Modifier.weight(1f),
                        )
                    }
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(top = 4.dp),
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(12.dp),
                    ) {
                        Checkbox(
                            checked = dataAccurate,
                            onCheckedChange = { dataAccurate = it },
                            enabled = !isLoading,
                        )
                        Text(
                            text = "Подтверждаю достоверность предоставленных данных",
                            style = MaterialTheme.typography.bodySmall,
                            modifier = Modifier.weight(1f),
                        )
                    }
                    Spacer(modifier = Modifier.height(12.dp))
                    error?.takeIf { it.isNotBlank() }?.let {
                        Text(
                            text = it,
                            color = MaterialTheme.colorScheme.error,
                            style = MaterialTheme.typography.bodySmall,
                        )
                    }
                    Button(
                        onClick = onConfirm,
                        enabled = safetyBriefed && dataAccurate && !isLoading,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = 48.dp),
                        colors = ButtonDefaults.buttonColors(containerColor = Primary),
                    ) {
                        Text(
                            text = if (isLoading) "Оформляем…" else "Согласен, приобрести абонемент",
                            fontWeight = FontWeight.SemiBold,
                        )
                    }
                    OutlinedButton(
                        onClick = onDismiss,
                        enabled = !isLoading,
                        modifier = Modifier
                            .fillMaxWidth()
                            .heightIn(min = 48.dp),
                    ) {
                        Text("Назад")
                    }
                    Spacer(modifier = Modifier.height(8.dp))
                }
            }
        }
        }
    }
}

@Composable
private fun ConsentLinkText(
    text: String,
    onClick: () -> Unit,
) {
    val annotated = buildAnnotatedString {
        pushStringAnnotation("LINK", "link")
        withStyle(SpanStyle(textDecoration = TextDecoration.Underline)) {
            append(text)
        }
        pop()
    }
    androidx.compose.foundation.text.ClickableText(
        text = annotated,
        style = MaterialTheme.typography.bodySmall.copy(color = MaterialTheme.colorScheme.primary),
        modifier = Modifier.padding(start = 4.dp),
        onClick = { offset ->
            val annotations = annotated.getStringAnnotations("LINK", offset, offset)
            if (annotations.isNotEmpty()) onClick()
        },
    )
}
