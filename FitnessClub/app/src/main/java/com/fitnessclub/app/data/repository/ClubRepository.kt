package com.fitnessclub.app.data.repository

import com.fitnessclub.app.BuildConfig
import com.fitnessclub.app.data.api.userMessage
import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.api.ClubInfo
import com.fitnessclub.app.data.api.FitnessApi
import com.fitnessclub.app.data.local.TokenManager
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.first
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class ClubRepository @Inject constructor(
    private val api: FitnessApi,
    private val tokenManager: TokenManager,
) {
    suspend fun getClubInfo(): ApiResult<ClubInfo> {
        return try {
            val clubId = preferredClubIdQuery()
            val response = api.getClubInfo(
                clubId = clubId,
                appVersionCode = BuildConfig.VERSION_CODE,
                applicationId = BuildConfig.APPLICATION_ID,
            )
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                ApiResult.Error("Ошибка загрузки информации", response.code())
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    suspend fun getClubs(): ApiResult<List<com.fitnessclub.app.data.api.ClubItem>> {
        return try {
            val response = api.getClubs()
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                ApiResult.Error("Ошибка загрузки", response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    suspend fun getClubDetails(clubId: String): ApiResult<ClubInfo> {
        return try {
            val response = api.getClubDetails(clubId)
            if (response.isSuccessful && response.body() != null) {
                ApiResult.Success(response.body()!!)
            } else {
                ApiResult.Error("Ошибка загрузки", response.code())
            }
        } catch (e: Exception) {
            ApiResult.Error(e.userMessage("Неизвестная ошибка"))
        }
    }

    /** club_id из профиля — чтобы /club/info и occupancy не падали на дефолт CRM (Купера). */
    suspend fun preferredClubIdQuery(): String? =
        tokenManager.getUser().first()?.clubId?.takeIf { it > 0 }?.toString()
}
