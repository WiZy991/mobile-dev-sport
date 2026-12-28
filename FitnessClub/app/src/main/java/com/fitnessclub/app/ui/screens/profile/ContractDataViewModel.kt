package com.fitnessclub.app.ui.screens.profile

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.fitnessclub.app.data.api.ApiResult
import com.fitnessclub.app.data.api.NO_CONNECTION_MESSAGE
import com.fitnessclub.app.data.model.User
import com.fitnessclub.app.data.network.NetworkMonitor
import com.fitnessclub.app.data.repository.AuthRepository
import com.fitnessclub.app.data.repository.ClubRepository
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
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.format.ResolverStyle
import javax.inject.Inject

data class ContractDataUiState(
    val isLoading: Boolean = true,
    val isSaving: Boolean = false,
    val readOnly: Boolean = false,
    val name: String = "",
    val birthDigits: String = "",
    val series: String = "",
    val number: String = "",
    val issuedBy: String = "",
    val issueDigits: String = "",
    val address: String = "",
    val fieldErrors: Map<String, String> = emptyMap(),
    val error: String? = null,
    val loadError: String? = null,
    val supportPhone: String? = null,
    val supportEmail: String? = null,
)

@HiltViewModel
class ContractDataViewModel @Inject constructor(
    private val authRepository: AuthRepository,
    private val clubRepository: ClubRepository,
    private val networkMonitor: NetworkMonitor,
) : ViewModel() {

    private var loadJob: Job? = null

    private val _uiState = MutableStateFlow(ContractDataUiState())
    val uiState: StateFlow<ContractDataUiState> = _uiState.asStateFlow()
    private val _saved = MutableSharedFlow<Unit>(extraBufferCapacity = 1)
    val saved: SharedFlow<Unit> = _saved.asSharedFlow()

    private val displayFmt: DateTimeFormatter =
        DateTimeFormatter.ofPattern("dd.MM.uuuu").withResolverStyle(ResolverStyle.STRICT)

    init {
        load()
        viewModelScope.launch {
            var wasOnline = networkMonitor.online.value
            networkMonitor.online.collect { online ->
                if (online && !wasOnline) load()
                wasOnline = online
            }
        }
        viewModelScope.launch {
            when (val club = clubRepository.getClubInfo()) {
                is ApiResult.Success -> _uiState.update {
                    it.copy(
                        supportPhone = club.data.phone.takeIf { phone -> phone.isNotBlank() },
                        supportEmail = club.data.email.takeIf { email -> email.isNotBlank() },
                    )
                }
                else -> Unit
            }
        }
    }

    fun load() {
        loadJob?.cancel()
        loadJob = viewModelScope.launch {
            _uiState.update { it.copy(isLoading = true, loadError = null) }
            when (val result = authRepository.refreshCurrentUserResult()) {
                is ApiResult.Success -> applyUser(result.data)
                is ApiResult.Error -> {
                    val cached = authRepository.getCurrentUser().first()
                    if (cached != null) {
                        applyUser(cached)
                    } else {
                        _uiState.update {
                            it.copy(
                                isLoading = false,
                                loadError = result.message.ifBlank { NO_CONNECTION_MESSAGE },
                            )
                        }
                    }
                }
                is ApiResult.Loading -> Unit
            }
        }
    }

    fun onName(value: String) = edit { it.copy(name = value, fieldErrors = it.fieldErrors - F_NAME) }
    fun onBirthDigits(value: String) = edit {
        it.copy(birthDigits = value.filter(Char::isDigit).take(8), fieldErrors = it.fieldErrors - F_DOB)
    }
    fun onSeries(value: String) = edit {
        it.copy(series = value.filter(Char::isDigit).take(4), fieldErrors = it.fieldErrors - F_SERIES)
    }
    fun onNumber(value: String) = edit {
        it.copy(number = value.filter(Char::isDigit).take(6), fieldErrors = it.fieldErrors - F_NUMBER)
    }
    fun onIssuedBy(value: String) = edit {
        it.copy(issuedBy = value.take(300), fieldErrors = it.fieldErrors - F_ISSUED_BY)
    }
    fun onIssueDigits(value: String) = edit {
        it.copy(issueDigits = value.filter(Char::isDigit).take(8), fieldErrors = it.fieldErrors - F_ISSUE)
    }
    fun onAddress(value: String) = edit {
        it.copy(address = value, fieldErrors = it.fieldErrors - F_ADDRESS)
    }

    fun onFieldBlur(field: String) {
        if (_uiState.value.readOnly || _uiState.value.loadError != null) return
        val message = validate(_uiState.value)[field]
        _uiState.update {
            it.copy(
                fieldErrors = if (message != null) it.fieldErrors + (field to message) else it.fieldErrors - field,
            )
        }
    }

    fun validateBeforeSave(): Boolean {
        val state = _uiState.value
        if (state.readOnly || state.isSaving) return false
        val errors = validate(state)
        if (errors.isNotEmpty()) {
            _uiState.update { it.copy(fieldErrors = errors, error = "Исправьте поля, отмеченные красным") }
            return false
        }
        _uiState.update { it.copy(fieldErrors = emptyMap(), error = null) }
        return true
    }

    fun save() {
        if (!validateBeforeSave()) return
        val state = _uiState.value
        viewModelScope.launch {
            _uiState.update { it.copy(isSaving = true, error = null) }
            when (
                val result = authRepository.savePassportForPurchase(
                    series = state.series,
                    number = state.number,
                    issuedBy = state.issuedBy,
                    issueDateIso = digitsToIso(state.issueDigits).orEmpty(),
                    registrationAddress = state.address,
                    dateOfBirthIso = digitsToIso(state.birthDigits),
                    name = state.name,
                )
            ) {
                is ApiResult.Success -> {
                    applyUser(result.data)
                    if (result.data.isPassportCompleteForPurchase()) {
                        _saved.tryEmit(Unit)
                    }
                }
                is ApiResult.Error -> _uiState.update {
                    it.copy(isSaving = false, error = result.message ?: "Не удалось сохранить данные")
                }
                is ApiResult.Loading -> Unit
            }
        }
    }

    private fun edit(block: (ContractDataUiState) -> ContractDataUiState) {
        if (_uiState.value.readOnly) return
        _uiState.update(block)
    }

    private fun applyUser(user: User) {
        val complete = user.isPassportCompleteForPurchase()
        _uiState.update {
            it.copy(
                isLoading = false,
                isSaving = false,
                readOnly = complete,
                name = user.name,
                birthDigits = isoToDigits(user.dateOfBirth),
                series = user.passportSeries.orEmpty().filter(Char::isDigit).take(4),
                number = user.passportNumber.orEmpty().filter(Char::isDigit).take(6),
                issuedBy = user.passportIssuedBy.orEmpty(),
                issueDigits = isoToDigits(user.passportIssueDate),
                address = user.registrationAddress.orEmpty(),
                fieldErrors = emptyMap(),
                error = null,
                loadError = null,
            )
        }
    }

    private fun validate(state: ContractDataUiState): Map<String, String> {
        val today = LocalDate.now()
        val birth = parseDigits(state.birthDigits)
        val issue = parseDigits(state.issueDigits)
        val errors = linkedMapOf<String, String>()
        val fio = state.name.trim()
        when {
            fio.isEmpty() -> errors[F_NAME] = "Укажите ФИО как в паспорте"
            fio.any { it.isDigit() } -> errors[F_NAME] = "В ФИО не должно быть цифр"
        }
        when {
            state.birthDigits.isEmpty() -> errors[F_DOB] = "Укажите дату рождения"
            state.birthDigits.length < 8 -> errors[F_DOB] = "Дата целиком: день, месяц и год"
            birth == null -> errors[F_DOB] = "Такой даты нет — проверьте день и месяц"
            birth.isAfter(today) -> errors[F_DOB] = "Дата рождения не может быть в будущем"
            birth.isBefore(today.minusYears(110)) -> errors[F_DOB] = "Проверьте год рождения"
        }
        if (state.series.length != 4) errors[F_SERIES] = "Серия — 4 цифры"
        if (state.number.length != 6) errors[F_NUMBER] = "Номер — 6 цифр"
        if (state.issuedBy.isBlank()) errors[F_ISSUED_BY] = "Укажите, кем выдан паспорт"
        when {
            state.issueDigits.isEmpty() -> errors[F_ISSUE] = "Укажите дату выдачи паспорта"
            state.issueDigits.length < 8 -> errors[F_ISSUE] = "Дата целиком: день, месяц и год"
            issue == null -> errors[F_ISSUE] = "Такой даты нет — проверьте день и месяц"
            issue.isAfter(today) -> errors[F_ISSUE] = "Дата выдачи не может быть в будущем"
            birth != null && issue.isBefore(birth.plusYears(14)) ->
                errors[F_ISSUE] = "Паспорт выдают с 14 лет — проверьте дату"
        }
        if (state.address.isBlank()) errors[F_ADDRESS] = "Укажите адрес прописки, как в паспорте"
        return errors
    }

    private fun parseDigits(digits: String): LocalDate? {
        if (digits.length != 8) return null
        return try {
            LocalDate.parse(DateDotsVisualTransformation.formatDateDots(digits), displayFmt)
        } catch (_: Exception) {
            null
        }
    }

    private fun digitsToIso(digits: String): String? {
        val date = parseDigits(digits) ?: return null
        return date.format(DateTimeFormatter.ISO_LOCAL_DATE)
    }

    private fun isoToDigits(iso: String?): String {
        val raw = iso?.take(10).orEmpty()
        if (raw.length < 10 || raw[4] != '-') return raw.filter(Char::isDigit).take(8)
        val parts = raw.split("-")
        if (parts.size != 3) return ""
        return (parts[2] + parts[1] + parts[0]).filter(Char::isDigit).take(8)
    }

    private companion object {
        const val F_NAME = "name"
        const val F_DOB = "dob"
        const val F_SERIES = "series"
        const val F_NUMBER = "number"
        const val F_ISSUED_BY = "issuedBy"
        const val F_ISSUE = "issue"
        const val F_ADDRESS = "address"
    }
}
