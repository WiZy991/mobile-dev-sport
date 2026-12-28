package com.fitnessclub.app.ui.screens.auth

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import com.fitnessclub.app.data.config.Brand
import com.fitnessclub.app.ui.components.BrandHeader
import com.fitnessclub.app.ui.theme.Primary

const val REGISTER_FLOW_STEPS = 4
const val REGISTER_PHONE_FLOW_STEPS = 5

fun registerFlowSteps(phoneRegistration: Boolean): Int =
    if (phoneRegistration) REGISTER_PHONE_FLOW_STEPS else REGISTER_FLOW_STEPS

fun registerEmailStep(): Int = 2

fun registerClubStep(phoneRegistration: Boolean): Int = if (phoneRegistration) 5 else 2

fun registerPersonalStep(): Int = 3

fun registerAccountStep(): Int = 4

@Composable
fun RegisterFlowHeader(
    step: Int,
    title: String,
    total: Int = REGISTER_FLOW_STEPS,
) {
    Column(Modifier.fillMaxWidth()) {
        RegisterStepDots(current = step, total = total)
        Text(
            text = "Шаг $step из $total",
            color = Color.White.copy(0.8f),
            style = MaterialTheme.typography.labelMedium,
            modifier = Modifier
                .fillMaxWidth()
                .padding(bottom = 8.dp),
            textAlign = TextAlign.Center,
        )
        BrandHeader(
            brandName = Brand.name,
            subtitle = title,
            modifier = Modifier
                .fillMaxWidth()
                .padding(bottom = 12.dp),
        )
    }
}

@Composable
fun RegisterPrimaryButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    loading: Boolean = false,
) {
    Button(
        onClick = onClick,
        enabled = enabled && !loading,
        modifier = modifier
            .fillMaxWidth()
            .height(52.dp),
        shape = RoundedCornerShape(28.dp),
        colors = ButtonDefaults.buttonColors(
            containerColor = Color.White.copy(0.92f),
            contentColor = Primary,
            disabledContainerColor = Color.White.copy(0.35f),
            disabledContentColor = Primary.copy(alpha = 0.7f),
        ),
    ) {
        if (loading) {
            CircularProgressIndicator(Modifier.size(24.dp), color = Primary, strokeWidth = 2.dp)
        } else {
            Text(text, fontWeight = FontWeight.Bold)
        }
    }
}

@Composable
fun RegisterReadOnlyValue(
    label: String,
    value: String,
) {
    Column(
        Modifier
            .fillMaxWidth()
            .padding(vertical = 8.dp),
    ) {
        Text(label, color = Color.White.copy(0.7f), style = MaterialTheme.typography.bodySmall)
        Text(
            value.ifBlank { "—" },
            color = Color.White,
            style = MaterialTheme.typography.bodyLarge,
            modifier = Modifier.padding(top = 2.dp),
        )
    }
}

@Composable
private fun RegisterStepDots(current: Int, total: Int) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .padding(bottom = 8.dp),
        horizontalArrangement = Arrangement.Center,
        verticalAlignment = Alignment.CenterVertically,
    ) {
        repeat(total) { index ->
            val step = index + 1
            val active = step <= current
            Box(
                modifier = Modifier
                    .size(if (step == current) 10.dp else 8.dp)
                    .background(
                        if (active) Color.White else Color.White.copy(0.35f),
                        CircleShape,
                    ),
            )
            if (step != total) {
                Spacer(
                    Modifier
                        .width(28.dp)
                        .height(2.dp)
                        .background(Color.White.copy(if (step < current) 0.9f else 0.25f)),
                )
            }
        }
    }
}
