package com.fitnessclub.app.data.api

import com.fitnessclub.app.data.model.*
import okhttp3.MultipartBody
import retrofit2.Response
import retrofit2.http.*

interface FitnessApi {
    
    // Auth
    @POST("auth/login")
    suspend fun login(@Body request: LoginRequest): Response<AuthResponse>

    @POST("auth/login-hint")
    suspend fun loginHint(@Body request: LoginHintRequest): Response<LoginHintResponse>
    
    @POST("auth/register")
    suspend fun register(@Body request: RegisterRequest): Response<AuthResponse>

    @POST("auth/register/phone")
    suspend fun registerPhone(@Body request: RegisterRequest): Response<AuthResponse>

    @POST("auth/email-wait")
    suspend fun emailWait(@Body request: EmailWaitRequest): Response<AuthResponse>

    @POST("auth/email-ticket")
    suspend fun emailTicket(@Body request: EmailTicketRequest): Response<AuthResponse>

    @POST("auth/register/check-email")
    suspend fun checkRegisterEmail(@Body request: CheckEmailRequest): Response<CheckEmailResponse>

    @GET("auth/otp/channels")
    suspend fun otpChannels(): Response<OtpChannelsResponse>

    @POST("auth/otp/request")
    suspend fun requestOtp(@Body request: OtpRequestBody): Response<OtpRequestResponse>

    @POST("auth/otp/verify")
    suspend fun verifyOtp(@Body request: OtpVerifyBody): Response<OtpVerifyResponse>

    @POST("user/email/resend")
    suspend fun resendEmailVerification(): Response<EmailResendResponse>
    
    @POST("auth/refresh")
    suspend fun refreshToken(@Header("Authorization") refreshToken: String): Response<AuthResponse>
    
    @POST("auth/logout")
    suspend fun logout(): Response<Unit>

    @POST("auth/password/forgot")
    suspend fun passwordForgot(@Body request: PasswordForgotRequest): Response<PasswordResetResponse>

    @POST("auth/password/reset")
    suspend fun passwordReset(@Body request: PasswordResetRequest): Response<PasswordResetResponse>

    @POST("auth/sber/login")
    suspend fun sberLogin(@Body request: SberLoginRequest): Response<SberLoginUrlResponse>

    @POST("auth/sber/callback")
    suspend fun sberCallback(@Body request: SberCallbackRequest): Response<AuthResponse>
    
    // User
    @GET("user/profile")
    suspend fun getProfile(): Response<User>
    
    @PUT("user/profile")
    suspend fun updateProfile(@Body user: User): Response<User>

    /** Частичное обновление профиля (например, только club_id) — без паспортных полей. */
    @PUT("user/profile")
    suspend fun patchProfile(@Body body: ProfilePatchRequest): Response<User>
    
    @GET("user/stats")
    suspend fun getUserStats(): Response<UserStats>

    @GET("user/access-status")
    suspend fun getAccessStatus(): Response<AccessStatus>

    @GET("user/notification-settings")
    suspend fun getNotificationSettings(): Response<NotificationSettings>

    @PUT("user/notification-settings")
    suspend fun updateNotificationSettings(@Body settings: NotificationSettings): Response<NotificationSettings>

    @POST("user/change-password")
    suspend fun changePassword(@Body request: ChangePasswordRequest): Response<Unit>

    @GET("user/purchases")
    suspend fun getPurchases(): Response<List<PurchaseItem>>
    
    // Schedule & Trainings
    @GET("trainings")
    suspend fun getTrainings(
        @Query("date") date: String? = null,
        @Query("type") type: String? = null
    ): Response<List<Training>>
    
    @GET("trainings/{id}")
    suspend fun getTrainingDetails(@Path("id") id: String): Response<Training>
    
    // Bookings
    @GET("bookings")
    suspend fun getMyBookings(
        @Query("upcoming") upcoming: Boolean? = null,
    ): Response<List<Booking>>
    
    @POST("trainings/{id}/book")
    suspend fun bookTraining(@Path("id") trainingId: String): Response<Booking>
    
    @DELETE("bookings/{id}")
    suspend fun cancelBooking(@Path("id") bookingId: String): Response<Unit>
    
