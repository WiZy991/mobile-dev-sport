package com.fitnessclub.app.ui.screens.auth

import android.content.Context
import android.graphics.Color as AndroidColor
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.View
import android.view.inputmethod.EditorInfo
import android.widget.EditText
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import android.view.autofill.AutofillManager

/** Какой смысл у поля для парольного менеджера. */
enum class CredentialKind {
    Username,
    Password,
    NewUsername,
    NewPassword,
}

enum class CredentialFieldStyle {
    Login,
    RegisterOrange,
    Settings,
}

fun CredentialKind.androidAutofillHints(): Array<String> = when (this) {
    CredentialKind.Username -> arrayOf("username", "emailAddress")
    CredentialKind.Password -> arrayOf("password")
    CredentialKind.NewUsername -> arrayOf("newUsername", "emailAddress")
    CredentialKind.NewPassword -> arrayOf("newPassword")
}

/**
 * Обычное Android-поле: Compose 1.6 не отдаёт менеджеру паролей
 * класс EditText, тип ввода и значение, поэтому подсказки AutofillNode недостаточно.
 */
@Composable
fun CredentialNativeField(
    value: String,
    onValueChange: (String) -> Unit,
    label: String,
    kind: CredentialKind,
    modifier: Modifier = Modifier,
    hint: String = label,
    style: CredentialFieldStyle = CredentialFieldStyle.Login,
    passwordVisible: Boolean = true,
    imeAction: ImeAction = ImeAction.Done,
    onImeAction: () -> Unit = {},
    readOnly: Boolean = false,
    onFocusLost: () -> Unit = {},
    trailing: (@Composable () -> Unit)? = null,
) {
    val density = LocalDensity.current
    val textSizeSp = with(density) { 16.sp.toPx() / density.density }
    val colors = credentialFieldColors(style)
    val callback = remember { CredentialChangeCallback() }
    callback.onValueChange = onValueChange
    callback.onImeAction = onImeAction
    callback.onFocusLost = onFocusLost

    Row(
        modifier = modifier.fillMaxWidth(),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        AndroidView(
            modifier = Modifier
                .weight(1f)
                .heightIn(min = 48.dp)
                .padding(vertical = 4.dp),
            factory = { context ->
                EditText(context).apply {
                    background = null
                    setBackgroundColor(AndroidColor.TRANSPARENT)
                    setPadding(0, 0, 0, 0)
                    importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_YES
                    setAutofillHints(*kind.androidAutofillHints())
                    setHint(hint)
                    setHintTextColor(colors.hint)
                    setTextColor(colors.text)
                    setTextSize(textSizeSp)
                    isSingleLine = true
                    inputType = credentialInputType(kind, passwordVisible)
                    imeOptions = imeAction.toEditorInfo()
                    setText(value)
                    setSelection(value.length)
                    addTextChangedListener(object : TextWatcher {
                        override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) = Unit
                        override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) = Unit
                        override fun afterTextChanged(s: Editable?) {
                            if (callback.suppress) return
                            callback.onValueChange(s?.toString().orEmpty())
                        }
                    })
                    setOnFocusChangeListener { _, hasFocus ->
                        if (!hasFocus) callback.onFocusLost()
                    }
                    setOnEditorActionListener { _, actionId, _ ->
                        if (actionId == EditorInfo.IME_ACTION_DONE ||
                            actionId == EditorInfo.IME_ACTION_NEXT ||
                            actionId == EditorInfo.IME_ACTION_GO
                        ) {
                            callback.onImeAction()
                            true
                        } else {
                            false
                        }
                    }
                }
            },
            update = { editText ->
                editText.setHint(hint)
                editText.setHintTextColor(colors.hint)
                editText.setTextColor(colors.text)
                editText.isEnabled = true
                editText.isFocusable = !readOnly
                editText.isFocusableInTouchMode = !readOnly
                editText.isCursorVisible = !readOnly
                val nextType = credentialInputType(kind, passwordVisible)
                if (editText.inputType != nextType) {
                    val cursor = editText.selectionEnd
                    editText.inputType = nextType
                    editText.setSelection(cursor.coerceIn(0, editText.text?.length ?: 0))
                }
                editText.imeOptions = imeAction.toEditorInfo()
                val current = editText.text?.toString().orEmpty()
                if (current != value) {
                    callback.suppress = true
                    editText.setText(value)
                    editText.setSelection(value.length)
                    callback.suppress = false
                }
            },
        )
        trailing?.invoke()
    }
}

private class CredentialChangeCallback {
    var suppress: Boolean = false
    var onValueChange: (String) -> Unit = {}
    var onImeAction: () -> Unit = {}
    var onFocusLost: () -> Unit = {}
}

private data class CredentialFieldColors(
    val text: Int,
    val hint: Int,
)

@Composable
private fun credentialFieldColors(style: CredentialFieldStyle): CredentialFieldColors = when (style) {
    CredentialFieldStyle.Login -> CredentialFieldColors(
        text = Color(0xFF1C1C1C).toArgb(),
        hint = Color(0xFF1C1C1C).copy(alpha = 0.55f).toArgb(),
    )
    CredentialFieldStyle.RegisterOrange -> CredentialFieldColors(
        text = AndroidColor.WHITE,
        hint = AndroidColor.argb(200, 255, 255, 255),
    )
    CredentialFieldStyle.Settings -> CredentialFieldColors(
        text = Color(0xFF1C1C1C).toArgb(),
        hint = Color(0xFF1C1C1C).copy(alpha = 0.55f).toArgb(),
    )
}

private fun credentialInputType(kind: CredentialKind, passwordVisible: Boolean): Int {
    val password = kind == CredentialKind.Password || kind == CredentialKind.NewPassword
    return if (password) {
        if (passwordVisible) {
            InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_VISIBLE_PASSWORD
        } else {
            InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
    } else {
        InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS
    }
}

private fun ImeAction.toEditorInfo(): Int = when (this) {
    ImeAction.Next -> EditorInfo.IME_ACTION_NEXT
    ImeAction.Go -> EditorInfo.IME_ACTION_GO
    ImeAction.Send -> EditorInfo.IME_ACTION_SEND
    else -> EditorInfo.IME_ACTION_DONE
}

/** После успешного входа или регистрации показывает «Сохранить пароль». */
fun Context.commitCredentialAutofill() {
    getSystemService(AutofillManager::class.java)?.commit()
}

