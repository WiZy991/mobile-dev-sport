package com.fitnessclub.app.ui.screens.home

import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.waitForUpOrCancellation
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Density
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel
import com.fitnessclub.app.R
import com.fitnessclub.app.data.api.ClubPromotion
import com.fitnessclub.app.data.config.Brand
import coil.compose.AsyncImage
import com.fitnessclub.app.ui.components.OccupancyCard
import com.fitnessclub.app.ui.theme.*
import kotlinx.coroutines.delay

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun HomeScreen(
    onNavigateToSchedule: () -> Unit,
    onNavigateToPersonalTraining: () -> Unit,
    onNavigateToShop: () -> Unit,
    onNavigateToSubscriptionPlans: () -> Unit = onNavigateToShop,
    onNavigateToTrainers: () -> Unit,
    onNavigateToClubInfo: () -> Unit,
    onNavigateToNotifications: () -> Unit,
    onNavigateToQrCode: () -> Unit = {},
    onNavigateToTrainingDetails: (String) -> Unit = {},
    onNavigateToTrainingDiary: () -> Unit = {},
    onNavigateToProfile: () -> Unit = {},
    onNavigateToContractData: () -> Unit = {},
    onNavigateToDocuments: () -> Unit = {},
    onNavigateToHelp: () -> Unit = {},
    onNavigateToHallVisits: () -> Unit = {},
    viewModel: HomeViewModel = hiltViewModel()
) {
    val uiState by viewModel.uiState.collectAsState()
    val activity = LocalContext.current as? FragmentActivity

    DisposableEffect(activity) {
        val owner = activity ?: return@DisposableEffect onDispose {}
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) {
                viewModel.loadUnreadCount()
                viewModel.loadOccupancy()
            }
        }
        owner.lifecycle.addObserver(observer)
        onDispose { owner.lifecycle.removeObserver(observer) }
    }

    LaunchedEffect(Unit) {
        while (true) {
            delay(20_000)
            viewModel.loadOccupancy()
        }
    }

    Scaffold(
        topBar = {
            CenterAlignedTopAppBar(
                title = {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Image(
                            painter = painterResource(R.drawable.ic_brand_mark),
                            contentDescription = null,
                            modifier = Modifier.size(32.dp),
                            contentScale = ContentScale.Fit,
                        )
                        Spacer(modifier = Modifier.width(8.dp))
                        Text(
                            text = uiState.brandName.ifBlank { Brand.name },
                            fontWeight = FontWeight.Bold,
                            fontSize = 20.sp,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis,
                        )
                    }
                },
                navigationIcon = {
                    IconButton(onClick = onNavigateToProfile) {
                        Icon(Icons.Default.Person, contentDescription = "Профиль")
                    }
                },
                actions = {
                    BadgedBox(
                        badge = {
                            if (uiState.unreadNotifications > 0) {
                                Badge { Text(uiState.unreadNotifications.toString()) }
                            }
                        }
                    ) {
                        IconButton(onClick = onNavigateToNotifications) {
                            Icon(Icons.Default.Notifications, contentDescription = "Уведомления")
                        }
                    }
                },
                colors = TopAppBarDefaults.centerAlignedTopAppBarColors(
                    containerColor = Primary,
                    titleContentColor = MaterialTheme.colorScheme.onPrimary,
                    navigationIconContentColor = MaterialTheme.colorScheme.onPrimary,
                    actionIconContentColor = MaterialTheme.colorScheme.onPrimary
                )
            )
        }
    ) { paddingValues ->
        LazyColumn(
            modifier = Modifier
                .fillMaxSize()
                .padding(paddingValues),
            contentPadding = PaddingValues(bottom = 88.dp)
        ) {
            // Promo banner — не показываем, пока не пришёл ответ API (без вспышки демо-баннера)
            item(key = "promo") {
                if (uiState.promotionsReady) {
                    PromoBanner(
                        promotions = uiState.promotions,
                        onOpenShop = onNavigateToShop,
                        onOpenSubscriptions = onNavigateToSubscriptionPlans,
                        onOpenSchedule = onNavigateToSchedule,
                        onOpenTrainers = onNavigateToTrainers,
                        onOpenClub = onNavigateToClubInfo,
                        onOpenProfile = onNavigateToProfile,
                        onOpenNotifications = onNavigateToNotifications,
                        onOpenPersonal = onNavigateToPersonalTraining,
                        onOpenDiary = onNavigateToTrainingDiary,
                        onOpenContract = onNavigateToContractData,
                        onOpenDocuments = onNavigateToDocuments,
                        onOpenHelp = onNavigateToHelp,
                        onOpenVisits = onNavigateToHallVisits,
                    )
                }
            }
            
            // Occupancy widget
            item(key = "occupancy") {
                OccupancyCard(
                    current = uiState.occupancyCurrent,
                    max = uiState.occupancyMax,
                    percentage = uiState.occupancyPercentage,
                    status = uiState.occupancyStatus,
                    clubName = uiState.clubHallName,
                    onRefresh = { viewModel.refresh() },
                    onClick = onNavigateToClubInfo,
                )
            }
            
            // Quick menu
            item(key = "quickmenu") {
                QuickMenuSection(
                    isInsideGym = uiState.isInsideGym,
                    onQrCode = onNavigateToQrCode,
                    onPersonalTraining = onNavigateToPersonalTraining,
                    onSchedule = onNavigateToSchedule,
                    onShop = onNavigateToShop,
                    onClubInfo = onNavigateToClubInfo,
                    onTrainers = onNavigateToTrainers,
                    onTrainingDiary = onNavigateToTrainingDiary
                )
            }
            
            // Upcoming trainings
            if (uiState.upcomingTrainings.isNotEmpty()) {
                item(key = "upcoming_title") {
                    SectionTitle("Ближайшие тренировки")
                }
                item(key = "upcoming") {
                    UpcomingTrainingsSection(
                        trainings = uiState.upcomingTrainings,
                        onClick = onNavigateToTrainingDetails
                    )
                }
            }
        }
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun PromoBanner(
    promotions: List<ClubPromotion>,
    onOpenShop: () -> Unit,
    onOpenSubscriptions: () -> Unit,
    onOpenSchedule: () -> Unit,
    onOpenTrainers: () -> Unit,
    onOpenClub: () -> Unit,
    onOpenProfile: () -> Unit,
    onOpenNotifications: () -> Unit,
    onOpenPersonal: () -> Unit,
    onOpenDiary: () -> Unit,
    onOpenContract: () -> Unit,
    onOpenDocuments: () -> Unit,
    onOpenHelp: () -> Unit,
    onOpenVisits: () -> Unit,
) {
    if (promotions.isEmpty()) return
    val context = LocalContext.current
    val density = LocalDensity.current
    val fixedType = Density(density = density.density, fontScale = 1f)
    val pagerState = rememberPagerState(pageCount = { promotions.size })
    var held by remember { mutableStateOf(false) }

    LaunchedEffect(promotions.size, held, pagerState.settledPage) {
        if (promotions.size <= 1 || held) return@LaunchedEffect
        delay(8_000)
        if (!held && !pagerState.isScrollInProgress) {
            val next = (pagerState.currentPage + 1) % promotions.size
            pagerState.animateScrollToPage(next)
        }
    }

    fun openPromo(promo: ClubPromotion) {
        when (promo.actionType.lowercase()) {
            "subscriptions" -> onOpenSubscriptions()
            "url" -> openExternalUrl(context, promo.actionValue)
            "none" -> Unit
            "schedule" -> onOpenSchedule()
            "trainers" -> onOpenTrainers()
            "club" -> onOpenClub()
            "profile" -> onOpenProfile()
            "notifications" -> onOpenNotifications()
            "personal" -> onOpenPersonal()
            "diary" -> onOpenDiary()
            "contract" -> onOpenContract()
            "documents" -> onOpenDocuments()
            "help" -> onOpenHelp()
            "visits" -> onOpenVisits()
            "shop" -> onOpenShop()
            else -> onOpenShop()
        }
    }

    CompositionLocalProvider(LocalDensity provides fixedType) {
        HorizontalPager(
            state = pagerState,
            modifier = Modifier
                .fillMaxWidth()
                .wrapContentHeight()
                .pointerInput(Unit) {
                    awaitEachGesture {
                        awaitFirstDown(requireUnconsumed = false)
                        held = true
                        waitForUpOrCancellation()
                        held = false
                    }
                },
        ) { page ->
            val promo = promotions[page]
            val showButton = promo.buttonText.isNotBlank()
            Card(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(16.dp)
                    .clickable(enabled = promo.actionType.lowercase() != "none") { openPromo(promo) },
                shape = RoundedCornerShape(20.dp),
                elevation = CardDefaults.cardElevation(defaultElevation = 0.dp)
            ) {
                Box(
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = 160.dp)
                        .background(
                            brush = Brush.horizontalGradient(
                                colors = listOf(
                                    parsePromoColor(promo.bgFrom, Primary),
                                    parsePromoColor(promo.bgTo, AccentBlue)
                                )
                            )
                        )
                ) {
                    if (!promo.imageUrl.isNullOrBlank()) {
                        AsyncImage(
                            model = promo.imageUrl,
                            contentDescription = null,
                            modifier = Modifier.matchParentSize(),
                            contentScale = ContentScale.Crop
                        )
                        Box(
                            modifier = Modifier
                                .matchParentSize()
                                .background(Color.Black.copy(alpha = 0.25f))
                        )
                    }
                    Column(
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(20.dp)
                    ) {
                        Text(
                            text = promo.title,
                            fontSize = 22.sp,
                            lineHeight = 26.sp,
                            fontWeight = FontWeight.Bold,
                            color = MaterialTheme.colorScheme.onPrimary
                        )
                        val subtitle = promo.subtitle.orEmpty()
                        if (subtitle.isNotBlank()) {
                            Spacer(modifier = Modifier.height(8.dp))
                            Text(
                                text = subtitle,
                                fontSize = 15.sp,
                                lineHeight = 20.sp,
                                color = MaterialTheme.colorScheme.onPrimary.copy(alpha = 0.95f),
                                modifier = Modifier.fillMaxWidth()
                            )
                        }
                        if (showButton) {
                            Spacer(modifier = Modifier.height(14.dp))
                            PromoActionButton(
                                label = promo.buttonText,
                                onClick = { openPromo(promo) },
                            )
                        }
                        promo.buttons.orEmpty().forEach { link ->
                            if (link.text.isBlank() || link.url.isBlank()) return@forEach
                            Spacer(modifier = Modifier.height(8.dp))
                            PromoActionButton(
                                label = link.text,
                                onClick = { openExternalUrl(context, link.url) },
                            )
                        }
                        if (promotions.size > 1) {
                            Spacer(modifier = Modifier.height(12.dp))
                            Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                                promotions.forEachIndexed { index, _ ->
                                    Box(
                                        modifier = Modifier
                                            .size(if (index == pagerState.currentPage) 8.dp else 6.dp)
                                            .clip(CircleShape)
                                            .background(
                                                if (index == pagerState.currentPage) MaterialTheme.colorScheme.onPrimary
                                                else MaterialTheme.colorScheme.onPrimary.copy(alpha = 0.55f)
                                            )
                                    )
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun PromoActionButton(label: String, onClick: () -> Unit) {
    Button(
        onClick = onClick,
        modifier = Modifier.height(44.dp),
        shape = RoundedCornerShape(16.dp),
        elevation = ButtonDefaults.buttonElevation(
            defaultElevation = 4.dp,
            pressedElevation = 2.dp
        ),
        colors = ButtonDefaults.buttonColors(
            containerColor = MaterialTheme.colorScheme.onPrimary,
            contentColor = Primary
        )
    ) {
        Text(label, fontSize = 14.sp, fontWeight = FontWeight.SemiBold, maxLines = 1)
    }
}

private fun openExternalUrl(context: android.content.Context, url: String?) {
    val target = url?.trim().orEmpty()
    if (target.isEmpty()) return
    val uri = Uri.parse(if (target.startsWith("http://") || target.startsWith("https://")) target else "https://$target")
    runCatching { context.startActivity(Intent(Intent.ACTION_VIEW, uri)) }
}

private fun parsePromoColor(hex: String?, fallback: Color): Color {
    if (hex.isNullOrBlank()) return fallback
    return runCatching { Color(android.graphics.Color.parseColor(hex)) }.getOrElse { fallback }
}

@Composable
@Suppress("UNUSED_PARAMETER") // onPersonalTraining / onSchedule — временно скрыты в меню (см. TODO выше)
private fun QuickMenuSection(
    isInsideGym: Boolean,
    onQrCode: () -> Unit,
    onPersonalTraining: () -> Unit,
    onSchedule: () -> Unit,
    onShop: () -> Unit,
    onClubInfo: () -> Unit,
    onTrainers: () -> Unit,
    onTrainingDiary: () -> Unit,
) {
    Card(
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp),
        shape = RoundedCornerShape(20.dp),
        elevation = CardDefaults.cardElevation(defaultElevation = 0.dp)
    ) {
        Column(modifier = Modifier.padding(8.dp)) {
            QuickMenuItem(
                icon = Icons.Default.QrCode2,
                title = if (isInsideGym) "Выход из зала" else "Вход/выход в зал",
                subtitle = if (isInsideGym) "Показать QR-код для выхода" else "Показать QR-код для прохода",
                onClick = onQrCode
            )
            // TODO(restore): временно скрыто — персональные тренировки и расписание на главной.
            // Вернуть позже, когда снова понадобится самозапись клиента.
            /*
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.Person,
                title = "Персональные тренировки",
                subtitle = "Слоты тренеров — запись делает тренер",
                onClick = onPersonalTraining
            )
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.CalendarMonth,
                title = "Расписание",
                subtitle = "Групповые программы",
                onClick = onSchedule
            )
            */
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.ShoppingCart,
                title = "Приобрести",
                subtitle = "Карты, Абонементы, Услуги",
                onClick = onShop
            )
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.LocationOn,
                title = "Мы на карте",
                subtitle = "Покажем кратчайший путь",
                onClick = onClubInfo
            )
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.People,
                title = "Наша команда",
                subtitle = "Опытные тренеры",
                onClick = onTrainers
            )
            HorizontalDivider(modifier = Modifier.padding(horizontal = 16.dp))
            QuickMenuItem(
                icon = Icons.Default.MenuBook,
                title = "Дневник тренировок",
                subtitle = "Упражнения, прогресс и статистика",
                onClick = onTrainingDiary
            )
        }
    }
}

@Composable
private fun QuickMenuItem(
    icon: ImageVector,
    title: String,
    subtitle: String,
    onClick: () -> Unit
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .clickable(onClick = onClick)
            .padding(16.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Box(
            modifier = Modifier
                .size(44.dp)
                .clip(RoundedCornerShape(12.dp))
                .background(Primary.copy(alpha = 0.1f)),
            contentAlignment = Alignment.Center
        ) {
            Icon(
                imageVector = icon,
                contentDescription = null,
                tint = Primary
            )
        }
        Spacer(modifier = Modifier.width(16.dp))
        Column(
            modifier = Modifier
                .weight(1f)
                .fillMaxWidth()
        ) {
            Text(
                text = title,
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.Medium,
                modifier = Modifier.fillMaxWidth()
            )
            Text(
                text = subtitle,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.fillMaxWidth()
            )
        }
        Icon(
            Icons.Default.ChevronRight,
            contentDescription = null,
            tint = MaterialTheme.colorScheme.onSurfaceVariant
        )
    }
}

@Composable
private fun SectionTitle(title: String) {
    Text(
        text = title,
        style = MaterialTheme.typography.titleMedium,
        fontWeight = FontWeight.Bold,
        modifier = Modifier.padding(horizontal = 16.dp, vertical = 12.dp)
    )
}

@Composable
private fun UpcomingTrainingsSection(
    trainings: List<UpcomingTraining>,
    onClick: (String) -> Unit
) {
    Row(
        modifier = Modifier
            .horizontalScroll(rememberScrollState())
            .padding(horizontal = 16.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        trainings.forEach { training ->
            UpcomingTrainingCard(training = training, onClick = { onClick(training.id) })
        }
    }
}

@Composable
private fun UpcomingTrainingCard(
    training: UpcomingTraining,
    onClick: () -> Unit
) {
    Card(
        modifier = Modifier
            .width(200.dp)
            .clickable(onClick = onClick),
        shape = RoundedCornerShape(16.dp),
        elevation = CardDefaults.cardElevation(defaultElevation = 0.dp)
    ) {
        Column(modifier = Modifier.padding(12.dp)) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                AssistChip(
                    onClick = onClick,
                    label = { Text(training.time) },
                    leadingIcon = {
                        Icon(
                            Icons.Default.Schedule,
                            contentDescription = null,
                            modifier = Modifier.size(16.dp)
                        )
                    }
                )
            }
            Spacer(modifier = Modifier.height(8.dp))
            Text(
                text = training.name,
                style = MaterialTheme.typography.titleSmall,
                fontWeight = FontWeight.SemiBold
            )
            Text(
                text = training.trainer,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant
            )
            Text(
                text = training.room ?: "",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant
            )
        }
    }
}

data class UpcomingTraining(
    val id: String,
    val name: String,
    val time: String,
    val trainer: String,
    val room: String?
)