    @POST("trainings/{id}/waiting-list")
    suspend fun joinWaitingList(@Path("id") trainingId: String): Response<Booking>
    
    // Subscriptions
    @GET("subscriptions")
    suspend fun getMySubscriptions(): Response<List<Subscription>>
    
    @GET("subscriptions/plans")
    suspend fun getSubscriptionPlans(): Response<List<SubscriptionPlan>>
    
    @POST("subscriptions/purchase")
    suspend fun purchaseSubscription(@Body request: PurchaseSubscriptionRequest): Response<Subscription>

    @POST("payments/promo/validate")
    suspend fun validatePromoCode(@Body request: PromoCodeRequest): Response<PromoValidationResponse>

    @POST("payments/subscription/quote")
    suspend fun quoteSubscriptionPayment(@Body request: PurchaseSubscriptionRequest): Response<SubscriptionPaymentQuoteResponse>

    @POST("payments/subscription/init")
    suspend fun initSubscriptionPayment(@Body request: PurchaseSubscriptionRequest): Response<SubscriptionPaymentInitResponse>

    @GET("payments/{id}/status")
    suspend fun getPaymentStatus(@Path("id") paymentId: Int): Response<SubscriptionPaymentInitResponse>

    @POST("payments/{id}/yookassa/token")
    suspend fun submitYooKassaToken(
        @Path("id") paymentId: Int,
        @Body request: YooKassaTokenRequest,
    ): Response<SubscriptionPaymentInitResponse>
    
    @POST("subscriptions/{id}/freeze")
    suspend fun freezeSubscription(
        @Path("id") subscriptionId: String,
        @Query("days") days: Int
    ): Response<Subscription>
    
    @POST("subscriptions/{id}/unfreeze")
    suspend fun unfreezeSubscription(@Path("id") subscriptionId: String): Response<Subscription>

    @POST("subscriptions/{id}/cancel")
    suspend fun cancelSubscription(@Path("id") subscriptionId: String): Response<Subscription>
    
    // Trainers
    @GET("trainers")
    suspend fun getTrainers(): Response<List<Trainer>>
    
    @GET("trainers/{id}")
    suspend fun getTrainerDetails(@Path("id") id: String): Response<Trainer>
    
    // Push tokens
    @POST("user/push-token")
    suspend fun registerPushToken(@Body token: PushTokenRequest): Response<Unit>

    @DELETE("user/push-token")
    suspend fun unregisterPushToken(): Response<Unit>
    
    // Products (Shop)
    @GET("products")
    suspend fun getProducts(): Response<List<Product>>
    
    @POST("products/{id}/purchase")
    suspend fun purchaseProduct(
        @Path("id") productId: String,
        @Body request: PurchaseProductRequest? = null
    ): Response<PurchaseProductResponse>
    
    // Club info
    @GET("club/info")
    suspend fun getClubInfo(
        @Query("club_id") clubId: String? = null,
        @Query("app_version_code") appVersionCode: Int? = null,
        @Query("application_id") applicationId: String? = null,
    ): Response<ClubInfo>

    @GET("club/promotions")
    suspend fun getClubPromotions(): Response<List<ClubPromotion>>

    // Clubs (network)
    @GET("clubs")
    suspend fun getClubs(): Response<List<ClubItem>>

    @GET("clubs/{id}")
    suspend fun getClubDetails(@Path("id") id: String): Response<ClubInfo>
    
    // Notifications
    @GET("notifications")
    suspend fun getNotifications(): Response<List<ApiNotification>>

    @GET("notifications/unread-count")
    suspend fun getUnreadNotificationsCount(): Response<UnreadNotificationsCount>
    
    @POST("notifications/{id}/read")
    suspend fun markNotificationRead(@Path("id") id: String): Response<Unit>
    
    @POST("notifications/read-all")
    suspend fun markAllNotificationsRead(): Response<Unit>
    
    // Feedback
    @POST("feedback")
    suspend fun submitFeedback(@Body request: FeedbackRequest): Response<FeedbackResponse>

    /** Обращение в поддержку клуба (попадает в CRM). */
    @GET("support/tickets")
    suspend fun getSupportTickets(): Response<SupportTicketListResponse>

    @POST("support/tickets")
    suspend fun createSupportTicket(@Body request: SupportTicketRequest): Response<SupportTicketCreateResponse>
    
