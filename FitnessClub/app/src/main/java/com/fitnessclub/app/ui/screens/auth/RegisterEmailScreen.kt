package com.fitnessclub.app.ui.screens.auth

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TextField
import androidx.compose.material3.TextFieldDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.fitnessclub.app.ui.theme.Primary
import com.fitnessclub.app.ui.theme.PrimaryVariant
import com.fitnessclub.app.ui.util.openUrgentSupport

@Composable
fun RegisterEmailScreen(
    viewModel: RegisterViewModel,
    onBack: () -> Unit,
    onContinue: () -> Unit,
    onLoggedIn: () -> Unit,
) {
    val state by viewModel.uiState.collectAsState()
    val context = LocalContext.current

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(Brush.verticalGradient(listOf(Primary, PrimaryVariant))),
    ) {
        Column(
            modifier = Modifier
                .fillMaxSize()
                .statusBarsPadding()
                .imePadding()
                .navigationBarsPadding()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 20.dp, vertical = 8.dp),
        ) {
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.Start) {
                IconButton(onClick = onBack) {
                    Icon(
                        Icons.AutoMirrored.Filled.ArrowBack,
                        contentDescription = "Назад",
                        tint = Color.White,
                    )
                }
            }
            RegisterFlowHeader(
                step = registerEmailStep(),
                title = "Укажите email",
                total = registerFlowSteps(phoneRegistration = true),
            )
            Text(
                "По email мы проверим, есть ли у вас уже аккаунт.",
                style = MaterialTheme.typography.bodyMedium,
                color = Color.White.copy(0.85f),
                modifier = Modifier.padding(bottom = 12.dp),
            )
            TextField(
                value = state.email,
                onValueChange = viewModel::onEmailChange,
                modifier = Modifier.fillMaxWidth(),
                label = { Text("E-mail *", color = Color.White.copy(0.78f)) },
                isError = state.emailError != null,
                supportingText = state.emailError?.let { { Text(it, color = Color(0xFFFFE0B2)) } },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email),
                colors = TextFieldDefaults.colors(
                    focusedTextColor = Color.White,
                    unfocusedTextColor = Color.White,
                    focusedContainerColor = Color.Transparent,
                    unfocusedContainerColor = Color.Transparent,
                    focusedIndicatorColor = Color.White.copy(alpha = 0.85f),
                    unfocusedIndicatorColor = Color.White.copy(alpha = 0.55f),
                    cursorColor = Color.White,
                    errorIndicatorColor = Color(0xFFFFE0B2),
                    errorTextColor = Color(0xFFFFE0B2),
                    errorContainerColor = Color.Transparent,
                ),
            )
            Spacer(Modifier.height(24.dp))
            RegisterPrimaryButton(
                text = "Далее",
                onClick = { viewModel.submitRegisterEmail(onContinue, onLoggedIn) },
                loading = state.emailCheckLoading,
            )
            Spacer(Modifier.height(16.dp))
        }
    }

    state.emailTakenMaskedPhone?.let { masked ->
        AlertDialog(
            onDismissRequest = viewModel::dismissEmailTaken,
            title = { Text("Аккаунт уже есть") },
            text = {
                Text(
                    (state.error ?: "Аккаунт с этой почтой уже есть.") +
                        " Телефон в профиле: $masked. Обратитесь в поддержку, чтобы восстановить доступ.",
                )
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        openUrgentSupport(context, state.supportPhone, state.supportEmail)
                    },
                ) { Text("Связаться с поддержкой") }
            },
            dismissButton = {
                OutlinedButton(onClick = viewModel::dismissEmailTaken) {
                    Text("Ввести другой email")
                }
            },
        )
    }
}
