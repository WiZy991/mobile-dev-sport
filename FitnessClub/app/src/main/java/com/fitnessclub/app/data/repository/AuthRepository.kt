package com.fitnessclub.app.data.repository

import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.api.clientFacingMessage
import com.fitnessclub.app.data.api.userMessage
import com.fitnessclub.app.data.api.FitnessApi
import com.fitnessclub.app.data.local.AuthFlowStore
import com.fitnessclub.app.data.local.BiometricLoginStore
import com.fitnessclub.app.data.local.TokenManager
import com.fitnessclub.app.BuildConfig
import com.fitnessclub.app.data.model.ChangePasswordRequest
import com.fitnessclub.app.data.model.CheckEmailRequest
import com.fitnessclub.app.data.model.EmailTicketRequest
import com.fitnessclub.app.data.model.EmailWaitRequest
import com.fitnessclub.app.data.model.CheckEmailResponse
import com.fitnessclub.app.data.model.EmailResendResponse
import com.fitnessclub.app.data.model.LoginHintRequest
import com.fitnessclub.app.data.model.LoginHintResponse
import com.fitnessclub.app.data.model.LoginHintResult
import com.fitnessclub.app.data.model.LoginRequest
import com.fitnessclub.app.data.model.OtpChannelStatus
import com.fitnessclub.app.data.model.OtpRequestBody
import com.fitnessclub.app.data.model.OtpRequestResponse
import com.fitnessclub.app.data.model.OtpVerifyBody
import com.fitnessclub.app.data.model.OtpVerifyResponse
import com.fitnessclub.app.data.model.PasswordForgotRequest
import com.fitnessclub.app.data.model.PasswordResetRequest
import com.fitnessclub.app.data.model.ProfilePatchRequest
import com.fitnessclub.app.data.model.RegisterRequest
import com.fitnessclub.app.data.model.SberCallbackRequest
import com.fitnessclub.app.data.model.SberLoginRequest
import com.fitnessclub.app.data.model.AuthResponse
import com.fitnessclub.app.data.model.User
import com.fitnessclub.app.push.NotificationPermissionPrompt
import com.google.gson.Gson
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.flow
import com.google.gson.annotations.SerializedName
import retrofit2.Response
import javax.inject.Inject
import javax.inject.Singleton

private data class ApiJsonError(
    @SerializedName("error") val error: String? = null,
    @SerializedName("message") val message: String? = null,
    @SerializedName("code") val code: String? = null,
    @SerializedName("retry_after_sec") val retryAfterSec: Int? = null,
    @SerializedName("captcha") val captcha: CaptchaPayload? = null,
    @SerializedName("wait_token") val waitToken: String? = null,
)

private data class CaptchaPayload(
    @SerializedName("id") val id: String? = null,
    @SerializedName("question") val question: String? = null,
)