    // Guest passes
    @GET("guest-passes")
    suspend fun getGuestPasses(): Response<List<GuestPass>>
    
    @POST("guest-passes")
    suspend fun createGuestPass(@Body request: CreateGuestPassRequest): Response<GuestPass>
    
    @GET("club/occupancy")
    suspend fun getClubOccupancy(
        @Query("club_id") clubId: String? = null,
    ): Response<GymOccupancy>
    
    // Lockers
    @GET("lockers")
    suspend fun getLockers(): Response<List<Locker>>
    
    @GET("lockers/my-booking")
    suspend fun getMyLockerBooking(): Response<LockerBooking?>
    
    @POST("lockers/{id}/book")
    suspend fun bookLocker(@Path("id") lockerId: String): Response<LockerBooking>
    
    @POST("lockers/release")
    suspend fun releaseLocker(): Response<Unit>

    // Documents
    @GET("documents")
    suspend fun getDocuments(): Response<List<ApiDocument>>

    @Multipart
    @POST("documents")
    suspend fun uploadDocument(
        @Part file: MultipartBody.Part,
        @Part("name") name: okhttp3.RequestBody,
        @Part("category") category: okhttp3.RequestBody?
    ): Response<ApiDocument>

    @Streaming
    @GET("documents/{id}/download")
    suspend fun downloadDocument(@Path("id") id: String): Response<okhttp3.ResponseBody>

    // Legal (правовая информация для приложения)
    @GET("legal/{slug}")
    suspend fun getLegalDocument(@Path("slug") slug: String): Response<LegalDocumentResponse>
}

data class PurchaseSubscriptionRequest(
    @com.google.gson.annotations.SerializedName("plan_id")
    val planId: String,
    @com.google.gson.annotations.SerializedName("promo_code")
    val promoCode: String? = null,
    /** Зал, к которому привяжется абонемент после оплаты. */
    @com.google.gson.annotations.SerializedName("club_id")
    val clubId: Int? = null,
)

data class PromoCodeRequest(
    @com.google.gson.annotations.SerializedName("promo_code")
    val promoCode: String,
)

data class PromoValidationResponse(
    @com.google.gson.annotations.SerializedName("promo_valid")
    val promoValid: Boolean = false,
    @com.google.gson.annotations.SerializedName("promo_code")
    val promoCode: String? = null,
    @com.google.gson.annotations.SerializedName("promo_error")
    val promoError: String? = null,
    @com.google.gson.annotations.SerializedName("discount_percent")
    val discountPercent: Double? = null,
    @com.google.gson.annotations.SerializedName("discount_amount")
    val discountAmount: Double? = null,
)

data class SubscriptionPaymentQuoteResponse(
    @com.google.gson.annotations.SerializedName("plan_id")
    val planId: String? = null,
    @com.google.gson.annotations.SerializedName("original_price")
    val originalPrice: Double = 0.0,
    @com.google.gson.annotations.SerializedName("final_price")
    val finalPrice: Double = 0.0,
    @com.google.gson.annotations.SerializedName("discount_amount")
    val discountAmount: Double = 0.0,
    @com.google.gson.annotations.SerializedName("promo_valid")
    val promoValid: Boolean = false,
    @com.google.gson.annotations.SerializedName("promo_error")
    val promoError: String? = null,
)

data class SubscriptionPaymentInitResponse(
    @com.google.gson.annotations.SerializedName("payment_id")
    val paymentId: Int = 0,
    @com.google.gson.annotations.SerializedName("status")
    val status: String = "pending",
    @com.google.gson.annotations.SerializedName("payment_url")
    val paymentUrl: String? = null,
    @com.google.gson.annotations.SerializedName("provider")
    val provider: String = "alfa",
    @com.google.gson.annotations.SerializedName("confirmation_url")
    val confirmationUrl: String? = null,
    @com.google.gson.annotations.SerializedName("payment_method_type")
    val paymentMethodType: String? = null,
    @com.google.gson.annotations.SerializedName("plan_name")
    val planName: String? = null,
    @com.google.gson.annotations.SerializedName("amount")
    val amount: Double = 0.0,
    @com.google.gson.annotations.SerializedName("final_price")
    val finalPrice: Double = 0.0,
    @com.google.gson.annotations.SerializedName("discount_amount")
    val discountAmount: Double = 0.0,
    @com.google.gson.annotations.SerializedName("original_price")
    val originalPrice: Double = 0.0,
    @com.google.gson.annotations.SerializedName("expires_at")
    val expiresAt: String? = null,
    @com.google.gson.annotations.SerializedName("failure_reason")
    val failureReason: String? = null,
    @com.google.gson.annotations.SerializedName("subscription")
    val subscription: PaymentSubscriptionSummary? = null,
)

