package com.fitnessclub.app.ui.screens.auth

import android.content.Context
import android.view.View
import android.view.autofill.AutofillManager
import android.view.autofill.AutofillValue
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.ExperimentalComposeUiApi
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.AutofillNode
import androidx.compose.ui.autofill.AutofillType
import androidx.compose.ui.composed
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.layout.boundsInWindow
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalAutofill
import androidx.compose.ui.platform.LocalAutofillTree
import androidx.compose.ui.platform.LocalView

/** Какой смысл у поля для парольного менеджера. */
enum class CredentialKind {
    Username,
    Password,
    NewUsername,
    NewPassword,
}

@OptIn(ExperimentalComposeUiApi::class)
private fun CredentialKind.toAutofillTypes(): List<AutofillType> = when (this) {
    CredentialKind.Username -> listOf(AutofillType.Username, AutofillType.EmailAddress)
    CredentialKind.Password -> listOf(AutofillType.Password)
    CredentialKind.NewUsername -> listOf(AutofillType.NewUsername, AutofillType.EmailAddress)
    CredentialKind.NewPassword -> listOf(AutofillType.NewPassword)
}

/**
 * Помечает поле так, чтобы Bitwarden и системный автозаполнитель
 * предлагали сохранённый логин или пароль и могли запомнить новый.
 */
@OptIn(ExperimentalComposeUiApi::class)
fun Modifier.credentialAutofill(
    kind: CredentialKind,
    value: String,
    onFill: (String) -> Unit,
): Modifier = composed {
    val latestFill by rememberUpdatedState(onFill)
    val view = LocalView.current
    val autofill = LocalAutofill.current
    val tree = LocalAutofillTree.current
    val node = remember(kind) {
        AutofillNode(
            autofillTypes = kind.toAutofillTypes(),
            onFill = { latestFill(it) },
        )
    }

    DisposableEffect(node) {
        tree += node
        view.importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_YES
        onDispose { tree.children.remove(node.id) }
    }

    LaunchedEffect(value) {
        val manager = view.context.getSystemService(AutofillManager::class.java) ?: return@LaunchedEffect
        if (!view.isAttachedToWindow) return@LaunchedEffect
        runCatching {
            manager.notifyValueChanged(view, node.id, AutofillValue.forText(value))
        }
    }

    onGloballyPositioned { coordinates ->
        node.boundingBox = coordinates.boundsInWindow()
    }.onFocusChanged { focus ->
        if (focus.isFocused) {
            autofill?.requestAutofillForNode(node)
        } else {
            autofill?.cancelAutofillForNode(node)
        }
    }
}

/** После успешного входа или регистрации показывает «Сохранить пароль». */
fun Context.commitCredentialAutofill() {
    getSystemService(AutofillManager::class.java)?.commit()
}
