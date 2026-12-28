package com.fitnessclub.app.ui.screens.profile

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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.fitnessclub.app.ui.components.LoadErrorState
import com.fitnessclub.app.ui.theme.Primary
import com.fitnessclub.app.ui.util.openUrgentSupport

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
    var showConfirmDialog by remember { mutableStateOf(false) }
    val dateMask = remember { DateDotsVisualTransformation() }
    val locked = uiState.readOnly

    if (showConfirmDialog) {
        AlertDialog(
            onDismissRequest = { showConfirmDialog = false },
            title = { Text("Внимание!") },
            text = {
                Text("Проверьте корректность введенных данных. Внести в них изменения можно будет только через администратора.")
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        showConfirmDialog = false
                        viewModel.save()
                    },
                ) { Text("Все верно") }
            },
            dismissButton = {
                TextButton(onClick = { showConfirmDialog = false }) { Text("Хочу проверить") }
            },
        )
    }

    if (showAdminDialog) {
        AlertDialog(
            onDismissRequest = { showAdminDialog = false },
            title = { Text("Внести изменения") },
            text = { Text("Внести изменения в данные можно только через администратора") },
            confirmButton = {
                TextButton(
                    onClick = {
                        showAdminDialog = false
                        openUrgentSupport(context, uiState.supportPhone, uiState.supportEmail)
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
    ) { padding ->
        when {
            uiState.isLoading -> {
                Box(
                    modifier = Modifier
                        .fillMaxSize()
                        .padding(padding),
                    contentAlignment = Alignment.Center,
                ) {
                    CircularProgressIndicator()
                }
            }
            uiState.loadError != null -> {
                LoadErrorState(
                    message = uiState.loadError!!,
                    onRetry = { viewModel.load() },
                    modifier = Modifier.padding(padding),
                )
            }
            else -> Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(padding)
                .navigationBarsPadding()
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
                onBlur = { viewModel.onFieldBlur("name") },
                label = "ФИО",
                enabled = !locked,
                error = uiState.fieldErrors["name"],
                minLines = 2,
            )
            ContractField(
                value = uiState.birthDigits,
                onValueChange = viewModel::onBirthDigits,
                onBlur = { viewModel.onFieldBlur("dob") },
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
                    onBlur = { viewModel.onFieldBlur("series") },
                    label = "Серия",
                    enabled = !locked,
                    error = uiState.fieldErrors["series"],
                    keyboardType = KeyboardType.Number,
                    modifier = Modifier.weight(1f),
                )
                ContractField(
                    value = uiState.number,
                    onValueChange = viewModel::onNumber,
                    onBlur = { viewModel.onFieldBlur("number") },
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
                onBlur = { viewModel.onFieldBlur("issuedBy") },
                label = "Кем выдан",
                enabled = !locked,
                error = uiState.fieldErrors["issuedBy"],
                minLines = 2,
            )
            ContractField(
                value = uiState.issueDigits,
                onValueChange = viewModel::onIssueDigits,
                onBlur = { viewModel.onFieldBlur("issue") },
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
                onBlur = { viewModel.onFieldBlur("address") },
                label = "Адрес прописки",
                enabled = !locked,
                error = uiState.fieldErrors["address"],
                minLines = 3,
            )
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
                    onClick = {
                        if (viewModel.validateBeforeSave()) showConfirmDialog = true
                    },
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
            Spacer(Modifier.height(8.dp))
        }
        }
    }
}

@Composable
private fun ContractField(
    value: String,
    onValueChange: (String) -> Unit,
    onBlur: () -> Unit = {},
    label: String,
    enabled: Boolean,
    error: String?,
    modifier: Modifier = Modifier.fillMaxWidth(),
    keyboardType: KeyboardType = KeyboardType.Text,
    visualTransformation: androidx.compose.ui.text.input.VisualTransformation? = null,
    placeholder: String? = null,
    minLines: Int = 1,
) {
    val shown = if (!enabled && visualTransformation == null && value.length == 8 && value.all(Char::isDigit)) {
        DateDotsVisualTransformation.formatDateDots(value)
    } else {
        value
    }
    var hadFocus by remember { mutableStateOf(false) }
    OutlinedTextField(
        value = shown,
        onValueChange = { if (enabled) onValueChange(it) },
        label = { Text(label) },
        placeholder = placeholder?.let { { Text(it) } },
        modifier = modifier.onFocusChanged { state ->
            if (hadFocus && !state.isFocused) onBlur()
            hadFocus = state.isFocused
        },
        singleLine = minLines == 1,
        minLines = minLines,
        maxLines = if (minLines == 1) 1 else Int.MAX_VALUE,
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