@Singleton
class AuthRepository @Inject constructor(
    private val api: FitnessApi,
    private val tokenManager: TokenManager,
    private val authFlowStore: AuthFlowStore,
    private val biometricLoginStore: BiometricLoginStore,
    private val gson: Gson,
) {

    fun getSberAuthorizeUrl(
        codeChallenge: String,
        redirectUri: String,
        appBridgeUri: String,
    ): Flow<ApiResult<String>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.sberLogin(
                SberLoginRequest(
                    codeChallenge = codeChallenge,
                    redirectUri = redirectUri,
                    appBridgeUri = appBridgeUri,
                )
            )
            if (response.isSuccessful && response.body() != null) {
                val url = response.body()!!.authorizeUrl.trim()
                if (url.isNotEmpty()) {
                    emit(ApiResult.Success(url))
                } else {
                    emit(ApiResult.Error("Сервер не вернул ссылку Сбер ID"))
                }
            } else {
                emit(ApiResult.Error(authErrorMessage(response, "Не удалось начать вход через Сбер ID"), response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }

    fun loginWithSberCode(
        code: String,
        codeVerifier: String,
        redirectUri: String,
        state: String,
        clubId: String? = null,
    ): Flow<ApiResult<User>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.sberCallback(
                SberCallbackRequest(
                    code = code,
                    codeVerifier = codeVerifier,
                    redirectUri = redirectUri,
                    state = state,
                    clubId = clubId?.trim()?.takeIf { it.isNotEmpty() },
                )
            )
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                tokenManager.saveUser(authResponse.user)
                onAuthenticated()
                // Если бэкенд ещё не принял club_id — дотягиваем PUT /profile.
                val pendingClub = clubId?.trim()?.toIntOrNull()
                if (pendingClub != null && pendingClub > 0 && authResponse.user.clubId != pendingClub) {
                    when (val patched = setPreferredClub(pendingClub)) {
                        is ApiResult.Success -> emit(ApiResult.Success(patched.data))
                        else -> emit(ApiResult.Success(authResponse.user))
                    }
                } else {
                    emit(ApiResult.Success(authResponse.user))
                }
            } else {
                emit(ApiResult.Error(authErrorMessage(response, "Не удалось завершить вход через Сбер ID"), response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }
    
    fun login(
        email: String,
        password: String,
        captchaId: String? = null,
        captchaAnswer: String? = null,
    ): Flow<ApiResult<User>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.login(
                LoginRequest(
                    email = email,
                    password = password,
                    captchaId = captchaId,
                    captchaAnswer = captchaAnswer,
                )
            )
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                tokenManager.saveUser(authResponse.user)
                onAuthenticated()
                emit(ApiResult.Success(authResponse.user))
            } else {
                val error = errorFrom(response, "Не удалось войти. Проверьте данные и попробуйте снова.")
                error.waitToken?.let { authFlowStore.saveEmailWaitToken(it) }
                emit(error)
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Не удалось войти. Проверьте интернет и попробуйте снова.")))
        }
    }

    fun loginHint(email: String): Flow<ApiResult<LoginHintResult>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.loginHint(LoginHintRequest(email))
            if (response.isSuccessful && response.body() != null) {
                val body = response.body()!!
                emit(
                    ApiResult.Success(
                        LoginHintResult(
                            message = humanizeLoginHint(body.message, body.code),
                            code = body.code.trim(),
                        ),
                    ),
                )
            } else {
                val auth = parseAuthError(response, "Ошибка входа")
                if (auth.authCode == "password_not_set") {
                    emit(
                        ApiResult.Success(
                            LoginHintResult(passwordNotSetHintMessage(), "password_not_set"),
                        ),
                    )
                } else {
                    emit(errorFrom(response, "Не удалось проверить email."))
                }
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(loginPasswordRequiredMessage()))
        }
    }
    
    fun register(request: RegisterRequest): Flow<ApiResult<User>> = flow {
        emit(ApiResult.Loading)
        try {
            val payload = request.copy(appBridge = BuildConfig.APP_AUTH_BRIDGE_URI)
            val response = if (!payload.otpTicket.isNullOrBlank()) {
                api.registerPhone(payload)
            } else {
                api.register(payload)
            }
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                // До сохранения сессии: иначе автозапрос уведомлений успеет перекрыть экран объяснения.
                NotificationPermissionPrompt.setupHandled = true
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                tokenManager.saveUser(authResponse.user)
                onAuthenticated()
                authFlowStore.clearOtpRegistration()
                val wantedClub = payload.clubId?.trim()?.toIntOrNull()
                val savedClub = authResponse.user.clubId
                if (wantedClub != null && wantedClub > 0 && savedClub != wantedClub) {
                    when (val patched = setPreferredClub(wantedClub)) {
                        is ApiResult.Success -> emit(ApiResult.Success(patched.data))
                        else -> emit(ApiResult.Success(authResponse.user))
                    }
                } else {
                    emit(ApiResult.Success(authResponse.user))
                }
            } else {
                val error = errorFrom(response, "Не удалось зарегистрироваться. Попробуйте ещё раз.")
                error.waitToken?.let { authFlowStore.saveEmailWaitToken(it) }
                emit(error)
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Не удалось зарегистрироваться. Проверьте интернет.")))
        }
    }

    suspend fun claimEmailWait(): ApiResult<User> {
        val waitToken = authFlowStore.peekEmailWaitToken() ?: return ApiResult.Error("Нет ожидания подтверждения")
        return completeEmailAuth { api.emailWait(EmailWaitRequest(waitToken)) }
    }

    suspend fun loginWithEmailTicket(ticket: String): ApiResult<User> {
        return completeEmailAuth { api.emailTicket(EmailTicketRequest(ticket.trim())) }
    }

    suspend fun peekEmailWaitToken(): String? = authFlowStore.peekEmailWaitToken()

    suspend fun peekPendingEmailSetup(): Boolean = authFlowStore.peekPendingEmailSetup()

    suspend fun clearPendingEmailSetup() {
        authFlowStore.clearPendingEmailSetup()
    }

    private suspend fun completeEmailAuth(call: suspend () -> Response<AuthResponse>): ApiResult<User> {
        return try {
            val response = call()
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                NotificationPermissionPrompt.setupHandled = true
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                tokenManager.saveUser(authResponse.user)
                onAuthenticated()
                authFlowStore.clearOtpRegistration()
                authFlowStore.clearEmailWaitToken()
                ApiResult.Success(authResponse.user)
            } else {
                errorFrom(response, "Не удалось войти после подтверждения почты")
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось войти. Проверьте интернет."))
        }
    }

    suspend fun otpChannels(): ApiResult<List<OtpChannelStatus>> {
        return try {
            val response = api.otpChannels()
            val body = response.body()
            if (response.isSuccessful && body != null) {
                ApiResult.Success(body.channels)
            } else {
                ApiResult.Error("Не удалось получить список каналов", response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    suspend fun requestOtp(
        phone: String,
        channel: String,
        captchaId: String? = null,
        captchaAnswer: String? = null,
        smartCaptchaToken: String? = null,
    ): ApiResult<OtpRequestResponse> {
        val first = requestOtpOnce(phone, channel, captchaId, captchaAnswer, smartCaptchaToken)
        if (channel != "auto" && channel.isNotBlank()) {
            return first
        }
        // Старый CRM отклоняет channel=auto — тот же порядок, что autoPriority на сервере.
        if (first is ApiResult.Error && first.authCode == "invalid_channel") {
            for (fallback in listOf("telegram", "whatsapp", "max")) {
                val retry = requestOtpOnce(phone, fallback, captchaId, captchaAnswer, smartCaptchaToken)
                if (retry is ApiResult.Success) {
                    return retry
                }
                if (retry is ApiResult.Error &&
                    retry.authCode !in setOf(
                        "invalid_channel",
                        "channel_unavailable",
                        "channel_failed",
                        "channel_undeliverable",
                    )
                ) {
                    return retry
                }
            }
        }
        return first
    }

    private suspend fun requestOtpOnce(
        phone: String,
        channel: String,
        captchaId: String? = null,
        captchaAnswer: String? = null,
        smartCaptchaToken: String? = null,
    ): ApiResult<OtpRequestResponse> {
        return try {
            val response = api.requestOtp(
                OtpRequestBody(phone, channel, captchaId, captchaAnswer, smartCaptchaToken),
            )
            val body = response.body()
            if (response.isSuccessful && body != null) {
                ApiResult.Success(body)
            } else {
                val parsed = parseAuthError(
                    response,
                    "Не удалось отправить код. Используйте другие варианты входа.",
                )
                ApiResult.Error(
                    otpSendFailureMessage(response.code(), parsed),
                    response.code(),
                    parsed.authCode,
                    parsed.captchaId,
                    parsed.captchaQuestion,
                    parsed.retryAfterSec,
                )
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Нет связи с сервером. Проверьте интернет."))
        }
    }

    suspend fun verifyOtp(phone: String, code: String): ApiResult<OtpVerifyResponse> {
        return try {
            val response = api.verifyOtp(OtpVerifyBody(phone, code))
            val body = response.body()
            if (response.isSuccessful && body != null) {
                if (!body.token.isNullOrBlank() && !body.refreshToken.isNullOrBlank() && body.user != null) {
                    tokenManager.saveTokens(body.token, body.refreshToken)
                    tokenManager.saveUser(body.user)
                    onAuthenticated()
                }
                ApiResult.Success(body)
            } else {
                val error = errorFrom(response, "Неверный код")
                error.waitToken?.let { authFlowStore.saveEmailWaitToken(it) }
                error
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось проверить код. Проверьте интернет."))
        }
    }

    suspend fun checkRegisterEmail(
        email: String,
        otpTicket: String?,
        captchaId: String? = null,
        captchaAnswer: String? = null,
    ): ApiResult<CheckEmailResponse> {
        return try {
            val response = api.checkRegisterEmail(
                CheckEmailRequest(email, otpTicket, captchaId, captchaAnswer),
            )
            val body = response.body()
            if (response.isSuccessful && body != null) {
                if (body.loggedIn) {
                    tokenManager.saveTokens(body.token!!, body.refreshToken!!)
                    tokenManager.saveUser(body.user!!)
                    onAuthenticated()
                }
                ApiResult.Success(body)
            } else {
                val error = errorFrom(response, "Не удалось проверить email")
                error.waitToken?.let { authFlowStore.saveEmailWaitToken(it) }
                error
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось проверить email. Проверьте интернет."))
        }
    }

    suspend fun forgotPassword(
        email: String,
        captchaId: String? = null,
        captchaAnswer: String? = null,
    ): ApiResult<String> {
        return try {
            val response = api.passwordForgot(PasswordForgotRequest(email, captchaId, captchaAnswer))
            val body = response.body()
            if (response.isSuccessful) {
                ApiResult.Success(
                    body?.message?.takeIf { it.isNotBlank() }
                        ?: "Если такой email есть в системе, мы отправили письмо со ссылкой. Проверьте почту, включая папку «Спам».",
                )
            } else {
                errorFrom(response, "Не удалось отправить письмо. Попробуйте позже.")
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось отправить письмо. Проверьте интернет."))
        }
    }

    suspend fun resetPassword(
        email: String,
        code: String,
        password: String,
        captchaId: String? = null,
        captchaAnswer: String? = null,
    ): ApiResult<String> {
        return try {
            val response = api.passwordReset(
                PasswordResetRequest(email, code, password, captchaId, captchaAnswer),
            )
            val body = response.body()
            if (response.isSuccessful) {
                ApiResult.Success(body?.message?.takeIf { it.isNotBlank() } ?: "Пароль обновлён. Войдите с новым паролем.")
            } else {
                errorFrom(response, "Не удалось сменить пароль. Проверьте код из письма.")
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось сменить пароль. Проверьте интернет."))
        }
    }

    suspend fun resendEmailVerification(): ApiResult<EmailResendResponse> {
        return try {
            val response = api.resendEmailVerification()
            val body = response.body()
            if (response.isSuccessful && body != null) {
                ApiResult.Success(body)
            } else {
                ApiResult.Error(authErrorMessage(response, "Не удалось отправить письмо"), response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }
    
    suspend fun logout() {
        // Сначала отзываем сессию на сервере, пока access-токен ещё есть в хранилище.
        try {
            api.logout()
        } catch (_: Exception) {
            // Локальный выход всё равно выполняем: иначе после ошибки сети сессия останется на телефоне.
        }
        // Выход сбрасывает и вход по отпечатку. Иначе после «Выйти» можно снова
        // открыть тот же аккаунт без пароля, и выход перестаёт быть выходом.
        biometricLoginStore.clear()
        tokenManager.clearAll()
        NotificationPermissionPrompt.setupHandled = false
    }

    /**
     * Восстановление сессии по refresh-токену (после успешной биометрии).
     * Сохраняет новые токены и по возможности подтягивает профиль с сервера.
     */
    fun restoreSessionWithRefreshToken(refreshToken: String): Flow<ApiResult<User>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.refreshToken("Bearer ${refreshToken.trim()}")
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                // Чтобы getProfile() передал X-User-Id, сначала кладём пользователя из ответа refresh.
                tokenManager.saveUser(authResponse.user)
                val profileRes = runCatching { api.getProfile() }.getOrNull()
                val user = if (profileRes?.isSuccessful == true && profileRes.body() != null) {
                    profileRes.body()!!
                } else {
                    authResponse.user
                }
                tokenManager.saveUser(user)
                emit(ApiResult.Success(user))
            } else {
                val parsed = parseAuthError(response, "Сессия устарела")
                emit(ApiResult.Error(parsed.message, response.code(), parsed.authCode))
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }

    /** Синхронное восстановление сессии (старт приложения / биометрия). */
    suspend fun restoreSessionOnce(refreshToken: String): ApiResult<User> {
        return try {
            val response = api.refreshToken("Bearer ${refreshToken.trim()}")
            if (response.isSuccessful && response.body() != null) {
                val authResponse = response.body()!!
                tokenManager.saveTokens(authResponse.token, authResponse.refreshToken)
                tokenManager.saveUser(authResponse.user)
                val profileRes = runCatching { api.getProfile() }.getOrNull()
                val user = if (profileRes?.isSuccessful == true && profileRes.body() != null) {
                    profileRes.body()!!
                } else {
                    authResponse.user
                }
                tokenManager.saveUser(user)
                ApiResult.Success(user)
            } else {
                val parsed = parseAuthError(response, "Сессия устарела")
                ApiResult.Error(parsed.message, response.code(), parsed.authCode)
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }
    
    /**
     * Вход по отпечатку. Если сохранённый в биометрии refresh уже не принимается сервером,
     * пробуем refresh текущей сессии с диска: пользователь только что подтвердил личность,
     * и терять биовход из-за разошедшихся токенов незачем.
     */
    suspend fun restoreSessionForBiometric(storedRefreshToken: String): ApiResult<User> {
        val first = restoreSessionOnce(storedRefreshToken)
        if (first !is ApiResult.Error || !first.isSessionRejected()) {
            return first
        }
        val diskRefresh = tokenManager.getRefreshToken()?.trim().orEmpty()
        if (diskRefresh.isEmpty() || diskRefresh == storedRefreshToken.trim()) {
            return first
        }
        val second = restoreSessionOnce(diskRefresh)
        return if (second is ApiResult.Error && second.isSessionRejected()) first else second
    }

    fun isLoggedIn(): Flow<Boolean> = tokenManager.isLoggedIn()

    /**
     * Старт приложения: подтянуть сессию с диска и по возможности обновить access.
     * Ошибка refresh, 401 и офлайн сессию не стирают. Сброс — только «Выйти»
     * или удаление приложения (DataStore живёт в файлах приложения).
     */
    suspend fun hydrateLocalSession() {
        tokenManager.awaitHydrated()
    }

    suspend fun bootstrapSession(): Boolean {
        tokenManager.awaitHydrated()
        val refresh = tokenManager.getRefreshToken()?.trim().orEmpty()
        if (refresh.isNotEmpty()) {
            when (restoreSessionOnce(refresh)) {
                is ApiResult.Success -> return true
                is ApiResult.Error -> return false
                is ApiResult.Loading -> Unit
            }
        }
        if (tokenManager.getAccessToken().isNullOrBlank()) {
            return claimEmailWait() is ApiResult.Success
        }
        return true
    }

    fun hasCompletedRegistration(): Flow<Boolean> = authFlowStore.hasCompletedRegistration
    
    fun getCurrentUser(): Flow<User?> = tokenManager.getUser()

    /** Подтягивает свежий профиль с сервера и обновляет кэш (например, club_name). */
    suspend fun refreshCurrentUser(): User? = refreshCurrentUserResult().getOrNull()

    suspend fun refreshCurrentUserResult(): ApiResult<User> {
        return try {
            val profileRes = api.getProfile()
            val user = profileRes.takeIf { it.isSuccessful }?.body()
            if (user != null) {
                tokenManager.saveUser(user)
                ApiResult.Success(user)
            } else {
                errorFrom(profileRes, "Не удалось загрузить данные")
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Не удалось загрузить данные"))
        }
    }

    /** Обновление профиля (PUT /user/profile). Возвращает актуального пользователя и кэширует его. */
    suspend fun updateProfile(
        name: String,
        email: String,
        phone: String,
        dateOfBirth: String?,
        passportSeries: String? = null,
        passportNumber: String? = null,
        passportIssuedBy: String? = null,
        passportIssueDate: String? = null,
        registrationAddress: String? = null,
    ): ApiResult<User> {
        val current = tokenManager.getUser().first()
            ?: return ApiResult.Error("Профиль не загружен")
        val payload = current.copy(
            name = name.trim(),
            email = email.trim(),
            phone = phone.trim(),
            dateOfBirth = dateOfBirth?.trim()?.takeIf { it.isNotEmpty() },
            passportSeries = passportSeries?.trim()?.takeIf { it.isNotEmpty() } ?: current.passportSeries,
            passportNumber = passportNumber?.trim()?.takeIf { it.isNotEmpty() } ?: current.passportNumber,
            passportIssuedBy = passportIssuedBy?.trim()?.takeIf { it.isNotEmpty() } ?: current.passportIssuedBy,
            passportIssueDate = passportIssueDate?.trim()?.takeIf { it.isNotEmpty() } ?: current.passportIssueDate,
            registrationAddress = registrationAddress?.trim()?.takeIf { it.isNotEmpty() }
                ?: current.registrationAddress,
        )
        return try {
            val response = api.updateProfile(payload)
            if (response.isSuccessful && response.body() != null) {
                val updated = response.body()!!
                tokenManager.saveUser(updated)
                ApiResult.Success(updated)
            } else {
                val parsed = parseAuthError(response, "Не удалось сохранить профиль")
                ApiResult.Error(parsed.message, response.code(), parsed.authCode)
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    /**
     * Сохранить паспорт перед покупкой.
     * Шлём только нужные поля (не весь User) — иначе при активном абонементе
     * сервер видит «смену ФИО» в полном PUT и отвечает profile_locked.
     */
    suspend fun savePassportForPurchase(
        series: String,
        number: String,
        issuedBy: String,
        issueDateIso: String,
        registrationAddress: String,
        dateOfBirthIso: String? = null,
        name: String? = null,
        email: String? = null,
    ): ApiResult<User> {
        val current = refreshCurrentUser()
            ?: tokenManager.getUser().first()
            ?: return ApiResult.Error("Профиль не загружен")

        val nextName = name?.trim()?.takeIf { it.isNotEmpty() } ?: current.name
        val nextEmail = email?.trim()?.takeIf { it.isNotEmpty() } ?: current.email
        val nextDob = (dateOfBirthIso ?: current.dateOfBirth)?.take(10)
        val seriesDigits = series.filter { it.isDigit() }.take(4)
        val numberDigits = number.filter { it.isDigit() }.take(6)
        val issueIso = issueDateIso.take(10)
        val addr = registrationAddress.trim()

        val sameAsStored =
            nextName.trim() == current.name.trim() &&
                nextEmail.trim().equals(current.email.trim(), ignoreCase = true) &&
                (nextDob ?: "") == (current.dateOfBirth?.take(10) ?: "") &&
                seriesDigits == current.passportSeries.orEmpty().filter { it.isDigit() } &&
                numberDigits == current.passportNumber.orEmpty().filter { it.isDigit() } &&
                issuedBy.trim() == current.passportIssuedBy.orEmpty().trim() &&
                issueIso == (current.passportIssueDate?.take(10) ?: "") &&
                addr == current.registrationAddress.orEmpty().trim()

        if (sameAsStored) {
            return ApiResult.Success(current)
        }

        // При lock не трогаем ФИО/ДР — только паспорт/адрес/email (полный User PUT ломался на «смене имени»).
        val locked = current.profileLocked
        val body = ProfilePatchRequest(
            name = nextName.takeIf { !locked && it.trim() != current.name.trim() },
            email = nextEmail.takeIf { !it.equals(current.email.trim(), ignoreCase = true) },
            dateOfBirth = nextDob.takeIf {
                !locked && !it.isNullOrBlank() && it != current.dateOfBirth?.take(10)
            },
            passportSeries = seriesDigits.takeIf { it.length == 4 },
            passportNumber = numberDigits.takeIf { it.length == 6 },
            passportIssuedBy = issuedBy.trim().takeIf { it.isNotEmpty() },
            passportIssueDate = issueIso.takeIf { it.length == 10 },
            registrationAddress = addr.takeIf { it.isNotEmpty() },
        )

        return try {
            val response = api.patchProfile(body)
            if (response.isSuccessful && response.body() != null) {
                val updated = response.body()!!
                tokenManager.saveUser(updated)
                ApiResult.Success(updated)
            } else {
                val parsed = parseAuthError(response, "Не удалось сохранить профиль")
                // Покупку не стопорим: паспорт мог не сохраниться, но «Продолжить» должен работать.
                if (parsed.authCode in setOf("profile_locked", "passport_locked") &&
                    current.isPassportCompleteForPurchase()
                ) {
                    ApiResult.Success(current)
                } else {
                    ApiResult.Error(parsed.message, response.code(), parsed.authCode)
                }
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    /** Привязать зал клиента (выбор при регистрации / смене клуба). */
    suspend fun setPreferredClub(clubId: Int): ApiResult<User> {
        if (clubId <= 0) {
            return ApiResult.Error("Некорректный клуб")
        }
        // Только club_id: полный User тащит паспорт → 403 passport_locked после Сбер ID.
        return try {
            val response = api.patchProfile(ProfilePatchRequest(clubId = clubId))
            if (response.isSuccessful && response.body() != null) {
                val updated = response.body()!!
                tokenManager.saveUser(updated)
                ApiResult.Success(updated)
            } else {
                ApiResult.Error(authErrorMessage(response, "Не удалось сохранить клуб"), response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }
    
    suspend fun getAccessToken(): String? = tokenManager.getAccessToken()

    fun changePassword(
        currentPassword: String,
        newPassword: String,
    ): Flow<ApiResult<Unit>> = flow {
        emit(ApiResult.Loading)
        try {
            val response = api.changePassword(
                ChangePasswordRequest(
                    currentPassword = currentPassword,
                    newPassword = newPassword,
                )
            )
            if (response.isSuccessful) {
                emit(ApiResult.Success(Unit))
            } else {
                emit(ApiResult.Error(authErrorMessage(response, "Не удалось сменить пароль"), response.code()))
            }
        } catch (e: Exception) {
            emit(ApiResult.Error(e.userMessage("Неизвестная ошибка")))
        }
    }

    private data class ParsedAuthError(
        val message: String,
        val authCode: String?,
        val captchaId: String? = null,
        val captchaQuestion: String? = null,
        val retryAfterSec: Int? = null,
        val waitToken: String? = null,
    )

    private fun errorFrom(response: Response<*>, fallback: String): ApiResult.Error {
        val parsed = parseAuthError(response, fallback)
        val message = if (response.code() == 409 &&
            (parsed.authCode == null || parsed.message == fallback)
        ) {
            "Такой телефон или email уже используются. Войдите в аккаунт или восстановите пароль."
        } else {
            parsed.message
        }
        return ApiResult.Error(
            message,
            response.code(),
            parsed.authCode,
            parsed.captchaId,
            parsed.captchaQuestion,
            parsed.retryAfterSec,
            parsed.waitToken,
        )
    }

    private fun parseApiJsonError(response: Response<*>): ApiJsonError? {
        val raw = runCatching { response.errorBody()?.string() }.getOrNull().orEmpty()
        return runCatching { gson.fromJson(raw, ApiJsonError::class.java) }.getOrNull()
    }

    private fun parseAuthError(response: Response<*>, fallback: String): ParsedAuthError {
        val raw = runCatching { response.errorBody()?.string() }.getOrNull().orEmpty()
        val parsed = runCatching { gson.fromJson(raw, ApiJsonError::class.java) }.getOrNull()
        val server = parsed?.error?.takeIf { it.isNotBlank() }
            ?: parsed?.message?.takeIf { it.isNotBlank() }
            ?: jsonStringField(raw, "error")
            ?: jsonStringField(raw, "message")
        val trimmed = raw.trim()
        val plain = trimmed.takeIf {
            it.isNotEmpty() && !it.startsWith("{") && !it.startsWith("[") && !it.startsWith("<")
        }
        val base = server ?: plain ?: fallback
        val authCode = parsed?.code?.trim()?.takeIf { it.isNotEmpty() }
            ?: jsonStringField(raw, "code")
        val human = humanizeKnownAuthMessages(base, authCode)
        return ParsedAuthError(
            message = clientFacingMessage(human, response.code(), fallback),
            authCode = authCode,
            captchaId = parsed?.captcha?.id?.trim()?.takeIf { it.isNotEmpty() },
            captchaQuestion = parsed?.captcha?.question?.trim()?.takeIf { it.isNotEmpty() },
            retryAfterSec = parsed?.retryAfterSec?.takeIf { it > 0 },
            waitToken = parsed?.waitToken?.trim()?.takeIf { it.isNotEmpty() }
                ?: jsonStringField(raw, "wait_token"),
        )
    }

    private fun jsonStringField(raw: String, field: String): String? {
        val match = Regex(""""$field"\s*:\s*"((?:\\.|[^"\\])*)"""").find(raw) ?: return null
        return match.groupValues[1]
            .replace("\\\"", "\"")
            .replace("\\n", "\n")
            .trim()
            .takeIf { it.isNotEmpty() }
    }

    private fun authErrorMessage(response: Response<*>, fallback: String): String =
        parseAuthError(response, fallback).message

    private fun otpSendFailureMessage(http: Int, parsed: ParsedAuthError): String {
        val sendFailed = "Не удалось отправить код. Используйте другие варианты входа."
        val fromCode = when (parsed.authCode?.trim()) {
            "channel_unavailable",
            "channel_undeliverable",
            "channel_failed",
            "invalid_channel",
            "server_error" -> sendFailed
            "otp_rate_limited" -> "Слишком много запросов кода. Подождите час."
            "otp_too_soon" -> "Повторная отправка будет доступна через несколько секунд"
            "invalid_phone" -> "Укажите номер телефона полностью"
            "captcha_required" -> parsed.message.ifBlank { "Подтвердите, что вы не робот — ответьте на простой пример." }
            "smart_captcha_required" ->
                parsed.message.ifBlank { "Пройдите проверку «я не робот», затем запросите код снова." }
            "smart_captcha_failed" ->
                parsed.message.ifBlank { "Проверка капчи не пройдена. Попробуйте ещё раз." }
            "rate_limited" -> "Слишком много попыток. Подождите несколько минут и попробуйте снова."
            else -> null
        }
        if (fromCode != null) return fromCode
        // 5xx / пустой JSON без кода — не «сервис недоступен», а понятный текст про код.
        if (http >= 500 || parsed.message.isBlank() ||
            parsed.message.contains("временно недоступен", ignoreCase = true)
        ) {
            return sendFailed
        }
        return clientFacingMessage(parsed.message, http, sendFailed)
    }

    private fun humanizeKnownAuthMessages(text: String, code: String?): String {
        when (code?.trim()) {
            "email_taken", "phone_taken", "contact_taken" ->
                return "Такой телефон или email уже используются. Войдите в аккаунт или восстановите пароль."
            "password_not_set" -> return passwordNotSetHintMessage()
            "passport_locked", "profile_locked" ->
                return "На ваши данные приобретён активный абонемент. Если данные изменились, свяжитесь со службой поддержки."
            "channel_unavailable",
            "channel_undeliverable",
            "channel_failed",
            "invalid_channel" ->
                return "Не удалось отправить код. Используйте другие варианты входа."
            "captcha_required" ->
                return text.ifBlank { "Подтвердите, что вы не робот — ответьте на простой пример." }
            "rate_limited" ->
                return "Слишком много попыток. Подождите несколько минут и попробуйте снова."
            "user_blocked" ->
                return "Аккаунт заблокирован. Обратитесь в клуб."
        }
        return when (text.trim()) {
        "Укажите email и password", "Введите пароль" -> loginPasswordRequiredMessage()
        "Для этого аккаунта вход по паролю не настроен",
        "Аккаунт найден. Вы регистрировались через Сбер ID — пароль не задан. Войдите через Сбер ID, затем в приложении: Профиль → Изменить пароль." ->
            passwordNotSetHintMessage()
        "Этот email уже привязан к аккаунту Сбер ID. Войдите через Сбер ID и задайте пароль в Профиле → Изменить пароль." ->
            passwordNotSetHintMessage()
        "Аккаунт с этим email уже есть. Войдите с помощью SMS или восстановите пароль." ->
            passwordNotSetHintMessage()
        "Такой телефон или email уже используются. Пожалуйста, используйте «Вход». Если не помните пароль — войдите с помощью SMS или восстановите пароль." ->
            "Такой телефон или email уже используются. Войдите в аккаунт или восстановите пароль."
        "Пароль должен быть не менее 6 символов" -> "Пароль должен быть не менее 6 символов"
        "Некорректный email" -> "Некорректный email"
        "User with this email already exists",
        "Пользователь с таким email уже существует",
        "Пользователь с таким email уже зарегистрирован" ->
            "Этот email уже зарегистрирован. Войдите в аккаунт или укажите другой адрес."
        "Email is required", "Укажите email" -> "Укажите email"
        "Неверный текущий пароль" -> "Неверный текущий пароль"
        "Новый пароль должен отличаться от текущего" -> "Новый пароль должен отличаться от текущего"
        "User not found",
        "Неверный email или пароль" ->
            "Неверный логин или пароль"
        "Access denied" -> "Аккаунт заблокирован. Обратитесь в клуб."
        "Unauthorized" -> "Нужно войти в аккаунт ещё раз"
        else -> {
            if (text.contains("Method Not Allowed", ignoreCase = true)) {
                "Ошибка соединения с сервером. Обновите приложение или проверьте интернет."
            } else {
                text
            }
        }
        }
    }

    private fun humanizeLoginHint(message: String, code: String): String = when (code.trim()) {
        "password_not_set" -> passwordNotSetHintMessage()
        "password_required", "missing_password" -> loginPasswordRequiredMessage()
        "email_unknown" -> message.ifBlank {
            "Введите пароль. Если аккаунта ещё нет — пройдите регистрацию."
        }
        else -> message.ifBlank { loginPasswordRequiredMessage() }
    }

    private suspend fun onAuthenticated() {
        authFlowStore.markRegistrationCompleted()
        authFlowStore.clearPendingSberVerifier()
        val user = tokenManager.getUser().first()
        if (user != null) {
            biometricLoginStore.onAuthenticated(user.id)
        }
    }
}

/** Сервер явно отверг сессию (в отличие от офлайна, таймаута или 5xx). */
fun ApiResult.Error.isSessionRejected(): Boolean =
    code == 401 || code == 403 ||
        authCode == "invalid_refresh" ||
        authCode == "token_expired" ||
        authCode == "invalid_token" ||
        authCode == "user_blocked"

internal fun passwordNotSetHintMessage(): String =
    "Аккаунт с этим email уже есть.\n\n" +
        "Восстановите пароль или войдите другим способом."

internal fun loginPasswordRequiredMessage(): String = "Введите пароль"
