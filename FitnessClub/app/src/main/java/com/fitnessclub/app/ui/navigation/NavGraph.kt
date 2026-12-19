package com.fitnessclub.app.ui.navigation

import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Composable
import androidx.hilt.navigation.compose.hiltViewModel
import androidx.navigation.NavHostController
import androidx.navigation.NavType
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.navigation
import com.fitnessclub.app.ui.components.StatusBarEffect
import com.fitnessclub.app.ui.theme.Primary
import com.fitnessclub.app.ui.navigation.NavArgs
import androidx.navigation.navArgument
import com.fitnessclub.app.data.auth.PaymentDeepLinkBus
import com.fitnessclub.app.push.NotificationPermissionPrompt
import com.fitnessclub.app.push.RequestNotificationPermission
import com.fitnessclub.app.push.shouldAutoRequestNotificationPermission
import com.fitnessclub.app.ui.screens.auth.ForgotPasswordScreen
import com.fitnessclub.app.ui.screens.auth.ForgotPasswordViewModel
import com.fitnessclub.app.ui.screens.auth.LoginScreen
import com.fitnessclub.app.ui.screens.auth.LoginViewModel
import com.fitnessclub.app.ui.screens.auth.PostRegisterSetupScreen
import com.fitnessclub.app.ui.screens.auth.RegisterClubPickScreen
import com.fitnessclub.app.ui.screens.auth.RegisterEmailScreen
import com.fitnessclub.app.ui.screens.auth.RegisterScreen
import com.fitnessclub.app.ui.screens.auth.RegisterSurveyScreen
import com.fitnessclub.app.ui.screens.auth.RegisterViewModel
import com.fitnessclub.app.ui.screens.auth.WelcomeScreen
import com.fitnessclub.app.ui.screens.club.ClubInfoScreen
import com.fitnessclub.app.ui.screens.club.SelectPreferredClubScreen
import com.fitnessclub.app.ui.screens.clubs.ClubsScreen
import com.fitnessclub.app.ui.screens.documents.DocumentsScreen
import com.fitnessclub.app.ui.screens.diary.TrainingDiaryScreen
import com.fitnessclub.app.ui.screens.profile.HallVisitsScreen
import com.fitnessclub.app.ui.screens.purchases.PurchaseHistoryScreen
import com.fitnessclub.app.ui.screens.guestpass.GuestPassScreen
import com.fitnessclub.app.ui.screens.main.MainScreen
import com.fitnessclub.app.ui.screens.notifications.NotificationsScreen
import com.fitnessclub.app.ui.screens.personal.PersonalTrainingScreen
import com.fitnessclub.app.ui.screens.profile.ContractDataScreen
import com.fitnessclub.app.ui.screens.profile.EditProfileScreen
import com.fitnessclub.app.ui.screens.qrcode.QrCodeScreen
import com.fitnessclub.app.ui.screens.referral.ReferralScreen
import com.fitnessclub.app.ui.screens.settings.ChangePasswordScreen
import com.fitnessclub.app.ui.screens.settings.SettingsScreen
import com.fitnessclub.app.ui.screens.help.HelpScreen
import com.fitnessclub.app.ui.screens.about.AboutScreen
import com.fitnessclub.app.ui.screens.networkinfo.NetworkInfoScreen
import com.fitnessclub.app.ui.screens.legal.LegalDocumentScreen
import com.fitnessclub.app.ui.screens.legal.LegalPdfScreen
import com.fitnessclub.app.data.config.LegalDocumentType
import com.fitnessclub.app.data.config.LegalPdfAsset
import com.fitnessclub.app.ui.screens.shop.ShopScreen
import com.fitnessclub.app.ui.screens.subscriptions.PaymentPendingScreen
import com.fitnessclub.app.ui.screens.subscriptions.SubscriptionPlansScreen
import com.fitnessclub.app.ui.screens.trainers.TrainerDetailsScreen
import com.fitnessclub.app.ui.screens.trainers.TrainersScreen
import com.fitnessclub.app.ui.screens.training.TrainingDetailsScreen
import com.fitnessclub.app.ui.screens.training.TrainingDetailsViewModel