data class YooKassaTokenRequest(
    @com.google.gson.annotations.SerializedName("payment_token")
    val paymentToken: String,
)

data class PaymentSubscriptionSummary(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    @com.google.gson.annotations.SerializedName("status")
    val status: String,
)

data class PurchaseItem(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("product_name")
    val productName: String,
    @com.google.gson.annotations.SerializedName("quantity")
    val quantity: Int,
    @com.google.gson.annotations.SerializedName("price")
    val price: Double,
    @com.google.gson.annotations.SerializedName("total")
    val total: Double,
    @com.google.gson.annotations.SerializedName("payment_method")
    val paymentMethod: String,
    @com.google.gson.annotations.SerializedName("created_at")
    val createdAt: String,
    @com.google.gson.annotations.SerializedName("club_name")
    val clubName: String? = null
)

data class VisitSessionDto(
    @com.google.gson.annotations.SerializedName("entry_at")
    val entryAt: String? = null,
    @com.google.gson.annotations.SerializedName("exit_at")
    val exitAt: String? = null,
)

data class UserStats(
    @com.google.gson.annotations.SerializedName("total_visits")
    val totalVisits: Int = 0,
    @com.google.gson.annotations.SerializedName("streak_days")
    val streakDays: Int = 0,
    /** ISO-8601 с таймзоной клуба, например 2026-10-28T18:40:00+10:00 */
    @com.google.gson.annotations.SerializedName("last_visit_at")
    val lastVisitAt: String? = null,
    /** Успешные входы ISO-8601, от новых к старым. Gson без поля → null. */
    @com.google.gson.annotations.SerializedName("recent_visits")
    val recentVisits: List<String>? = null,
    /** Пары вход/выход. Gson без поля → null. */
    @com.google.gson.annotations.SerializedName("recent_visit_sessions")
    val recentVisitSessions: List<VisitSessionDto>? = null,
    /** Календарные дни посещений Y-m-d, от новых к старым. Gson без поля → null. */
    @com.google.gson.annotations.SerializedName("recent_visit_dates")
    val recentVisitDates: List<String>? = null,
    @com.google.gson.annotations.SerializedName("achievements")
    val achievements: List<Achievement>? = null,
) {
    val visits: List<String> get() = recentVisits.orEmpty()
    val visitDates: List<String> get() = recentVisitDates.orEmpty()
    val unlockedAchievements: List<Achievement> get() = achievements.orEmpty()
}

data class AccessStatus(
    @com.google.gson.annotations.SerializedName("is_inside")
    val isInside: Boolean = false,
    @com.google.gson.annotations.SerializedName("club_id")
    val clubId: Int? = null,
    @com.google.gson.annotations.SerializedName("last_entry_at")
    val lastEntryAt: String? = null,
    @com.google.gson.annotations.SerializedName("last_exit_at")
    val lastExitAt: String? = null,
)

data class Achievement(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    @com.google.gson.annotations.SerializedName("description")
    val description: String,
    @com.google.gson.annotations.SerializedName("unlocked")
    val unlocked: Boolean
)

data class PushTokenRequest(
    val token: String,
    val platform: String = "android"
)

data class Product(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    @com.google.gson.annotations.SerializedName("description")
    val description: String? = null,
    @com.google.gson.annotations.SerializedName("price")
    val price: Double,
    @com.google.gson.annotations.SerializedName("category")
    val category: String = "service"
)

data class PurchaseProductRequest(
    val quantity: Int = 1,
    @com.google.gson.annotations.SerializedName("payment_method")
    val paymentMethod: String = "card"
)

data class PurchaseProductResponse(
    val success: Boolean = true,
    @com.google.gson.annotations.SerializedName("sale_id")
    val saleId: Int = 0,
    val product: String = "",
    val quantity: Int = 1,
    val total: Double = 0.0
)

