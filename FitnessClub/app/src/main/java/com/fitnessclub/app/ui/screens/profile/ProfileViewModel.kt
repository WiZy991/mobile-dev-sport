package com.fitnessclub.app.ui.screens.profile

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.api.FitnessApi
import com.fitnessclub.app.data.api.UserStats
import com.fitnessclub.app.data.model.Subscription
import com.fitnessclub.app.data.model.User
import com.fitnessclub.app.data.network.NetworkMonitor
import com.fitnessclub.app.data.repository.AuthRepository
import com.fitnessclub.app.data.repository.ClubRepository
import com.fitnessclub.app.data.repository.SubscriptionRepository
import com.fitnessclub.app.ui.util.addressWithoutCity
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class ProfileViewModel @Inject constructor(
    private val authRepository: AuthRepository,
    private val subscriptionRepository: SubscriptionRepository,
    private val clubRepository: ClubRepository,
    private val api: FitnessApi,
    private val networkMonitor: NetworkMonitor,
) : ViewModel() {
    
    private val _uiState = MutableStateFlow(ProfileUiState())
    val uiState: StateFlow<ProfileUiState> = _uiState.asStateFlow()
    
    private val _events = MutableSharedFlow<ProfileEvent>()
    val events: SharedFlow<ProfileEvent> = _events.asSharedFlow()

    private var profileJob: Job? = null
    private var clubJob: Job? = null
    private var subscriptionsJob: Job? = null
    private var statsJob: Job? = null
    
    init {
        viewModelScope.launch {
            authRepository.getCurrentUser().collect { user ->
                _uiState.update {
                    it.copy(
                        user = user,
                        preferredClubId = user?.clubId ?: it.preferredClubId,
                    )
                }
            }
        }
        refresh()
        viewModelScope.launch {
            var wasOnline = networkMonitor.online.value
            networkMonitor.online.collect { online ->
                if (online && !wasOnline) refresh()
                wasOnline = online
            }
        }
    }

    private fun loadClubAddress() {
        clubJob?.cancel()
        clubJob = viewModelScope.launch {
            when (val result = clubRepository.getClubInfo()) {
                is ApiResult.Success -> {
                    val info = result.data
                    // Предпочтительный зал клиента (из регистрации) приходит в name/address с бэка.
                    val raw = info.address.trim().ifBlank { info.name.trim() }
                    val preferredId = info.id?.toIntOrNull()
                        ?: authRepository.getCurrentUser().first()?.clubId
                    _uiState.update {
                        it.copy(
                            clubAddressLine = addressWithoutCity(raw).ifBlank { null },
                            preferredClubId = preferredId,
                        )
                    }
                }
                else -> {
                    val user = authRepository.getCurrentUser().first()
                    val fallback = user?.clubName?.trim().orEmpty()
                    _uiState.update {
                        it.copy(
                            clubAddressLine = fallback.ifBlank { it.clubAddressLine },
                            preferredClubId = user?.clubId ?: it.preferredClubId,
                        )
                    }
                }
            }
        }
    }
    
    private fun loadProfile() {
        profileJob?.cancel()
        profileJob = viewModelScope.launch {
            authRepository.refreshCurrentUser()
        }
    }
    
    private fun loadSubscriptions() {
        subscriptionsJob?.cancel()
        subscriptionsJob = viewModelScope.launch {
            subscriptionRepository.getMySubscriptions().collect { result ->
                when (result) {
                    is ApiResult.Loading -> {
                        _uiState.value = _uiState.value.copy(isLoadingSubscriptions = true)
                    }
                    is ApiResult.Success -> {
                        _uiState.value = _uiState.value.copy(
                            isLoadingSubscriptions = false,
                            subscriptions = result.data,
                            error = null,
                        )
                    }
                    is ApiResult.Error -> {
                        val cached = subscriptionRepository.cachedSubscriptions().orEmpty()
                        val shown = cached.ifEmpty { _uiState.value.subscriptions }
                        _uiState.value = _uiState.value.copy(
                            isLoadingSubscriptions = false,
                            subscriptions = shown,
                            error = if (shown.isEmpty()) result.message else null,
                        )
                    }
                }
            }
        }
    }
    
    fun freezeSubscription(subscriptionId: String, days: Int) {
        viewModelScope.launch {
            subscriptionRepository.freezeSubscription(subscriptionId, days).collect { result ->
                when (result) {
                    is ApiResult.Success -> {
                        loadSubscriptions()
                    }
                    is ApiResult.Error -> {
                        _uiState.value = _uiState.value.copy(error = result.message)
                    }
                    is ApiResult.Loading -> {}
                }
            }
        }
    }
    
    fun unfreezeSubscription(subscriptionId: String) {
        viewModelScope.launch {
            subscriptionRepository.unfreezeSubscription(subscriptionId).collect { result ->
                when (result) {
                    is ApiResult.Success -> {
                        loadSubscriptions()
                    }
                    is ApiResult.Error -> {
                        _uiState.value = _uiState.value.copy(error = result.message)
                    }
                    is ApiResult.Loading -> {}
                }
            }
        }
    }

    fun cancelSubscription(subscriptionId: String) {
        viewModelScope.launch {
            subscriptionRepository.cancelSubscription(subscriptionId).collect { result ->
                when (result) {
                    is ApiResult.Success -> {
                        loadSubscriptions()
                    }
                    is ApiResult.Error -> {
                        _uiState.value = _uiState.value.copy(error = result.message)
                    }
                    is ApiResult.Loading -> {}
                }
            }
        }
    }
    
    fun clearError() {
        _uiState.value = _uiState.value.copy(error = null)
    }
    
    fun logout() {
        viewModelScope.launch {
            authRepository.logout()
            _events.emit(ProfileEvent.LoggedOut)
        }
    }
    
    fun refresh() {
        _uiState.update { it.copy(error = null) }
        loadProfile()
        loadClubAddress()
        loadSubscriptions()
        loadStats()
    }

    private fun loadStats() {
        statsJob?.cancel()
        statsJob = viewModelScope.launch {
            try {
                val res = api.getUserStats()
                if (res.isSuccessful) {
                    res.body()?.let { stats -> _uiState.update { it.copy(stats = stats) } }
                }
            } catch (e: kotlinx.coroutines.CancellationException) {
                throw e
            } catch (_: Exception) { }
        }
    }
}

data class ProfileUiState(
    val user: User? = null,
    /** Адрес клуба без города — над ФИО. */
    val clubAddressLine: String? = null,
    /** Выбранный зал — его активный абонемент показывается первым. */
    val preferredClubId: Int? = null,
    val subscriptions: List<Subscription> = emptyList(),
    val isLoadingSubscriptions: Boolean = false,
    val error: String? = null,
    val stats: UserStats? = null
)

sealed class ProfileEvent {
    data object LoggedOut : ProfileEvent()
}