@Composable
fun NavGraph(
    navController: NavHostController,
    isLoggedIn: Boolean
) {
    val startDestination = if (isLoggedIn) Screen.Home.route else Screen.Welcome.route

    // После логина уводим с экрана входа на главную.
    // На холодном старте уже в Home — повторный navigate с popUpTo даёт «вторую анимацию запуска».
    LaunchedEffect(isLoggedIn) {
        if (!isLoggedIn) return@LaunchedEffect
        val route = navController.currentBackStackEntry?.destination?.route
            ?: navController.currentDestination?.route
        val onAuthScreen = route == Screen.Welcome.route ||
            route == Screen.Login.route ||
            route?.startsWith("login") == true ||
            route?.startsWith("register") == true
        if (route == RegisterRoutes.SETUP) {
            // Экран после регистрации остаётся, пока человек не закончит настройку.
        } else if (route?.startsWith("register") == true) {
            navController.navigate(RegisterRoutes.SETUP) {
                popUpTo(Screen.Register.route) { inclusive = false }
                launchSingleTop = true
            }
        } else if (onAuthScreen) {
            navController.navigate(Screen.Home.route) {
                popUpTo(navController.graph.id) { inclusive = true }
                launchSingleTop = true
            }
        }
        PaymentDeepLinkBus.events.collect { uri ->
            val paymentId = uri.getQueryParameter("payment_id")?.toIntOrNull()
            if (paymentId != null && paymentId > 0) {
                navController.navigate(Screen.PaymentPending.createRoute(paymentId)) {
                    launchSingleTop = true
                }
            }
        }
    }
    
    val openLegalPdf: (LegalPdfAsset) -> Unit = { asset ->
        navController.navigate(Screen.LegalPdf.createRoute(asset))
    }

    val navBackStackEntry by navController.currentBackStackEntryAsState()
    RequestNotificationPermission(
        enabled = shouldAutoRequestNotificationPermission(
            loggedIn = isLoggedIn,
            currentRoute = navBackStackEntry?.destination?.route,
            setupPromptHandled = NotificationPermissionPrompt.setupHandled,
        ),
    )
    StatusBarEffect(
        color = Primary,
        darkIcons = false,
        navigationKey = navBackStackEntry?.id,
    )

    NavHost(
        navController = navController,
        startDestination = startDestination
    ) {
        composable(Screen.Welcome.route) {
            WelcomeScreen(
                onContinue = {
                    navController.navigate(Screen.Login.route) {
                        launchSingleTop = true
                    }
                },
                onOpenLegalPdf = openLegalPdf,
            )
        }

        // Auth screens
        composable(
            route = Screen.Login.ROUTE_WITH_ARG,
            arguments = listOf(
                navArgument(Screen.Login.ARG_START_SBER) {
                    type = NavType.BoolType
                    defaultValue = false
                }
            )
        ) { backStackEntry ->
            val startWithSber = backStackEntry.arguments
                ?.getBoolean(Screen.Login.ARG_START_SBER) ?: false
            val viewModel: LoginViewModel = hiltViewModel()
            LoginScreen(
                viewModel = viewModel,
                startWithSber = startWithSber,
                onNavigateToPhoneRegister = {
                    navController.navigate(Screen.Register.route)
                },
                onNavigateToRegister = {
                    navController.navigate(Screen.Register.route) {
                        launchSingleTop = true
                    }
                },
                onNavigateToForgotPassword = {
                    navController.navigate(Screen.ForgotPassword.route) {
                        launchSingleTop = true
                    }
                },
                onLoginSuccess = {
                    navController.navigate(Screen.Home.route) {
                        popUpTo(navController.graph.id) { inclusive = true }
                        launchSingleTop = true
                    }
                }
            )
        }

        composable(Screen.ForgotPassword.route) {
            val viewModel: ForgotPasswordViewModel = hiltViewModel()
            ForgotPasswordScreen(
                viewModel = viewModel,
                onBack = { navController.popBackStack() },
                onDone = {
                    if (!navController.popBackStack(Screen.Login.route, inclusive = false)) {
                        navController.navigate(Screen.Login.route) {
                            popUpTo(Screen.ForgotPassword.route) { inclusive = true }
                            launchSingleTop = true
                        }
                    }
                },
            )
        }
        
        navigation(
            route = Screen.Register.route,
            startDestination = RegisterRoutes.START
        ) {
            composable(RegisterRoutes.START) {
                val parentEntry = remember {
                    navController.getBackStackEntry(Screen.Register.route)
                }
                val viewModel: RegisterViewModel = hiltViewModel(parentEntry)
                val registerState by viewModel.uiState.collectAsState()
                androidx.compose.runtime.LaunchedEffect(registerState.phoneRegistration) {
                    if (registerState.phoneRegistration != null) {
                        navController.navigate(RegisterRoutes.SURVEY) {
                            popUpTo(RegisterRoutes.START) { inclusive = true }
                        }
                    }
                }
            }
            composable(RegisterRoutes.EMAIL) {
                val parentEntry = remember {
                    navController.getBackStackEntry(Screen.Register.route)
                }
                val viewModel: RegisterViewModel = hiltViewModel(parentEntry)
                RegisterEmailScreen(
                    viewModel = viewModel,
                    onBack = {
                        if (!navController.popBackStack(RegisterRoutes.SURVEY, inclusive = false)) {
                            navController.popBackStack(Screen.Login.route, inclusive = false)
                        }
                    },
                    onContinue = {
                        navController.navigate(RegisterRoutes.FORM)
                    },
                    onLoggedIn = {
                        navController.navigate(Screen.Home.route) {
                            popUpTo(navController.graph.id) { inclusive = true }
                            launchSingleTop = true
                        }
                    },
                )
            }
            composable(RegisterRoutes.SURVEY) {
                val parentEntry = remember {
                    navController.getBackStackEntry(Screen.Register.route)
                }
                val viewModel: RegisterViewModel = hiltViewModel(parentEntry)
                val surveyState by viewModel.uiState.collectAsState()
                RegisterSurveyScreen(
                    viewModel = viewModel,
                    onBack = {
                        navController.popBackStack(Screen.Login.route, inclusive = false)
                    },
                    onSubmit = {
                        val next = if (surveyState.phoneRegistration == true) {
                            RegisterRoutes.EMAIL
                        } else {
                            RegisterRoutes.CLUB_PICK
                        }
                        navController.navigate(next)
                    },
                )
            }
            composable(RegisterRoutes.CLUB_PICK) {
                val parentEntry = remember {
                    navController.getBackStackEntry(Screen.Register.route)
                }
                val viewModel: RegisterViewModel = hiltViewModel(parentEntry)
                val registerState by viewModel.uiState.collectAsState()
                LaunchedEffect(Unit) {
                    viewModel.events.collect { event ->
                        if (event is com.fitnessclub.app.ui.screens.auth.RegisterEvent.Success) {
                            navController.navigate(RegisterRoutes.SETUP) {
                                popUpTo(Screen.Register.route) { inclusive = false }
                                launchSingleTop = true
                            }
                        }
                    }
                }
                RegisterClubPickScreen(
                    selectedClubId = registerState.selectedClub?.id,
                    apiClubs = registerState.clubs,
                    clubsLoading = registerState.clubsLoading,
                    clubsLoadError = registerState.clubsLoadError,
                    onRetryClubs = viewModel::loadClubs,
                    isSubmitting = registerState.isLoading,
                    submitError = registerState.emailWaitMessage ?: registerState.error,
                    phoneRegistration = registerState.phoneRegistration == true,
                    onBack = {
                        if (registerState.phoneRegistration == true) {
                            navController.popBackStack(RegisterRoutes.FORM, inclusive = false)
                        } else if (!navController.popBackStack(RegisterRoutes.SURVEY, inclusive = false)) {
                            navController.popBackStack(Screen.Login.route, inclusive = false)
                        }
                    },
                    onPicked = { club ->
                        viewModel.onClubSelected(club)
                    },
                    onContinueToRegister = {
                        if (registerState.phoneRegistration == true) {
                            viewModel.register()
                        } else {
                            navController.navigate(RegisterRoutes.FORM) { launchSingleTop = true }
                        }
                    },
                )
            }
            composable(RegisterRoutes.FORM) {
                val parentEntry = remember {
                    navController.getBackStackEntry(Screen.Register.route)
                }
                val viewModel: RegisterViewModel = hiltViewModel(parentEntry)
                RegisterScreen(
                    viewModel = viewModel,
                    onNavigateToLogin = {
                        navController.popBackStack(Screen.Login.route, inclusive = false)
                    },
                    onOpenLegalPdf = openLegalPdf,
                    onRegisterSuccess = {
                        navController.navigate(RegisterRoutes.SETUP) {
                            popUpTo(RegisterRoutes.FORM) { inclusive = true }
                            launchSingleTop = true
                        }
                    },
                    onChangeClub = {
                        navController.popBackStack(RegisterRoutes.CLUB_PICK, inclusive = false)
                    },
                    onNeedClubPick = {
                        navController.navigate(RegisterRoutes.CLUB_PICK)
                    },
                )
            }
            composable(RegisterRoutes.SETUP) {
                PostRegisterSetupScreen(
                    onFinished = {
                        navController.navigate(Screen.Home.route) {
                            popUpTo(navController.graph.id) { inclusive = true }
                            launchSingleTop = true
                        }
                    },
                )
            }
        }
        
        // Main screens with bottom navigation
        // TODO(restore): было 0=Home, 1=Schedule, 2=MyTrainings, 3=Profile
        // Сейчас без вкладки Расписание: 0=Home, 1=MyTrainings, 2=Profile
        composable(Screen.Home.route) {
            MainScreen(
                navController = navController,
                startTab = 0
            )
        }
        
        // TODO(restore): маршрут вкладки расписания
        composable(Screen.Schedule.route) {
            MainScreen(
                navController = navController,
                startTab = 0 // расписание скрыто — открываем главную
            )
        }
        
        composable(Screen.MyTrainings.route) {
            MainScreen(
                navController = navController,
                startTab = 1
            )
        }
        
        composable(Screen.Profile.route) {
            MainScreen(
                navController = navController,
                startTab = 2
            )
        }
        
        // Training details
        composable(
            route = Screen.TrainingDetails.route,
            arguments = listOf(
                navArgument(NavArgs.TRAINING_ID) { type = NavType.StringType }
            )
        ) { backStackEntry ->
            val trainingId = backStackEntry.arguments?.getString(NavArgs.TRAINING_ID) ?: ""
            val viewModel: TrainingDetailsViewModel = hiltViewModel()
            TrainingDetailsScreen(
                viewModel = viewModel,
                trainingId = trainingId,
                onBackClick = { navController.popBackStack() }
            )
        }
        
        // Subscription Plans
        composable(Screen.SubscriptionPlans.route) {
            SubscriptionPlansScreen(
                onNavigateBack = { navController.popBackStack() },
                onPromoCode = { /* Handled in screen */ },
                onNavigateToPayment = { paymentId ->
                    navController.navigate(Screen.PaymentPending.createRoute(paymentId))
                },
                onPurchaseSuccess = { navController.popBackStack() },
                onOpenLegalDocument = { type ->
                    navController.navigate(Screen.LegalDocument.createRoute(type))
                },
                onOpenLegalPdf = openLegalPdf,
                onChangeClub = {
                    navController.navigate(Screen.SelectPreferredClub.route)
                },
                onNavigateToContractData = {
                    navController.navigate(Screen.ContractData.createRoute(true))
                },
                consumeContractSaved = { navController.consumeContractDataSaved() },
            )
        }

        composable(Screen.SelectPreferredClub.route) {
            SelectPreferredClubScreen(
                onBack = { navController.popBackStack() },
                onSelected = { navController.popBackStack() },
            )
        }

        composable(
            route = Screen.PaymentPending.route,
            arguments = listOf(
                navArgument("paymentId") { type = NavType.IntType },
            ),
        ) { backStackEntry ->
            val paymentId = backStackEntry.arguments?.getInt("paymentId") ?: 0
            PaymentPendingScreen(
                paymentId = paymentId,
                onNavigateBack = { navController.popBackStack() },
                onPaymentSuccess = {
                    navController.navigate(Screen.Profile.route) {
                        popUpTo(Screen.Home.route) { inclusive = false }
                        launchSingleTop = true
                    }
                },
            )
        }
        
        // QR Code
        composable(Screen.QrCode.route) {
            QrCodeScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
        
        // Edit Profile
        composable(Screen.EditProfile.route) {
            EditProfileScreen(
                onNavigateBack = { navController.popBackStack() },
                onNavigateToChangePassword = {
                    navController.navigate(Screen.ChangePassword.route)
                },
            )
        }

        composable(
            route = Screen.ContractData.route,
            arguments = listOf(
                navArgument("returnToPurchase") {
                    type = NavType.BoolType
                    defaultValue = false
                }
            ),
        ) { entry ->
            val returnToPurchase = entry.arguments?.getBoolean("returnToPurchase") == true
            ContractDataScreen(
                onNavigateBack = { navController.popBackStack() },
                onSaved = {
                    if (returnToPurchase) {
                        navController.previousBackStackEntry
                            ?.savedStateHandle
                            ?.set(Screen.ContractData.SAVED_RESULT_KEY, true)
                        navController.popBackStack()
                    }
                },
            )
        }
        
        // Referral
        composable(Screen.Referral.route) {
            ReferralScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
        
        // Notifications
        composable(Screen.Notifications.route) {
            NotificationsScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
        
        // Settings
        composable(Screen.Settings.route) {
            SettingsScreen(
                onNavigateBack = { navController.popBackStack() },
                onNavigateToNetworkInfo = { navController.navigate(Screen.NetworkInfo.route) },
                onNavigateToChangePassword = {
                    navController.navigate(Screen.ChangePassword.route)
                },
                onOpenLegalDocument = { type ->
                    navController.navigate(Screen.LegalDocument.createRoute(type))
                },
                onOpenLegalPdf = openLegalPdf,
            )
        }

        composable(Screen.ChangePassword.route) {
            ChangePasswordScreen(
                onNavigateBack = { navController.popBackStack() },
            )
        }

        composable(
            route = Screen.LegalDocument.route,
            arguments = listOf(
                navArgument(NavArgs.LEGAL_DOC) { type = NavType.StringType },
            ),
        ) { backStackEntry ->
            val docType = backStackEntry.arguments
                ?.getString(NavArgs.LEGAL_DOC)
                ?.let { LegalDocumentType.fromRouteArg(it) }
            if (docType != null) {
                LegalDocumentScreen(
                    document = docType,
                    onNavigateBack = { navController.popBackStack() },
                )
            }
        }

        composable(
            route = Screen.LegalPdf.route,
            arguments = listOf(
                navArgument(NavArgs.LEGAL_PDF) { type = NavType.StringType },
            ),
        ) { backStackEntry ->
            val pdfAsset = backStackEntry.arguments
                ?.getString(NavArgs.LEGAL_PDF)
                ?.let { LegalPdfAsset.fromAnnotation(it) }
            if (pdfAsset != null) {
                LegalPdfScreen(
                    asset = pdfAsset,
                    onNavigateBack = { navController.popBackStack() },
                )
            }
        }
        
        // Help & About
        composable(Screen.Help.route) {
            HelpScreen(onNavigateBack = { navController.popBackStack() })
        }
        composable(Screen.NetworkInfo.route) {
            NetworkInfoScreen(
                onNavigateBack = { navController.popBackStack() },
            )
        }
        composable(Screen.About.route) {
            AboutScreen(onNavigateBack = { navController.popBackStack() })
        }
        
        // Shop
        composable(Screen.Shop.route) {
            ShopScreen(
                onNavigateBack = { navController.popBackStack() },
                onOpenPurchaseHistory = { navController.navigate(Screen.PurchaseHistory.route) },
                onNavigateToPayment = { paymentId ->
                    navController.navigate(Screen.PaymentPending.createRoute(paymentId))
                },
                onOpenLegalDocument = { type ->
                    navController.navigate(Screen.LegalDocument.createRoute(type))
                },
                onOpenLegalPdf = openLegalPdf,
                onNavigateToContractData = {
                    navController.navigate(Screen.ContractData.createRoute(true))
                },
                consumeContractSaved = { navController.consumeContractDataSaved() },
            )
        }
        
        // Clubs list
        composable(Screen.Clubs.route) {
            ClubsScreen(
                onNavigateBack = { navController.popBackStack() },
                onClubClick = { clubId -> navController.navigate(Screen.ClubDetails.createRoute(clubId)) }
            )
        }

        // Club Info (single club)
        composable(Screen.ClubInfo.route) {
            ClubInfoScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }

        // Club Details (by id)
        composable(
            route = Screen.ClubDetails.route,
            arguments = listOf(navArgument(NavArgs.CLUB_ID) { type = NavType.StringType })
        ) {
            ClubInfoScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
        
        // Trainers
        composable(Screen.Trainers.route) {
            TrainersScreen(
                onNavigateBack = { navController.popBackStack() },
                onTrainerClick = { trainerId ->
                    navController.navigate(Screen.TrainerDetails.createRoute(trainerId))
                }
            )
        }

        composable(
            route = Screen.TrainerDetails.route,
            arguments = listOf(navArgument(NavArgs.TRAINER_ID) { type = NavType.StringType })
        ) {
            TrainerDetailsScreen(
                onNavigateBack = { navController.popBackStack() },
            )
        }

        // Personal Training
        composable(Screen.PersonalTraining.route) {
            PersonalTrainingScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
        
        // Guest pass
        composable(Screen.GuestPass.route) {
            GuestPassScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }

        // Documents
        composable(Screen.Documents.route) {
            DocumentsScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }

        // Purchase history
        composable(Screen.PurchaseHistory.route) {
            PurchaseHistoryScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }

        composable(Screen.HallVisits.route) {
            HallVisitsScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }

        // Training diary
        composable(Screen.TrainingDiary.route) {
            TrainingDiaryScreen(
                onNavigateBack = { navController.popBackStack() }
            )
        }
    }
}

private fun NavHostController.consumeContractDataSaved(): Boolean {
    val handle = currentBackStackEntry?.savedStateHandle ?: return false
    val saved = handle.get<Boolean>(Screen.ContractData.SAVED_RESULT_KEY) == true
    if (saved) handle[Screen.ContractData.SAVED_RESULT_KEY] = false
    return saved
}