data class Locker(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("number")
    val number: String,
    @com.google.gson.annotations.SerializedName("status")
    val status: String
)

data class LockerBooking(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("locker")
    val locker: Locker,
    @com.google.gson.annotations.SerializedName("started_at")
    val startedAt: String,
    @com.google.gson.annotations.SerializedName("ends_at")
    val endsAt: String,
    @com.google.gson.annotations.SerializedName("qr_token")
    val qrToken: String,
    @com.google.gson.annotations.SerializedName("qr_code_data")
    val qrCodeData: String
)

data class GuestPass(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("guest_name")
    val guestName: String?,
    @com.google.gson.annotations.SerializedName("status")
    val status: String,
    @com.google.gson.annotations.SerializedName("created_at")
    val createdAt: String,
    @com.google.gson.annotations.SerializedName("used_at")
    val usedAt: String?,
    @com.google.gson.annotations.SerializedName("qr_code_data")
    val qrCodeData: String
)

data class CreateGuestPassRequest(
    @com.google.gson.annotations.SerializedName("guest_name")
    val guestName: String? = null
)

data class FeedbackRequest(
    val rating: Int,
    val comment: String = "",
    val type: String = "general",
    @com.google.gson.annotations.SerializedName("reference_id")
    val referenceId: String? = null
)

data class FeedbackResponse(
    val success: Boolean = true,
    val id: String = ""
)

data class SupportTicketRequest(
    val subject: String,
    val message: String,
    val category: String,
    @com.google.gson.annotations.SerializedName("contact_email")
    val contactEmail: String? = null,
)

data class SupportTicketCreateResponse(
    val success: Boolean = true,
    @com.google.gson.annotations.SerializedName("id")
    val id: String? = null,
)

data class SupportTicketListResponse(
    val tickets: List<SupportTicketItem> = emptyList(),
)

data class SupportTicketItem(
    val id: String,
    val subject: String,
    val message: String,
    val category: String,
    val status: String,
    @com.google.gson.annotations.SerializedName("created_at")
    val createdAt: String,
)

data class ApiNotification(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("type")
    val type: String,
    @com.google.gson.annotations.SerializedName("title")
    val title: String,
    @com.google.gson.annotations.SerializedName("message")
    val message: String,
    @com.google.gson.annotations.SerializedName("created_at")
    val createdAt: String,
    @com.google.gson.annotations.SerializedName("is_read")
    val isRead: Boolean,
    @com.google.gson.annotations.SerializedName("reference_id")
    val referenceId: String? = null
)

data class UnreadNotificationsCount(
    @com.google.gson.annotations.SerializedName("unread_count")
    val unreadCount: Int = 0,
)

data class GymOccupancy(
    @com.google.gson.annotations.SerializedName("current")
    val current: Int,
    @com.google.gson.annotations.SerializedName("max_capacity")
    val maxCapacity: Int,
    @com.google.gson.annotations.SerializedName("percentage")
    val percentage: Int,
    @com.google.gson.annotations.SerializedName("status")
    val status: String,
    /** Зал, по которому посчитано. null — сервер не смог определить зал клиента. */
    @com.google.gson.annotations.SerializedName("club_id")
    val clubId: Int? = null,
    @com.google.gson.annotations.SerializedName("club_name")
    val clubName: String? = null
)

data class ApiDocument(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    @com.google.gson.annotations.SerializedName("category")
    val category: String? = null,
    @com.google.gson.annotations.SerializedName("created_at")
    val createdAt: String,
    @com.google.gson.annotations.SerializedName("is_mine")
    val isMine: Boolean = false
)

data class ClubItem(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    @com.google.gson.annotations.SerializedName("address")
    val address: String,
    @com.google.gson.annotations.SerializedName("phone")
    val phone: String? = null,
    @com.google.gson.annotations.SerializedName("email")
    val email: String? = null,
    @com.google.gson.annotations.SerializedName("working_hours")
    val workingHours: String? = null,
    @com.google.gson.annotations.SerializedName("latitude")
    val latitude: Double = 0.0,
    @com.google.gson.annotations.SerializedName("longitude")
    val longitude: Double = 0.0,
    @com.google.gson.annotations.SerializedName("amenities")
    val amenities: List<String> = emptyList(),
    @com.google.gson.annotations.SerializedName("max_capacity")
    val maxCapacity: Int? = null,
    /** Фото зала из CRM (карточка зала при регистрации). */
    @com.google.gson.annotations.SerializedName("image_url")
    val imageUrl: String? = null
)

