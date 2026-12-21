package com.fitnessclub.app.data.repository

import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.api.userMessage
import com.fitnessclub.app.data.api.FitnessApi
import com.fitnessclub.app.data.api.PromoCodeRequest
import com.fitnessclub.app.data.api.PromoValidationResponse
import com.fitnessclub.app.data.api.SubscriptionPaymentInitResponse
import com.fitnessclub.app.data.api.SubscriptionPaymentQuoteResponse
import com.fitnessclub.app.data.model.Subscription
import com.fitnessclub.app.data.model.SubscriptionPlan
import com.google.gson.annotations.SerializedName
import android.content.Context
import com.google.gson.Gson
import com.google.gson.reflect.TypeToken
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flow
import javax.inject.Inject
import javax.inject.Singleton

data class PromoValidationResult(
    val isValid: Boolean,
    val code: String? = null,
    val discountPercent: Double? = null,
    val discountAmount: Double? = null,
    val error: String? = null,
)

@Singleton
class SubscriptionRepository @Inject constructor(
    private val api: FitnessApi,
    private val gson: Gson,
    @ApplicationContext private val context: Context,
) {
    private val cachePrefs = context.getSharedPreferences("subscription_cache", Context.MODE_PRIVATE)

    fun cachedSubscriptions(): List<Subscription>? {
        val raw = cachePrefs.getString(KEY_MY_SUBSCRIPTIONS, null)?.trim().orEmpty()
        if (raw.isEmpty()) return null
        return runCatching {
            val type = object : TypeToken<List<Subscription>>() {}.type
            gson.fromJson<List<Subscription>>(raw, type)
        }.getOrNull()
    }

    fun getMySubscriptions(): Flow<ApiResult<List<Subscription>>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.getMySubscriptions()
            if (response.isSuccessful && response.body() != null) {
                val body = response.body()!!
                cachePrefs.edit().putString(KEY_MY_SUBSCRIPTIONS, gson.toJson(body)).apply()
                emit(ApiResult.Success(body))
            } else {
                emit(ApiResult.Error("Ошибка загрузки абонементов", response.code()))
            }
        } catch (e: kotlinx.coroutines.CancellationException) {
            throw e
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }

    companion object {
        private const val KEY_MY_SUBSCRIPTIONS = "my_subscriptions_json"
    }
    
    fun getSubscriptionPlans(): Flow<ApiResult<List<SubscriptionPlan>>> = flow {
        emit(ApiResult.Loading)
        emit(loadSubscriptionPlansFromApi())
    }
    
    suspend fun getSubscriptionPlansSuspend(): ApiResult<List<SubscriptionPlan>> {
        return loadSubscriptionPlansFromApi()
    }

    private suspend fun loadSubscriptionPlansFromApi(): ApiResult<List<SubscriptionPlan>> {
        return try {
            val response = api.getSubscriptionPlans()
            when {
                response.isSuccessful && !response.body().isNullOrEmpty() -> {
                    ApiResult.Success(response.body()!!)
                }
                response.isSuccessful && response.body().isNullOrEmpty() -> {
                    ApiResult.Error("Тарифы не настроены на сервере")
                }
                else -> {
                    ApiResult.Error(
                        message = "Не удалось загрузить тарифы (${response.code()})",
                        code = response.code(),
                    )
                }
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось загрузить тарифы"))
        }
    }

    suspend fun validatePromoCode(code: String): PromoValidationResult {
        return try {
            val response = api.validatePromoCode(PromoCodeRequest(promoCode = code))
            if (response.isSuccessful && response.body() != null) {
                val body = response.body()!!
                if (body.promoValid) {
                    PromoValidationResult(
                        isValid = true,
                        code = body.promoCode ?: code.uppercase(),
                        discountPercent = body.discountPercent,
                        discountAmount = body.discountAmount,
                    )
                } else {
                    PromoValidationResult(
                        isValid = false,
                        error = body.promoError ?: "Промокод недействителен",
                    )
                }
            } else {
                PromoValidationResult(isValid = false, error = "Не удалось проверить промокод")
            }
        } catch (e: Exception) {
            PromoValidationResult(isValid = false, error = e.userMessage("Неизвестная ошибка"))
        }
    }

    suspend fun quoteSubscriptionPayment(planId: String, promoCode: String?): ApiResult<SubscriptionPaymentQuoteResponse> {
        return try {
            val response = api.quoteSubscriptionPayment(
                com.fitnessclub.app.data.api.PurchaseSubscriptionRequest(
                    planId = planId,
                    promoCode = promoCode,
                )
            )
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                ApiResult.Error("Ошибка расчёта цены", response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    suspend fun purchaseSubscription(
        planId: String,
        promoCode: String? = null,
        clubId: Int? = null,
    ): PurchaseSubscriptionOutcome {
        return try {
            val response = api.initSubscriptionPayment(
                com.fitnessclub.app.data.api.PurchaseSubscriptionRequest(
                    planId = planId,
                    promoCode = promoCode,
                    clubId = clubId,
                )
            )
            if (response.isSuccessful && response.body() != null) {
                val body = response.body()!!
                val amount = body.finalPrice.takeIf { it > 0 } ?: body.amount
                if (body.provider == "yookassa") {
                    PurchaseSubscriptionOutcome.PaymentRequired(
                        paymentId = body.paymentId,
                        paymentUrl = body.confirmationUrl?.takeIf { it.isNotBlank() }
                            ?: body.paymentUrl?.takeIf { it.isNotBlank() },
                        amount = amount,
                        provider = "yookassa",
                        title = body.planName?.takeIf { it.isNotBlank() } ?: "Абонемент",
                        paymentMethodType = body.paymentMethodType,
                    )
                } else if (!body.paymentUrl.isNullOrBlank()) {
                    PurchaseSubscriptionOutcome.PaymentRequired(
                        paymentId = body.paymentId,
                        paymentUrl = body.paymentUrl,
                        amount = amount,
                    )
                } else {
                    PurchaseSubscriptionOutcome.Error("Не получен URL оплаты")
                }
            } else {
                val raw = response.errorBody()?.string().orEmpty()
                val parsed = runCatching {
                    gson.fromJson(raw, SubscriptionPurchaseErrorBody::class.java)
                }.getOrNull()
                when {
                    response.code() == 403 &&
                        parsed?.code == "verification_required" &&
                        !parsed.authorizeUrl.isNullOrBlank() -> {
                        PurchaseSubscriptionOutcome.VerificationRequired(
                            authorizeUrl = parsed.authorizeUrl,
                            message = parsed.message
                                ?: "Требуется верификация через Сбер ID. После успеха вернитесь и нажмите «Купить» снова.",
                        )
                    }
                    parsed?.code == "passport_required" -> {
                        PurchaseSubscriptionOutcome.PassportRequired(
                            message = parsed.message
                                ?: parsed.error
                                ?: "Для покупки заполните паспортные данные",
                        )
                    }
                    parsed?.code == "email_unverified" -> {
                        PurchaseSubscriptionOutcome.EmailUnverified(
                            message = parsed.message
                                ?: parsed.error
                                ?: "Подтвердите email, чтобы оформить абонемент",
                        )
                    }
                    else -> {
                        val msg = humanizeApiError(
                            httpCode = response.code(),
                            raw = raw,
                            parsedCode = parsed?.code,
                            parsedMessage = parsed?.message,
                            parsedError = parsed?.error,
                            fallback = "Ошибка инициализации оплаты",
                        )
                        PurchaseSubscriptionOutcome.Error(msg, response.code())
                    }
                }
            }
        } catch (e: Exception) {
            PurchaseSubscriptionOutcome.Error(e.userMessage("Неизвестная ошибка"), null)
        }
    }

    suspend fun submitYooKassaToken(
        paymentId: Int,
        paymentToken: String,
    ): ApiResult<SubscriptionPaymentInitResponse> {
        return try {
            val response = api.submitYooKassaToken(paymentId, com.fitnessclub.app.data.api.YooKassaTokenRequest(paymentToken))
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                val raw = response.errorBody()?.string().orEmpty()
                val parsed = runCatching {
                    gson.fromJson(raw, SubscriptionPurchaseErrorBody::class.java)
                }.getOrNull()
                ApiResult.Error(
                    message = humanizeApiError(
                        httpCode = response.code(),
                        raw = raw,
                        parsedCode = parsed?.code,
                        parsedMessage = parsed?.message,
                        parsedError = parsed?.error,
                        fallback = "Не удалось провести оплату",
                    ),
                    code = response.code(),
                )
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось провести оплату"))
        }
    }

    suspend fun getPaymentStatus(paymentId: Int): ApiResult<SubscriptionPaymentInitResponse> {
        return try {
            val response = api.getPaymentStatus(paymentId)
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                ApiResult.Error("Ошибка статуса оплаты", response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }
    
    fun freezeSubscription(subscriptionId: String, days: Int): Flow<ApiResult<Subscription>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.freezeSubscription(subscriptionId, days)
            if (response.isSuccessful && response.body() != null) {
                emit(ApiResult.Success(response.body()!!))
            } else {
                emit(ApiResult.Error("Ошибка заморозки", response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }
    
    fun unfreezeSubscription(subscriptionId: String): Flow<ApiResult<Subscription>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.unfreezeSubscription(subscriptionId)
            if (response.isSuccessful && response.body() != null) {
                emit(ApiResult.Success(response.body()!!))
            } else {
                emit(ApiResult.Error("Ошибка разморозки", response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }

    fun cancelSubscription(subscriptionId: String): Flow<ApiResult<Subscription>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.cancelSubscription(subscriptionId)
            if (response.isSuccessful && response.body() != null) {
                emit(ApiResult.Success(response.body()!!))
            } else {
                emit(ApiResult.Error("Ошибка отмены абонемента", response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }
}

private data class SubscriptionPurchaseErrorBody(
    @SerializedName("code") val code: String? = null,
    @SerializedName("message") val message: String? = null,
    @SerializedName("error") val error: String? = null,
    @SerializedName("authorize_url") val authorizeUrl: String? = null,
)

private fun humanizeApiError(
    httpCode: Int?,
    raw: String,
    parsedCode: String?,
    parsedMessage: String?,
    parsedError: String?,
    fallback: String,
): String {
    parsedMessage?.takeIf { it.isNotBlank() }?.let { return it }

    when (parsedCode) {
        "user_blocked" -> return "Аккаунт заблокирован. Обратитесь в клуб."
        "token_expired", "invalid_token" -> return "Сессия истекла. Выйдите и войдите в приложение снова."
        "missing_token" -> return "Войдите в приложение, чтобы оплатить абонемент."
        "passport_required" -> return "Для покупки абонемента заполните паспортные данные"
        "email_unverified" -> return "Подтвердите email, чтобы оформить абонемент"
        "club_required" -> return "Не выбран зал для абонемента. Выберите клуб в профиле и повторите покупку."
    }

    when (parsedError?.trim()) {
        "Access denied" -> return "Аккаунт заблокирован. Обратитесь в клуб."
        "Unauthorized" -> return "Сессия истекла. Выйдите и войдите в приложение снова."
        "Forbidden" -> return "Нет доступа к оплате. Войдите снова или обратитесь в клуб."
    }

    if (raw.contains("<!DOCTYPE", ignoreCase = true) || raw.contains("<html", ignoreCase = true)) {
        return when (httpCode) {
            404 -> "Сервис оплаты на сервере не настроен (404). Обратитесь в поддержку клуба."
            502, 503 -> "Сервер временно недоступен. Попробуйте позже."
            else -> "Ошибка сервера (${httpCode ?: "?"}). Попробуйте позже или обратитесь в клуб."
        }
    }

    val fromBody = parsedError?.takeIf { it.isNotBlank() }
        ?: extractJsonErrorText(raw)
    return fromBody ?: fallback
}

private fun extractJsonErrorText(raw: String): String? {
    if (raw.isBlank()) return null
    val match = Regex(""""(?:error|message)"\s*:\s*"((?:\\.|[^"\\])*)"""").find(raw) ?: return null
    val decoded = Regex("""\\u([0-9a-fA-F]{4})""").replace(match.groupValues[1]) {
        it.groupValues[1].toInt(16).toChar().toString()
    }.replace("\\\"", "\"").replace("\\n", "\n")
    return decoded.takeIf { it.isNotBlank() && !it.trimStart().startsWith("{") }
}
