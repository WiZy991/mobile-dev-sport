package com.fitnessclub.app.ui.screens.subscriptions

import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.compose.ui.platform.LocalLifecycleOwner
import com.fitnessclub.app.data.model.SubscriptionPlan

/** После «Сохранить» на данных для договора возвращает покупку к согласию. */
@Composable
fun ResumePurchaseAfterContract(
    consumeSaved: () -> Boolean,
    takePlan: () -> SubscriptionPlan?,
    dropPlan: () -> Unit,
    onResume: (SubscriptionPlan) -> Unit,
) {
    val lifecycleOwner = LocalLifecycleOwner.current
    DisposableEffect(lifecycleOwner) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) {
                applyContractReturn(consumeSaved, takePlan, dropPlan, onResume)
            }
        }
        lifecycleOwner.lifecycle.addObserver(observer)
        onDispose { lifecycleOwner.lifecycle.removeObserver(observer) }
    }
    LaunchedEffect(Unit) {
        applyContractReturn(consumeSaved, takePlan, dropPlan, onResume)
    }
}

private fun applyContractReturn(
    consumeSaved: () -> Boolean,
    takePlan: () -> SubscriptionPlan?,
    dropPlan: () -> Unit,
    onResume: (SubscriptionPlan) -> Unit,
) {
    if (consumeSaved()) {
        takePlan()?.let(onResume)
    } else {
        dropPlan()
    }
}