data class AppUpdateInfo(
    @com.google.gson.annotations.SerializedName("android_min_version_code")
    val androidMinVersionCode: Int = 0,
    @com.google.gson.annotations.SerializedName("force")
    val force: Boolean = false,
    @com.google.gson.annotations.SerializedName("message")
    val message: String? = null,
)

data class ClubInfo(
    @com.google.gson.annotations.SerializedName("id")
    val id: String? = null,
    @com.google.gson.annotations.SerializedName("promo_title")
    val promoTitle: String? = null,
    @com.google.gson.annotations.SerializedName("promo_subtitle")
    val promoSubtitle: String? = null,
    /** Название зала/площадки (может быть длинным). */
    @com.google.gson.annotations.SerializedName("name")
    val name: String,
    /** Бренд сети для шапки («Доброзал»). */
    @com.google.gson.annotations.SerializedName("brand_name")
    val brandName: String? = null,
    @com.google.gson.annotations.SerializedName("address")
    val address: String,
    @com.google.gson.annotations.SerializedName("phone")
    val phone: String,
    @com.google.gson.annotations.SerializedName("email")
    val email: String,
    @com.google.gson.annotations.SerializedName("working_hours")
    val workingHours: String,
    @com.google.gson.annotations.SerializedName("amenities")
    val amenities: List<String> = emptyList(),
    @com.google.gson.annotations.SerializedName("latitude")
    val latitude: Double = 0.0,
    @com.google.gson.annotations.SerializedName("longitude")
    val longitude: Double = 0.0,
    @com.google.gson.annotations.SerializedName("offer_url")
    val offerUrl: String? = null,
    @com.google.gson.annotations.SerializedName("privacy_url")
    val privacyUrl: String? = null,
    @com.google.gson.annotations.SerializedName("visiting_rules_url")
    val visitingRulesUrl: String? = null,
    @com.google.gson.annotations.SerializedName("safety_rules_url")
    val safetyRulesUrl: String? = null,
    @com.google.gson.annotations.SerializedName("shop_config")
    val shopConfig: com.fitnessclub.app.data.model.ClubShopConfig? = null,
    @com.google.gson.annotations.SerializedName("app_update")
    val appUpdate: AppUpdateInfo? = null,
    @com.google.gson.annotations.SerializedName("network")
    val network: com.fitnessclub.app.data.model.ClubNetworkInfo? = null,
    @com.google.gson.annotations.SerializedName("welcome_banner_url")
    val welcomeBannerUrl: String? = null,
    @com.google.gson.annotations.SerializedName("welcome_legal_text")
    val welcomeLegalText: String? = null,
)

data class PromoLinkButton(
    @com.google.gson.annotations.SerializedName("text")
    val text: String = "",
    @com.google.gson.annotations.SerializedName("url")
    val url: String = "",
)

data class ClubPromotion(
    @com.google.gson.annotations.SerializedName("id")
    val id: String,
    @com.google.gson.annotations.SerializedName("title")
    val title: String,
    @com.google.gson.annotations.SerializedName("subtitle")
    val subtitle: String? = null,
    @com.google.gson.annotations.SerializedName("image_url")
    val imageUrl: String? = null,
    @com.google.gson.annotations.SerializedName("button_text")
    val buttonText: String = "Подробнее",
    @com.google.gson.annotations.SerializedName("action_type")
    val actionType: String = "shop",
    @com.google.gson.annotations.SerializedName("action_value")
    val actionValue: String? = null,
    @com.google.gson.annotations.SerializedName("buttons")
    val buttons: List<PromoLinkButton>? = emptyList(),
    @com.google.gson.annotations.SerializedName("bg_from")
    val bgFrom: String = "#F97316",
    @com.google.gson.annotations.SerializedName("bg_to")
    val bgTo: String = "#3B82F6",
    @com.google.gson.annotations.SerializedName("sort_order")
    val sortOrder: Int = 100
)
