package com.fitnessclub.app.ui.screens.profile

import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.fitnessclub.app.ui.theme.Primary

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ContractDataScreen(
    onNavigateBack: () -> Unit,
    onSaved: () -> Unit = {},
    viewModel: ContractDataViewModel = hiltViewModel(),
) {
    val uiState by viewModel.uiState.collectAsState()
    LaunchedEffect(viewModel) {
        viewModel.saved.collect { onSaved() }
    }
    val context = LocalContext.current
    var showAdminDialog by remember { mutableStateOf(false) }
    val dateMask = remember { DateDotsVisualTransformation() }
    val locked = uiState.readOnly

    if (showAdminDialog) {
        AlertDialog(
            onDismissRequest = { showAdminDialog = false },
            title = { Text("Внести изменения") },
            text = { Text("Внести изменения в данные можно только через администратора") },
            confirmButton = {
                TextButton(
                    onClick = {
                        showAdminDialog = false
                        openClubContact(context, uiState.supportPhone, uiState.supportEmail)
                    },
                ) { Text("Связаться") }
            },
            dismissButton = {
                TextButton(onClick = { showAdminDialog = false }) { Text("Закрыть") }
            },
        )
    }

    Scaffold(
        modifier = Modifier
            .fillMaxSize()
            .imePadding(),
        topBar = {
            TopAppBar(
                title = { Text("Данные для договора", fontWeight = FontWeight.Bold) },
                navigationIcon = {
                    IconButton(onClick = onNavigateBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Назад")
                    }
                },
                colors = TopAppBarDefaults.topAppBarColors(
                    containerColor = Primary,
                    titleContentColor = MaterialTheme.colorScheme.onPrimary,
                    navigationIconContentColor = MaterialTheme.colorScheme.onPrimary,
                ),
            )
        },
        bottomBar = {
            Column(
                modifier = Modifier
                    .fillMaxWidth()
                    .navigationBarsPadding()
                    .padding(horizontal = 16.dp)
                    .padding(top = 8.dp, bottom = 12.dp),
                verticalArrangement = Arrangement.spacedBy(8.dp),
            ) {
                uiState.error?.let {
                    Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                }
                if (locked) {
                    Button(
                        onClick = { showAdminDialog = true },
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(52.dp),
                        colors = ButtonDefaults.buttonColors(containerColor = Primary),
                        shape = RoundedCornerShape(12.dp),
                    ) {
                        Text("Внести изменения", fontWeight = FontWeight.SemiBold)
                    }
                } else {
                    Button(
                        onClick = { viewModel.save() },
                        enabled = !uiState.isSaving && !uiState.isLoading,
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(52.dp),
                        colors = ButtonDefaults.buttonColors(containerColor = Primary),
                        shape = RoundedCornerShape(12.dp),
                    ) {
                        if (uiState.isSaving) {
                            CircularProgressIndicator(
                                modifier = Modifier.height(22.dp).width(22.dp),
                                strokeWidth = 2.dp,
                                color = MaterialTheme.colorScheme.onPrimary,
                            )
                        } else {
                            Text("Сохранить", fontWeight = FontWeight.SemiBold)
                        }
                    }
                }
            }
        },
    ) { padding ->
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(padding)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp, vertical = 12.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            Text(
                text = if (locked) {
                    "Эти данные уже переданы для договора. Изменить их в приложении нельзя."
                } else {
                    "ФИО и паспорт попадут в договор. Телефон и email меняются в контактных данных."
                },
                style = MaterialTheme.typography.bodySmall,
            )
            ContractField(
                value = uiState.name,
                onValueChange = viewModel::onName,
                label = "ФИО",
                enabled = !locked,
                error = uiState.fieldErrors["name"],
            )
            ContractField(
                value = uiState.birthDigits,
                onValueChange = viewModel::onBirthDigits,
                label = "Дата рождения",
                enabled = !locked,
                error = uiState.fieldErrors["dob"],
                keyboardType = KeyboardType.Number,
                visualTransformation = if (locked) null else dateMask,
                placeholder = "дд.мм.гггг",
            )
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                ContractField(
                    value = uiState.series,
                    onValueChange = viewModel::onSeries,
                    label = "Серия",
                    enabled = !locked,
                    error = uiState.fieldErrors["series"],
                    keyboardType = KeyboardType.Number,
                    modifier = Modifier.weight(1f),
                )
                ContractField(
                    value = uiState.number,
                    onValueChange = viewModel::onNumber,
                    label = "Номер",
                    enabled = !locked,
                    error = uiState.fieldErrors["number"],
                    keyboardType = KeyboardType.Number,
                    modifier = Modifier.weight(1f),
                )
            }
            ContractField(
                value = uiState.issuedBy,
                onValueChange = viewModel::onIssuedBy,
                label = "Кем выдан",
                enabled = !locked,
                error = uiState.fieldErrors["issuedBy"],
            )
            ContractField(
                value = uiState.issueDigits,
                onValueChange = viewModel::onIssueDigits,
                label = "Дата выдачи",
                enabled = !locked,
                error = uiState.fieldErrors["issue"],
                keyboardType = KeyboardType.Number,
                visualTransformation = if (locked) null else dateMask,
                placeholder = "дд.мм.гггг",
            )
            ContractField(
                value = uiState.address,
                onValueChange = viewModel::onAddress,
                label = "Адрес прописки",
                enabled = !locked,
                error = uiState.fieldErrors["address"],
            )
            Spacer(Modifier.height(8.dp))
        }
    }
}

@Composable
private fun ContractField(
    value: String,
    onValueChange: (String) -> Unit,
    label: String,
    enabled: Boolean,
    error: String?,
    modifier: Modifier = Modifier.fillMaxWidth(),
    keyboardType: KeyboardType = KeyboardType.Text,
    visualTransformation: androidx.compose.ui.text.input.VisualTransformation? = null,
    placeholder: String? = null,
) {
    val shown = if (!enabled && visualTransformation == null && value.length == 8 && value.all(Char::isDigit)) {
        DateDotsVisualTransformation.formatDateDots(value)
    } else {
        value
    }
    OutlinedTextField(
        value = shown,
        onValueChange = { if (enabled) onValueChange(it) },
        label = { Text(label) },
        placeholder = placeholder?.let { { Text(it) } },
        modifier = modifier,
        singleLine = true,
        enabled = enabled,
        readOnly = !enabled,
        isError = error != null,
        supportingText = error?.let { { Text(it) } },
        keyboardOptions = KeyboardOptions(keyboardType = keyboardType),
        visualTransformation = visualTransformation ?: androidx.compose.ui.text.input.VisualTransformation.None,
        shape = RoundedCornerShape(12.dp),
        colors = OutlinedTextFieldDefaults.colors(
            disabledTextColor = MaterialTheme.colorScheme.onSurface,
            disabledBorderColor = MaterialTheme.colorScheme.outline,
            disabledLabelColor = MaterialTheme.colorScheme.onSurfaceVariant,
        ),
    )
}

private fun openClubContact(context: android.content.Context, phone: String?, email: String?) {
    val intent = when {
        !phone.isNullOrBlank() -> Intent(Intent.ACTION_DIAL, Uri.parse("tel:${phone.filter { it.isDigit() || it == '+' }}"))
        !email.isNullOrBlank() -> Intent(Intent.ACTION_SENDTO, Uri.parse("mailto:$email"))
        else -> Intent(Intent.ACTION_SENDTO, Uri.parse("mailto:"))
    }
    runCatching { context.startActivity(intent) }
}
