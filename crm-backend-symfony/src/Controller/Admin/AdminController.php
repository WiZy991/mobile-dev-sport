<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Entity\Product;
use App\Entity\Lead;
use App\Entity\Task;
use App\Entity\Sale;
use App\Entity\ClientNote;
use App\Entity\Document;
use App\Entity\PromoCode;
use App\Entity\SubscriptionPlan;
use App\Entity\Subscription;
use App\Entity\Training;
use App\Entity\Trainer;
use App\Entity\Booking;
use App\Entity\AccessLog;
use App\Entity\AccessAlarm;
use App\Entity\Feedback;
use App\Entity\Payment;
use App\Entity\PushToken;
use App\Entity\Tag;
use App\Entity\ClientGroup;
use App\Entity\Club;
use App\Entity\LeadNote;
use App\Entity\Expense;
use App\Entity\Promotion;
use App\Entity\StaffUser;
use App\Entity\SupportTicket;
use App\Service\Admin\AdminMenuBuilder;
use App\Service\Admin\ClientImportService;
use App\Service\Admin\OnboardingQuestCatalog;
use App\Service\Admin\SubscriptionPlanCatalog;
use App\Service\Admin\SubscriptionPlanDeletionService;
use App\Service\Lead\LeadIngestionService;
use App\Service\Lead\LeadSource;
use App\Service\Notification\PromoBroadcastNotifier;
use App\Service\Notification\TrainingScheduleNotifier;
use App\Service\Api\SubscriptionFreezePolicy;
use App\Service\Api\SubscriptionFreezeService;
use App\Service\Api\SubscriptionLifecycleService;
use App\Service\Api\SubscriptionQueueService;
use App\Service\Admin\ClubModuleRegistry;
use App\Service\Admin\ClubSettingsStore;
use App\Service\Admin\ClubSocialLinks;
use App\Service\Admin\SalePaymentMethodCatalog;
use App\Service\ClubTimezone;
use App\Service\Security\PassportAccessPolicy;
use App\Service\Integration\PercoWebClient;
use App\Service\Reports\AccessLogStaffLinker;
use App\Service\Reports\OccupancyService;
use App\Service\Reports\VisitPeriodResolver;
use App\Service\Reports\VisitReportService;
use App\Service\Reports\VisitSessionResolver;
use App\Service\Staff\StaffClubRentalService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Annotation\Route;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

#[Route('/admin')]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AdminMenuBuilder $adminMenuBuilder,
        private readonly PercoWebClient $percoWebClient,
        private readonly ClientImportService $clientImportService,
        private readonly OccupancyService $occupancy,
        private readonly AccessLogStaffLinker $accessLogStaffLinker,
        private readonly VisitSessionResolver $visitSessions,
        private readonly VisitPeriodResolver $visitPeriodResolver,
        private readonly VisitReportService $visitReport,
        private readonly PassportAccessPolicy $passportAccess,
        private readonly SubscriptionFreezePolicy $freezePolicy,
        private readonly SubscriptionFreezeService $freezeService,
        private readonly SubscriptionLifecycleService $lifecycleService,
        private readonly SubscriptionQueueService $subscriptionQueue,
        private readonly ClubModuleRegistry $clubModules,
        private readonly ClubSettingsStore $clubSettings,
        private readonly SubscriptionPlanCatalog $planCatalog,
        private readonly SubscriptionPlanDeletionService $planDeletionService,
        private readonly LeadIngestionService $leadIngestion,
        private readonly OnboardingQuestCatalog $onboardingQuestCatalog,
        private readonly TrainingScheduleNotifier $trainingScheduleNotifier,
        private readonly PromoBroadcastNotifier $promoBroadcastNotifier,
        private readonly StaffClubRentalService $staffClubRental,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly \App\Service\Payment\SingleVisitPurchasePolicy $singleVisitPurchasePolicy,
    ) {}

    private function buildMenu(): array
    {
        return $this->adminMenuBuilder->buildFor($this->getUser());
    }

    private function redirectToSchedulePreservingDate(Request $request): Response
    {
        $url = $this->generateUrl('admin_section', ['section' => 'schedule']);
        $d = $request->request->get('redirect_date');
        if ($d !== null && $d !== '') {
            $url .= '?date=' . rawurlencode((string) $d);
        }

        return $this->redirect($url);
    }

    private function redirectToBookingsPreservingDate(Request $request): Response
    {
        $url = $this->generateUrl('admin_section', ['section' => 'bookings']);
        $d = $request->request->get('redirect_date');
        if ($d !== null && $d !== '') {
            $url .= '?date=' . rawurlencode((string) $d);
        }

        return $this->redirect($url);
    }

    #[Route('/search', name: 'admin_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $menu = $this->buildMenu();
        $results = ['clients' => [], 'leads' => [], 'tasks' => []];

        if (mb_strlen($q) >= 2) {
            $qLike = '%' . $q . '%';
            $results['clients'] = $this->em->createQueryBuilder()
                ->select('u')
                ->from(User::class, 'u')
                ->where('u.name LIKE :q OR u.phone LIKE :q OR u.email LIKE :q')
                ->setParameter('q', $qLike)
                ->orderBy('u.name', 'ASC')
                ->setMaxResults(15)
                ->getQuery()->getResult();

            $results['leads'] = $this->em->createQueryBuilder()
                ->select('l')
                ->from(Lead::class, 'l')
                ->where('l.name LIKE :q OR l.phone LIKE :q OR l.email LIKE :q')
                ->setParameter('q', $qLike)
                ->orderBy('l.id', 'DESC')
                ->setMaxResults(15)
                ->getQuery()->getResult();

            $results['tasks'] = $this->em->createQueryBuilder()
                ->select('t')
                ->from(Task::class, 't')
                ->leftJoin('t.client', 'c')
                ->where('t.title LIKE :q OR c.name LIKE :q')
                ->setParameter('q', $qLike)
                ->orderBy('t.id', 'DESC')
                ->setMaxResults(15)
                ->getQuery()->getResult();
        }

        return $this->render('admin/search.html.twig', [
            'menu' => $menu,
            'current' => null,
            'q' => $q,
            'results' => $results,
        ]);
    }

    #[Route('', name: 'admin_dashboard', methods: ['GET'])]
    public function dashboard(): Response
    {
        $clientsCount = $this->em->getRepository(User::class)->count([]);
        $leadsCount = $this->em->getRepository(Lead::class)->count(['status' => 'new']);
        $leadsCount += $this->em->getRepository(Lead::class)->count(['status' => 'trial_scheduled']);
        $leadsCount += $this->em->getRepository(Lead::class)->count(['status' => 'trial_visited']);

        $todayStart = new \DateTimeImmutable('today');
        $todayEnd = $todayStart->modify('+1 day');

        // Тренировки сегодня по полю startAt
        $trainingsToday = $this->em->getRepository(Training::class)->count([
            // count по диапазону в Doctrine не так просто через count(), поэтому сделаем через DQL ниже при необходимости
        ]);

        $qbTrainings = $this->em->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(Training::class, 't')
            ->where('t.startAt >= :start')
            ->andWhere('t.startAt < :end')
            ->setParameter('start', $todayStart)
            ->setParameter('end', $todayEnd);
        $trainingsToday = (int) $qbTrainings->getQuery()->getSingleScalarResult();

        // Выручка за день по продажам
        $qbRevenue = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(s.total), 0)')
            ->from(Sale::class, 's')
            ->where('s.createdAt >= :start')
            ->andWhere('s.createdAt < :end')
            ->setParameter('start', $todayStart)
            ->setParameter('end', $todayEnd);
        $revenueToday = (float) $qbRevenue->getQuery()->getSingleScalarResult();

        // Только входы: выход — отдельное событие, не второе «посещение».
        $visitsToday = (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(AccessLog::class, 'a')
            ->where('a.result = :result')
            ->andWhere('a.eventType = :eventType')
            ->andWhere('a.createdAt >= :start')
            ->andWhere('a.createdAt < :end')
            ->setParameter('result', 'granted')
            ->setParameter('eventType', 'entry')
            ->setParameter('start', $todayStart)
            ->setParameter('end', $todayEnd)
            ->getQuery()->getSingleScalarResult();

        $monthStart = $todayStart->modify('first day of this month');
        $monthEnd = $monthStart->modify('last day of this month')->modify('+1 day');
        $revenueMonth = (float) $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(s.total), 0)')
            ->from(Sale::class, 's')
            ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
            ->setParameter('start', $monthStart)->setParameter('end', $monthEnd)
            ->getQuery()->getSingleScalarResult();

        $funnelLeads = [
            'new' => $this->em->getRepository(Lead::class)->count(['status' => 'new']),
            'converted' => $this->em->getRepository(Lead::class)->count(['status' => 'converted']),
        ];

        // Открытые и в работе задачи
        $tasks = $this->em->createQueryBuilder()
            ->select('t', 'tc')
            ->from(Task::class, 't')
            ->leftJoin('t.client', 'tc')
            ->where('t.status IN (:statuses)')
            ->setParameter('statuses', ['open', 'in_progress'])
            ->orderBy('t.dueAt', 'ASC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults(10)
            ->getQuery()->getResult();

        // Ближайшие тренировки (сегодня + завтра)
        $tomorrowEnd = $todayStart->modify('+2 days');
        $upcomingTrainings = $this->em->createQueryBuilder()
            ->select('t')
            ->from(Training::class, 't')
            ->where('t.startAt >= :start')
            ->andWhere('t.startAt < :end')
            ->setParameter('start', $todayStart)
            ->setParameter('end', $tomorrowEnd)
            ->orderBy('t.startAt', 'ASC')
            ->setMaxResults(10)
            ->getQuery()->getResult();

        $products = $this->em->getRepository(Product::class)->findBy(['isActive' => true], ['name' => 'ASC']);

        return $this->render('admin/dashboard.html.twig', [
            'menu' => $this->buildMenu(),
            'current' => 'dashboard',
            'stats' => [
                'clients' => $clientsCount,
                'leads' => $leadsCount,
                'trainingsToday' => $trainingsToday,
                'visitsToday' => $visitsToday,
                'currentlyInside' => $this->occupancy->countCurrentlyInside(),
                'revenueToday' => $revenueToday,
                'revenueMonth' => $revenueMonth,
            ],
            'funnelLeads' => $funnelLeads,
            'tasks' => $tasks,
            'upcomingTrainings' => $upcomingTrainings,
            'products' => $products,
        ]);
    }

    #[Route('/clients/search-json', name: 'admin_clients_search_json', priority: 10, methods: ['GET'])]
    public function searchClientsJson(Request $request): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->json(['items' => []]);
        }

        $qLike = '%' . $q . '%';
        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.name LIKE :q OR u.phone LIKE :q OR u.email LIKE :q')
            ->setParameter('q', $qLike)
            ->orderBy('u.name', 'ASC')
            ->setMaxResults(30)
            ->getQuery()
            ->getResult();

        $items = [];
        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'name' => $user->getName(),
                'phone' => $user->getPhone(),
                'ready' => $user->hasRequiredDataForSubscription(),
                'label' => sprintf(
                    '%s (%s)%s',
                    $user->getName(),
                    $user->getPhone() ?: '—',
                    $user->hasRequiredDataForSubscription() ? '' : ' [данные не заполнены]'
                ),
            ];
        }

        return $this->json(['items' => $items]);
    }

    #[Route('/clients/new', name: 'admin_client_new', methods: ['GET', 'POST'])]
    public function clientNew(Request $request): Response
    {
        $menu = $this->buildMenu();

        if ($request->isMethod('POST')) {
            $email = mb_strtolower(trim((string) $request->request->get('email', '')));
            $request->request->set('email', $email);
            $existing = $this->findOtherUserByEmail($email);
            if ($existing) {
                $this->addFlash('danger', 'Клиент с таким email уже существует (ID ' . $existing->getId() . ').');
                $allTags = $this->em->getRepository(Tag::class)->findBy([], ['name' => 'ASC']);
                $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
                $allClientGroups = $this->em->getRepository(ClientGroup::class)->findBy([], ['name' => 'ASC']);

                return $this->render('admin/client_new.html.twig', [
                    'menu' => $menu,
                    'current' => 'clients',
                    'allTags' => $allTags,
                    'allClubs' => $allClubs,
                    'allClientGroups' => $allClientGroups,
                    'formData' => $request->request->all(),
                ]);
            }

            $user = $this->createOrUpdateUserFromRequest(new User(), $request);
            $this->em->persist($user);
            $this->em->flush();

            $this->addFlash('success', 'Клиент создан.' . (!$user->hasRequiredDataForSubscription() ? ' Заполните паспортные данные для выдачи абонемента.' : ''));

            return $this->redirectToRoute('admin_client_show', ['id' => $user->getId()]);
        }

        $allTags = $this->em->getRepository(Tag::class)->findBy([], ['name' => 'ASC']);
        $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
        $allClientGroups = $this->em->getRepository(ClientGroup::class)->findBy([], ['name' => 'ASC']);
        return $this->render('admin/client_new.html.twig', [
            'menu' => $menu,
            'current' => 'clients',
            'allTags' => $allTags,
            'allClubs' => $allClubs,
            'allClientGroups' => $allClientGroups,
        ]);
    }

    #[Route('/clients/import', name: 'admin_clients_import', priority: 10, methods: ['GET', 'POST'])]
    public function clientsImport(Request $request): Response
    {
        $menu = $this->buildMenu();

        if ($request->isMethod('POST')) {
            $file = $request->files->get('import_file');
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $this->addFlash('danger', 'Выберите файл .csv, .xlsx или .xls.');

                return $this->render('admin/client_import.html.twig', [
                    'menu' => $menu,
                    'current' => 'clients',
                ]);
            }

            $updateExisting = $request->request->getBoolean('update_existing');
            $datesOnly = $request->request->getBoolean('dates_only');

            try {
                $result = $this->clientImportService->import($file, $updateExisting, $datesOnly);
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());

                return $this->render('admin/client_import.html.twig', [
                    'menu' => $menu,
                    'current' => 'clients',
                ]);
            } catch (\Throwable $e) {
                $this->addFlash('danger', 'Ошибка чтения файла: ' . $e->getMessage());

                return $this->render('admin/client_import.html.twig', [
                    'menu' => $menu,
                    'current' => 'clients',
                ]);
            }

            $msg = sprintf(
                'Импорт: клиенты — создано %d, обновлено %d; абонементы — создано %d, обновлено %d; записи на тренировки — создано %d, обновлено %d; пропусков строк: %d.',
                $result->clientsCreated,
                $result->clientsUpdated,
                $result->subscriptionsCreated,
                $result->subscriptionsUpdated,
                $result->bookingsCreated,
                $result->bookingsUpdated,
                $result->skipped
            );
            $this->addFlash('success', $msg);
            foreach (array_slice($result->errors, 0, 25) as $err) {
                $this->addFlash('warning', $err);
            }
            if (count($result->errors) > 25) {
                $this->addFlash('warning', '… и ещё ' . (count($result->errors) - 25) . ' сообщений.');
            }

            return $this->redirectToRoute('admin_section', ['section' => 'clients']);
        }

        return $this->render('admin/client_import.html.twig', [
            'menu' => $menu,
            'current' => 'clients',
        ]);
    }

    /**
     * Другой клиент с тем же email (без учёта регистра), либо null.
     */
    private function findOtherUserByEmail(string $email, ?int $excludeUserId = null): ?User
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        $qb = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('LOWER(u.email) = :email')
            ->setParameter('email', $email)
            ->setMaxResults(1);

        if ($excludeUserId !== null && $excludeUserId > 0) {
            $qb->andWhere('u.id != :excludeId')->setParameter('excludeId', $excludeUserId);
        }

        /** @var User|null $found */
        $found = $qb->getQuery()->getOneOrNullResult();

        return $found;
    }

    private function createOrUpdateUserFromRequest(User $user, Request $request): User
    {
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $user->setName(trim((string) $request->request->get('name')))
            ->setPhone(trim((string) $request->request->get('phone')))
            ->setEmail($email)
            ->setBonusPoints(max(0, (int) $request->request->get('bonus_points', 0)))
            ->setGender($request->request->get('gender') ?: null);

        $dob = $request->request->get('date_of_birth');
        $user->setDateOfBirth($dob ? new \DateTimeImmutable($dob) : null);
        $user->setPlaceOfBirth($request->request->get('place_of_birth') ?: null);

        $user->setPassportSeries($request->request->get('passport_series') ?: null);
        $user->setPassportNumber($request->request->get('passport_number') ?: null);
        $user->setPassportIssuedBy($request->request->get('passport_issued_by') ?: null);
        $pid = $request->request->get('passport_issue_date');
        $user->setPassportIssueDate($pid ? new \DateTimeImmutable($pid) : null);
        $user->setPassportDepartmentCode($request->request->get('passport_department_code') ?: null);
        $user->setRegistrationAddress($request->request->get('registration_address') ?: null);
        $user->setEmergencyContact($request->request->get('emergency_contact') ?: null);

        // Теги (если таблицы есть)
        try {
            $tagIdsRaw = $request->request->get('tag_ids');
            $tagIds = is_array($tagIdsRaw) ? $tagIdsRaw : ($tagIdsRaw ? [$tagIdsRaw] : []);
            $tagIds = array_filter(array_map('intval', $tagIds));
            $user->clearTags();
            if (!empty($tagIds)) {
                foreach ($this->em->getRepository(Tag::class)->findBy(['id' => $tagIds]) as $tag) {
                    $user->addTag($tag);
                }
            }
        } catch (\Throwable $e) {
            // Таблицы тегов могут отсутствовать — пропускаем
        }

        try {
            $groupIdRaw = $request->request->get('client_group_id');
            $groupId = ($groupIdRaw !== null && $groupIdRaw !== '') ? (int) $groupIdRaw : 0;
            if ($groupId > 0) {
                $group = $this->em->getRepository(ClientGroup::class)->find($groupId);
                $user->setClientGroup($group instanceof ClientGroup ? $group : null);
            } else {
                $user->setClientGroup(null);
            }
        } catch (\Throwable $e) {
            // Таблица групп может отсутствовать до миграции
        }

        $clubIdRaw = $request->request->get('club_id');
        $clubId = ($clubIdRaw !== null && $clubIdRaw !== '') ? (int) $clubIdRaw : 0;
        if ($clubId > 0) {
            $club = $this->em->getRepository(Club::class)->find($clubId);
            $user->setClub($club instanceof Club ? $club : null);
        } else {
            $user->setClub(null);
        }

        return $user;
    }

    /**
     * Общий QueryBuilder фильтров клиентов (без SELECT/ORDER — вызывающий задаёт).
     */
    private function applyClientListFilters(\Doctrine\ORM\QueryBuilder $qb, Request $request): \Doctrine\ORM\QueryBuilder
    {
        $search = trim((string) $request->query->get('q', ''));
        $tagId = $request->query->get('tag_id') ? (int) $request->query->get('tag_id') : null;
        $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
        $subscriptionFilter = trim((string) $request->query->get('subscription', ''));

        if ($tagId !== null && $tagId > 0) {
            $qb->andWhere('tag.id = :tagId')->setParameter('tagId', $tagId);
        }
        if ($clubId !== null && $clubId > 0) {
            $qb->andWhere('IDENTITY(u.club) = :clubId')->setParameter('clubId', $clubId);
        }
        if ($search !== '') {
            $qb->andWhere('LOWER(u.name) LIKE :q OR LOWER(u.email) LIKE :q OR u.phone LIKE :qPhone')
                ->setParameter('q', '%' . mb_strtolower($search) . '%')
                ->setParameter('qPhone', '%' . $search . '%');
        }

        $today = new \DateTimeImmutable('today');
        if ($subscriptionFilter === 'none') {
            $qb->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\Subscription sNone WHERE sNone.user = u)');
        } elseif ($subscriptionFilter === 'any') {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\Subscription sAny WHERE sAny.user = u)');
        } elseif ($subscriptionFilter === 'active') {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM App\Entity\Subscription sAct
                    WHERE sAct.user = u
                      AND sAct.status = :activeStatus
                      AND sAct.startDate <= :today
                      AND (sAct.endDate IS NULL OR sAct.endDate >= :today))'
            )
                ->setParameter('activeStatus', 'active')
                ->setParameter('today', $today);
        } elseif ($subscriptionFilter === 'frozen') {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\Subscription sFr WHERE sFr.user = u AND sFr.status = :frozenStatus)')
                ->setParameter('frozenStatus', 'frozen');
        } elseif ($subscriptionFilter === 'expired') {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM App\Entity\Subscription sExp WHERE sExp.user = u)
                 AND NOT EXISTS (SELECT 1 FROM App\Entity\Subscription sLive
                    WHERE sLive.user = u
                      AND (
                        (sLive.status = :activeStatus AND sLive.startDate <= :today AND (sLive.endDate IS NULL OR sLive.endDate >= :today))
                        OR sLive.status = :frozenStatus
                      ))'
            )
                ->setParameter('activeStatus', 'active')
                ->setParameter('frozenStatus', 'frozen')
                ->setParameter('today', $today);
        } elseif (str_starts_with($subscriptionFilter, 'plan:')) {
            $planId = (int) substr($subscriptionFilter, 5);
            if ($planId > 0) {
                $qb->andWhere(
                    'EXISTS (SELECT 1 FROM App\Entity\Subscription sPlan WHERE sPlan.user = u AND IDENTITY(sPlan.plan) = :planId)'
                )->setParameter('planId', $planId);
            }
        }

        return $qb;
    }

    /**
     * @return User[]
     */
    private function buildFilteredClientsList(Request $request, ?int $limit = null, ?int $offset = null): array
    {
        // Сначала только ID — иначе DISTINCT + join tags + LIMIT ломает пагинацию.
        // MySQL: ORDER BY name несовместим с SELECT DISTINCT id — группируем по id+name.
        $idQb = $this->em->createQueryBuilder()
            ->select('u.id')
            ->from(User::class, 'u')
            ->leftJoin('u.tags', 'tag')
            ->groupBy('u.id')
            ->addGroupBy('u.name')
            ->orderBy('u.name', 'ASC')
            ->addOrderBy('u.id', 'ASC');
        $this->applyClientListFilters($idQb, $request);
        if ($limit !== null) {
            $idQb->setMaxResults($limit);
        }
        if ($offset !== null) {
            $idQb->setFirstResult($offset);
        }
        $ids = array_map('intval', $idQb->getQuery()->getSingleColumnResult());
        if ($ids === []) {
            return [];
        }

        /** @var list<User> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('u', 'club', 'tag')
            ->from(User::class, 'u')
            ->leftJoin('u.club', 'club')
            ->leftJoin('u.tags', 'tag')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($rows as $user) {
            if ($user instanceof User && $user->getId() !== null) {
                $byId[$user->getId()] = $user;
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    private function countFilteredClients(Request $request): int
    {
        $qb = $this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT u.id)')
            ->from(User::class, 'u')
            ->leftJoin('u.tags', 'tag');

        $this->applyClientListFilters($qb, $request);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<User> $clients
     * @return array<int, array{label: string, status: string, plan_name: string, plan_type: string, visits: ?string, start: ?string, end: ?string}>
     */
    private function buildClientSubscriptionSummaries(array $clients): array
    {
        if ($clients === []) {
            return [];
        }

        $ids = array_values(array_filter(array_map(
            static fn (User $u) => $u->getId(),
            $clients
        )));
        if ($ids === []) {
            return [];
        }

        /** @var list<Subscription> $subs */
        $subs = $this->em->createQueryBuilder()
            ->select('s', 'p')
            ->from(Subscription::class, 's')
            ->join('s.plan', 'p')
            ->join('s.user', 'u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();

        $today = new \DateTimeImmutable('today');
        /** @var array<int, array{score: int, id: int, data: array{label: string, status: string, plan_name: string, plan_type: string, visits: ?string, start: ?string, end: ?string}}> $byUser */
        $byUser = [];
        foreach ($subs as $sub) {
            if (!$sub instanceof Subscription) {
                continue;
            }
            $uid = $sub->getUser()->getId();
            if ($uid === null) {
                continue;
            }
            $plan = $sub->getPlan();
            $planName = $plan->getName();
            $typeLabel = match ($plan->getType()) {
                'limited' => 'по посещениям',
                'personal' => 'персональный',
                default => 'безлимит',
            };

            $visitsLabel = null;
            if ($sub->getVisitsTotal() !== null) {
                $visitsLabel = ($sub->getVisitsUsed() ?? 0) . ' / ' . $sub->getVisitsTotal() . ' пос.';
            } elseif ($plan->getVisitsCount() !== null) {
                $visitsLabel = $plan->getVisitsCount() . ' пос.';
            }

            if ($sub->isEffectiveActiveOn($today)) {
                $status = 'active';
                $score = 400;
            } elseif ($sub->getStatus() === 'frozen') {
                $status = 'frozen';
                $score = 300;
            } elseif ($sub->getStatus() === 'active' && $sub->getStartDate() > $today) {
                $status = 'pending';
                $score = 200;
            } elseif ($sub->getStatus() === 'cancelled') {
                $status = 'cancelled';
                $score = 50;
            } else {
                $status = 'expired';
                $score = 100;
            }

            $subId = $sub->getId() ?? 0;
            $candidate = [
                'score' => $score,
                'id' => $subId,
                'data' => [
                    'label' => $planName,
                    'status' => $status,
                    'plan_name' => $planName,
                    'plan_type' => $typeLabel,
                    'visits' => $visitsLabel,
                    'start' => $sub->getStartDate()->format('d.m.Y'),
                    'end' => $sub->getEndDate()?->format('d.m.Y'),
                ],
            ];
            if (!isset($byUser[$uid])
                || $candidate['score'] > $byUser[$uid]['score']
                || ($candidate['score'] === $byUser[$uid]['score'] && $candidate['id'] > $byUser[$uid]['id'])
            ) {
                $byUser[$uid] = $candidate;
            }
        }

        $out = [];
        foreach ($byUser as $uid => $row) {
            $out[$uid] = $row['data'];
        }

        return $out;
    }

    private function countClientsWithoutSubscription(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->where('NOT EXISTS (SELECT 1 FROM App\Entity\Subscription s WHERE s.user = u)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function clientTagNamesJoined(User $u): string
    {
        $names = [];
        foreach ($u->getTags() as $t) {
            $names[] = $t->getName();
        }

        return $names !== [] ? implode(', ', $names) : '—';
    }

    #[Route('/trainers/{id}', name: 'admin_trainer_show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function showTrainer(int $id): Response
    {
        $menu = $this->buildMenu();
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer instanceof Trainer) {
            throw $this->createNotFoundException();
        }

        $staff = $this->findStaffUserForTrainer($trainer);
        $rentals = $staff instanceof StaffUser ? $this->staffClubRental->rentalsForStaff($staff) : [];
        $trainings = $this->em->getRepository(Training::class)->findBy(
            ['trainer' => $trainer],
            ['startAt' => 'DESC'],
            50
        );

        $activities = [];
        foreach ($trainings as $training) {
            $activities[] = ['type' => 'training', 'entity' => $training, 'date' => $training->getStartAt()];
        }
        if ($staff instanceof StaffUser) {
            $accessLogs = $this->em->createQueryBuilder()
                ->select('a')
                ->from(AccessLog::class, 'a')
                ->where('a.staffUser = :staff')->andWhere('a.result = :result')
                ->setParameter('staff', $staff)->setParameter('result', 'granted')
                ->orderBy('a.id', 'DESC')
                ->setMaxResults(400)
                ->getQuery()->getResult();
            foreach ($this->visitSessions->sessionsFromLogs($accessLogs) as $session) {
                $activities[] = ['type' => 'visit', 'entity' => $session, 'date' => $session['date']];
            }
        }
        usort($activities, static fn ($a, $b) => $b['date'] <=> $a['date']);
        $activities = array_slice($activities, 0, 300);

        return $this->render('admin/trainer_show.html.twig', [
            'menu' => $menu,
            'current' => 'trainers',
            'trainer' => $trainer,
            'staff' => $staff,
            'rentals' => $rentals,
            'trainings' => $trainings,
            'activities' => $activities,
            'isCurrentlyInside' => $staff instanceof StaffUser && $this->occupancy->isStaffCurrentlyInside($staff),
        ]);
    }

    #[Route('/clients/{id}', name: 'admin_client_show', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function showClient(int $id): Response
    {
        $menu = $this->buildMenu();

        $client = $this->em->getRepository(User::class)->find($id);
        if (!$client) {
            throw $this->createNotFoundException();
        }

        $subscriptions = $this->em->getRepository(Subscription::class)->findBy(
            ['user' => $client],
            ['id' => 'DESC']
        );
        $expired = false;
        foreach ($subscriptions as $sub) {
            if ($this->lifecycleService->cancelIfVisitsExhausted($sub) || $this->lifecycleService->expireIfPastEndDate($sub)) {
                $expired = true;
            }
        }
        if ($expired) {
            $this->em->flush();
        }
        $bookings = $this->em->getRepository(Booking::class)->findBy(
            ['user' => $client],
            ['id' => 'DESC']
        );
        $sales = $this->em->getRepository(Sale::class)->findBy(
            ['user' => $client],
            ['id' => 'DESC']
        );
        $clientTasks = $this->em->getRepository(Task::class)->findBy(
            ['client' => $client],
            ['dueAt' => 'ASC', 'id' => 'DESC'],
            20
        );
        $clientNotes = $this->em->getRepository(ClientNote::class)->findBy(
            ['client' => $client],
            ['createdAt' => 'DESC'],
            50
        );

        $lastAccess = $this->em->createQueryBuilder()
            ->select('a')
            ->from(AccessLog::class, 'a')
            ->where('a.user = :user')->andWhere('a.result = :result')
            ->andWhere('a.eventType = :entry')
            ->setParameter('user', $client)->setParameter('result', 'granted')
            ->setParameter('entry', 'entry')
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        $pushTokenCount = (int) $this->em->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(\App\Entity\PushToken::class, 'p')
            ->where('p.user = :user')
            ->setParameter('user', $client)
            ->getQuery()->getSingleScalarResult();

        $today = new \DateTimeImmutable('today');
        $activeSubsCount = 0;
        foreach ($subscriptions as $s) {
            if ($s->isEffectiveActiveOn($today)) {
                ++$activeSubsCount;
            }
        }

        // Лента активности — объединённая хронология
        $activities = [];
        foreach ($subscriptions as $s) {
            $activities[] = ['type' => 'subscription', 'entity' => $s, 'date' => $s->getStartDate()->setTime(12, 0)];
        }
        foreach ($sales as $s) {
            $activities[] = ['type' => 'sale', 'entity' => $s, 'date' => $s->getCreatedAt()];
        }
        foreach ($bookings as $b) {
            $activities[] = ['type' => 'booking', 'entity' => $b, 'date' => $b->getBookedAt()];
        }
        foreach ($clientTasks as $t) {
            $activities[] = ['type' => 'task', 'entity' => $t, 'date' => $t->getDueAt() ?? $t->getCreatedAt()];
        }
        foreach ($clientNotes as $n) {
            $activities[] = ['type' => 'note', 'entity' => $n, 'date' => $n->getCreatedAt()];
        }
        $accessLogs = $this->em->createQueryBuilder()
            ->select('a')
            ->from(AccessLog::class, 'a')
            ->where('a.user = :user')->andWhere('a.result = :result')
            ->setParameter('user', $client)->setParameter('result', 'granted')
            ->orderBy('a.id', 'DESC')
            ->setMaxResults(400)
            ->getQuery()->getResult();
        foreach ($this->visitSessions->sessionsFromLogs($accessLogs) as $session) {
            $activities[] = ['type' => 'visit', 'entity' => $session, 'date' => $session['date']];
        }
        usort($activities, fn ($a, $b) => $b['date'] <=> $a['date']);
        $activities = array_slice($activities, 0, 300);

        $allTags = $this->em->getRepository(Tag::class)->findBy([], ['name' => 'ASC']);
        $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
        $allClientGroups = $this->em->getRepository(ClientGroup::class)->findBy([], ['name' => 'ASC']);
        $subscriptionPlans = $this->planCatalog->sortForDisplay(
            $this->em->getRepository(SubscriptionPlan::class)->findAll()
        );

        return $this->render('admin/client_show.html.twig', [
            'menu' => $menu,
            'current' => 'clients',
            'client' => $client,
            'can_view_passport' => $this->passportAccess->canViewPassportDetails($this->getUser()),
            'subscriptions' => $subscriptions,
            'subscriptionPlans' => $subscriptionPlans,
            'bookings' => $bookings,
            'sales' => $sales,
            'clientTasks' => $clientTasks,
            'clientNotes' => $clientNotes,
            'lastAccess' => $lastAccess,
            'pushTokenCount' => $pushTokenCount,
            'activeSubsCount' => $activeSubsCount,
            'activities' => $activities,
            'allTags' => $allTags,
            'allClubs' => $allClubs,
            'allClientGroups' => $allClientGroups,
            'isCurrentlyInside' => $this->occupancy->isUserCurrentlyInside($client),
        ]);
    }

    #[Route('/clients/{id}/notes', name: 'admin_note_new', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function addClientNote(int $id, Request $request): Response
    {
        $client = $this->em->getRepository(User::class)->find($id);
        if (!$client) {
            throw $this->createNotFoundException();
        }
        $text = trim((string) $request->request->get('text'));
        if ($text !== '') {
            $note = (new ClientNote())->setClient($client)->setText($text);
            $this->em->persist($note);
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_client_show', ['id' => $id]);
    }

    #[Route('/tags/new', name: 'admin_tag_new', methods: ['POST'])]
    public function createTag(Request $request): Response
    {
        $name = trim((string) $request->request->get('name'));
        if ($name !== '') {
            $tag = (new Tag())->setName($name)->setColor($request->request->get('color') ?: '#6c757d');
            $this->em->persist($tag);
            $this->em->flush();
            $this->addFlash('success', 'Тег «' . $name . '» создан.');
        }
        return $this->redirectToRoute('admin_section', ['section' => 'tags']);
    }

    #[Route('/expenses/new', name: 'admin_expense_new', methods: ['POST'])]
    public function createExpense(Request $request): Response
    {
        $desc = trim((string) $request->request->get('description'));
        $amount = (float) $request->request->get('amount', 0);
        $dateRaw = $request->request->get('date');
        $date = $dateRaw ? new \DateTimeImmutable($dateRaw) : new \DateTimeImmutable();
        if ($desc !== '' && $amount > 0) {
            $expense = (new Expense())->setDescription($desc)->setAmount($amount)->setDate($date)
                ->setCategory($request->request->get('category') ?: null);
            $this->em->persist($expense);
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'finance']);
    }

    #[Route('/expenses/{id}/delete', name: 'admin_expense_delete', methods: ['POST'])]
    public function deleteExpense(int $id): Response
    {
        $expense = $this->em->getRepository(Expense::class)->find($id);
        if ($expense) {
            $this->em->remove($expense);
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'finance']);
    }

    #[Route('/tags/{id}/delete', name: 'admin_tag_delete', methods: ['POST'])]
    public function deleteTag(int $id): Response
    {
        $tag = $this->em->getRepository(Tag::class)->find($id);
        if ($tag) {
            $this->em->remove($tag);
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'tags']);
    }

    #[Route('/client-groups/new', name: 'admin_client_group_new', methods: ['POST'])]
    public function createClientGroup(Request $request): Response
    {
        $name = trim((string) $request->request->get('name'));
        $discount = (float) $request->request->get('discount_percent', 0);
        if ($name !== '') {
            $group = (new ClientGroup())
                ->setName($name)
                ->setDiscountPercent($discount);
            $this->em->persist($group);
            $this->em->flush();
            $this->addFlash('success', 'Группа «' . $name . '» создана.');
        }

        return $this->redirectToRoute('admin_section', ['section' => 'client_groups']);
    }

    #[Route('/client-groups/{id}/update', name: 'admin_client_group_update', methods: ['POST'])]
    public function updateClientGroup(int $id, Request $request): Response
    {
        $group = $this->em->getRepository(ClientGroup::class)->find($id);
        if (!$group) {
            throw $this->createNotFoundException();
        }
        $name = trim((string) $request->request->get('name'));
        if ($name !== '') {
            $group->setName($name);
        }
        $group->setDiscountPercent((float) $request->request->get('discount_percent', 0));
        $this->em->flush();
        $this->addFlash('success', 'Группа сохранена.');

        return $this->redirectToRoute('admin_section', ['section' => 'client_groups']);
    }

    #[Route('/client-groups/{id}/delete', name: 'admin_client_group_delete', methods: ['POST'])]
    public function deleteClientGroup(int $id): Response
    {
        $group = $this->em->getRepository(ClientGroup::class)->find($id);
        if ($group) {
            $this->em->remove($group);
            $this->em->flush();
            $this->addFlash('success', 'Группа удалена.');
        }

        return $this->redirectToRoute('admin_section', ['section' => 'client_groups']);
    }

    #[Route('/leads/new', name: 'admin_lead_new', methods: ['POST'])]
    public function createLead(Request $request): Response
    {
        $name = (string) $request->request->get('name');
        $phone = (string) $request->request->get('phone');
        $email = $request->request->get('email') ?: null;
        $comment = $request->request->get('comment') ?: null;
        $source = (string) $request->request->get('source', '');
        if (!LeadSource::isValid($source)) {
            $source = LeadSource::CALL;
        }

        try {
            $this->leadIngestion->ingest($name, $phone, $email, $source, $comment);
            $this->em->flush();
            $this->addFlash('success', 'Лид добавлен.');
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('admin_section', ['section' => 'leads']);
    }

    #[Route('/leads/{id}/status', name: 'admin_lead_status', methods: ['POST'])]
    public function changeLeadStatus(int $id, Request $request): Response
    {
        /** @var Lead|null $lead */
        $lead = $this->em->getRepository(Lead::class)->find($id);
        if (!$lead) {
            throw $this->createNotFoundException();
        }

        $status = (string) $request->request->get('status', 'new');
        $allowed = ['new', 'trial_scheduled', 'trial_visited', 'converted', 'inactive'];
        if (!in_array($status, $allowed, true)) {
            $status = 'new';
        }

        $lead->setStatus($status);
        $this->em->flush();

        return $this->redirectToRoute('admin_section', ['section' => 'leads']);
    }

    #[Route('/leads/{id}/notes', name: 'admin_lead_note_new', methods: ['POST'])]
    public function addLeadNote(int $id, Request $request): Response
    {
        $lead = $this->em->getRepository(Lead::class)->find($id);
        if (!$lead) {
            throw $this->createNotFoundException();
        }
        $text = trim((string) $request->request->get('text'));
        if ($text !== '') {
            $note = (new LeadNote())->setLead($lead)->setText($text);
            $this->em->persist($note);
            $this->em->flush();
        }
        $sf = $request->request->get('status_filter', '');
        $src = $request->request->get('source_filter', '');
        $params = ['section' => 'leads'];
        if ($sf !== '') $params['status'] = $sf;
        if ($src !== '') $params['source'] = $src;
        return $this->redirectToRoute('admin_section', $params);
    }

    #[Route('/leads/{id}/comment', name: 'admin_lead_comment', methods: ['POST'])]
    public function updateLeadComment(int $id, Request $request): Response
    {
        $lead = $this->em->getRepository(Lead::class)->find($id);
        if ($lead) {
            $lead->setComment((string) $request->request->get('comment', ''));
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_section', ['section' => 'leads']);
    }

    #[Route('/leads/{id}/convert', name: 'admin_lead_convert', methods: ['POST'])]
    public function convertLeadToClient(int $id): Response
    {
        /** @var Lead|null $lead */
        $lead = $this->em->getRepository(Lead::class)->find($id);
        if (!$lead) {
            throw $this->createNotFoundException();
        }

        // Создаём клиента на основе лида
        $user = (new User())
            ->setName($lead->getName())
            ->setPhone($lead->getPhone())
            ->setEmail($lead->getEmail() ?? ('lead+' . $lead->getId() . '@example.local'))
            ->setBonusPoints(0);

        $this->em->persist($user);

        $lead->setStatus('converted')
            ->setConvertedUser($user);

        $this->em->flush();

        $this->addFlash('success', 'Клиент создан. Заполните паспортные данные для выдачи абонемента.');

        return $this->redirectToRoute('admin_client_show', ['id' => $user->getId()]);
    }

    #[Route('/clients/{id}/update', name: 'admin_client_update', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function updateClient(int $id, Request $request): Response
    {
        $user = $this->em->getRepository(User::class)->find($id);
        if (!$user) {
            throw $this->createNotFoundException();
        }

        $email = mb_strtolower(trim((string) $request->request->get('email', '')));
        $request->request->set('email', $email);
        $duplicate = $this->findOtherUserByEmail($email, $id);
        if ($duplicate !== null) {
            $this->addFlash(
                'danger',
                'Не удалось сохранить: email «' . $email . '» уже занят клиентом ID ' . $duplicate->getId()
                . ' (' . $duplicate->getName() . '). Укажите другой email или откройте того клиента.'
            );

            return $this->redirectToRoute('admin_client_show', ['id' => $id]);
        }

        $this->createOrUpdateUserFromRequest($user, $request);
        try {
            $this->em->flush();
            $this->addFlash('success', 'Профиль клиента сохранён.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) {
            $this->em->clear();
            $this->addFlash(
                'danger',
                'Не удалось сохранить: такой email уже есть у другого клиента в этой организации.'
            );
        }

        return $this->redirectToRoute('admin_client_show', ['id' => $id]);
    }

    #[Route('/clients/{id}/group', name: 'admin_client_set_group', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function setClientGroup(int $id, Request $request): Response
    {
        $user = $this->em->getRepository(User::class)->find($id);
        if (!$user) {
            throw $this->createNotFoundException();
        }

        $groupIdRaw = $request->request->get('client_group_id');
        $groupId = ($groupIdRaw !== null && $groupIdRaw !== '') ? (int) $groupIdRaw : 0;
        if ($groupId > 0) {
            $group = $this->em->getRepository(ClientGroup::class)->find($groupId);
            $user->setClientGroup($group instanceof ClientGroup ? $group : null);
        } else {
            $user->setClientGroup(null);
        }
        $this->em->flush();

        if ($user->getClientGroup()) {
            $this->addFlash('success', 'Клиент добавлен в группу «' . $user->getClientGroup()->getName() . '».');
        } else {
            $this->addFlash('success', 'Группа снята с клиента.');
        }

        return $this->redirectToRoute('admin_client_show', ['id' => $id]);
    }

    #[Route('/clients/{id}/block', name: 'admin_client_block', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function blockClient(int $id): Response
    {
        $user = $this->em->getRepository(User::class)->find($id);
        if (!$user) {
            throw $this->createNotFoundException();
        }
        $user->setIsBlocked(!$user->isBlocked());
        $this->em->flush();
        $this->addFlash($user->isBlocked() ? 'warning' : 'success', $user->isBlocked() ? 'Клиент заблокирован — доступ в приложение запрещён.' : 'Доступ в приложение разблокирован.');

        return $this->redirectToRoute('admin_client_show', ['id' => $id]);
    }

    #[Route('/clients/bulk-delete-without-subscription', name: 'admin_clients_bulk_delete_without_subscription', priority: 10, methods: ['POST'])]
    public function bulkDeleteClientsWithoutSubscription(Request $request): Response
    {
        $ids = $this->em->createQueryBuilder()
            ->select('u.id')
            ->from(User::class, 'u')
            ->where('NOT EXISTS (SELECT 1 FROM App\Entity\Subscription s WHERE s.user = u)')
            ->getQuery()
            ->getSingleColumnResult();
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0));

        if ($ids === []) {
            $this->addFlash('info', 'Клиентов без абонемента не найдено.');

            return $this->redirectToRoute('admin_section', ['section' => 'clients']);
        }

        $deleted = $this->deleteClientsByIds($ids);
        $this->addFlash('success', 'Удалено клиентов без абонемента: ' . $deleted . '.');

        return $this->redirectToRoute('admin_section', ['section' => 'clients']);
    }

    #[Route('/clients/bulk-delete', name: 'admin_clients_bulk_delete', priority: 10, methods: ['POST'])]
    public function bulkDeleteSelectedClients(Request $request): Response
    {
        $idsRaw = $request->request->all('ids');
        if (!\is_array($idsRaw)) {
            $idsRaw = [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRaw), static fn (int $id) => $id > 0)));

        if ($ids === []) {
            $this->addFlash('danger', 'Выберите клиентов для удаления.');

            return $this->redirectToRoute('admin_section', [
                'section' => 'clients',
                'subscription' => (string) $request->request->get('return_subscription', ''),
            ]);
        }

        // Защита: не удаляем клиентов, у которых есть любой абонемент.
        $withSub = $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(s.user)')
            ->from(Subscription::class, 's')
            ->where('IDENTITY(s.user) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getSingleColumnResult();
        $withSub = array_map('intval', $withSub);
        $safeIds = array_values(array_diff($ids, $withSub));
        $skipped = \count($ids) - \count($safeIds);

        $deleted = $this->deleteClientsByIds($safeIds);
        $msg = 'Удалено клиентов: ' . $deleted . '.';
        if ($skipped > 0) {
            $msg .= ' Пропущено (есть абонемент): ' . $skipped . '.';
        }
        $this->addFlash($deleted > 0 ? 'success' : 'warning', $msg);

        return $this->redirectToRoute('admin_section', [
            'section' => 'clients',
            'subscription' => (string) $request->request->get('return_subscription', ''),
        ]);
    }

    /**
     * @param list<int> $ids
     */
    private function deleteClientsByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        // Снимаем nullable-связи (без CASCADE в схеме).
        $nullableUpdates = [
            [Sale::class, 'user'],
            [Booking::class, 'user'],
            [Payment::class, 'user'],
            [AccessLog::class, 'user'],
            [Task::class, 'client'],
            [Lead::class, 'convertedUser'],
            [Feedback::class, 'user'],
            [SupportTicket::class, 'user'],
            [AccessAlarm::class, 'user'],
        ];
        foreach ($nullableUpdates as [$entity, $field]) {
            try {
                $this->em->createQueryBuilder()
                    ->update($entity, 'e')
                    ->set('e.' . $field, ':null')
                    ->where('IDENTITY(e.' . $field . ') IN (:ids)')
                    ->setParameter('null', null)
                    ->setParameter('ids', $ids)
                    ->getQuery()
                    ->execute();
            } catch (\Throwable) {
                // сущность/поле может отсутствовать в конкретной схеме
            }
        }

        $this->em->createQueryBuilder()
            ->delete(ClientNote::class, 'n')
            ->where('IDENTITY(n.client) IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();

        try {
            $this->em->createQueryBuilder()
                ->delete(PushToken::class, 'p')
                ->where('IDENTITY(p.user) IN (:ids)')
                ->setParameter('ids', $ids)
                ->getQuery()
                ->execute();
        } catch (\Throwable) {
        }
        try {
            $this->em->createQueryBuilder()
                ->delete(\App\Entity\Notification::class, 'n')
                ->where('IDENTITY(n.user) IN (:ids)')
                ->setParameter('ids', $ids)
                ->getQuery()
                ->execute();
        } catch (\Throwable) {
        }

        // Теги (ManyToMany) — через сущности, чтобы очистить join-таблицу.
        $users = $this->em->getRepository(User::class)->findBy(['id' => $ids]);
        $deleted = 0;
        foreach ($users as $user) {
            if (!$user instanceof User) {
                continue;
            }
            // Доп. защита: не удалять, если появился абонемент.
            $hasSub = (int) $this->em->createQueryBuilder()
                ->select('COUNT(s.id)')
                ->from(Subscription::class, 's')
                ->where('s.user = :u')
                ->setParameter('u', $user)
                ->getQuery()
                ->getSingleScalarResult();
            if ($hasSub > 0) {
                continue;
            }
            $user->clearTags();
            $this->em->remove($user);
            ++$deleted;
        }
        $this->em->flush();

        return $deleted;
    }

    #[Route('/subscriptions/{id}/update-dates', name: 'admin_subscription_update_dates', methods: ['POST'])]
    public function updateSubscriptionDates(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $startRaw = trim((string) $request->request->get('start_date', ''));
        $endRaw = trim((string) $request->request->get('end_date', ''));
        if ($startRaw === '' && $endRaw === '') {
            $this->addFlash('danger', 'Укажите дату начала и/или дату окончания.');

            return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
        }

        try {
            if ($startRaw !== '') {
                $subscription->setStartDate(new \DateTimeImmutable($startRaw));
            }
            if ($endRaw !== '') {
                $subscription->setEndDate(new \DateTimeImmutable($endRaw));
            } elseif ($request->request->get('clear_end') === '1') {
                $subscription->setEndDate(null);
            }
        } catch (\Throwable) {
            $this->addFlash('danger', 'Некорректный формат даты.');

            return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
        }

        if ($subscription->getEndDate() !== null && $subscription->getEndDate() < $subscription->getStartDate()) {
            $this->addFlash('danger', 'Дата окончания не может быть раньше даты начала.');

            return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
        }

        $this->em->flush();
        $this->addFlash('success', 'Даты абонемента обновлены.');

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/{id}/freeze', name: 'admin_subscription_freeze', methods: ['POST'])]
    public function freezeSubscription(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $days = (int) $request->request->get('days', 0);
        $error = $this->freezeService->freeze($subscription, $days);
        if ($error !== null) {
            $this->addFlash('danger', $error);
        } else {
            $this->em->flush();
            $this->addFlash('success', 'Абонемент заморожен на ' . $days . ' дн.');
        }

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/{id}/unfreeze', name: 'admin_subscription_unfreeze', methods: ['POST'])]
    public function unfreezeSubscription(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $error = $this->freezeService->unfreeze($subscription);
        if ($error !== null) {
            $this->addFlash('danger', $error);
        } else {
            $this->em->flush();
            $this->addFlash('success', 'Абонемент разморожен.');
        }

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/{id}/extend', name: 'admin_subscription_extend', methods: ['POST'])]
    public function extendSubscription(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $days = (int) $request->request->get('days', 0);
        $error = $this->lifecycleService->extend($subscription, $days);
        if ($error !== null) {
            $this->addFlash('danger', $error);
        } else {
            $this->em->flush();
            $this->addFlash('success', 'Абонемент продлён на ' . $days . ' дн.');
        }

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/{id}/cancel', name: 'admin_subscription_cancel', methods: ['POST'])]
    public function cancelSubscription(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $error = $this->lifecycleService->cancel($subscription);
        if ($error !== null) {
            $this->addFlash('danger', $error);
        } else {
            $this->em->flush();
            $this->addFlash('success', 'Абонемент отменён.');
        }

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/{id}/delete', name: 'admin_subscription_delete', methods: ['POST'])]
    public function deleteSubscription(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $clientId = $subscription->getUser()->getId();
        $this->purgeSubscription($subscription);
        $this->em->flush();
        $this->addFlash('success', 'Абонемент удалён.');

        if ($request->request->get('return_to') === 'subscriptions') {
            $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
            $statusFilter = $request->request->get('return_status', '');
            if ($statusFilter !== '') {
                $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode((string) $statusFilter));
            }

            return $redirect;
        }

        return $this->redirectToRoute('admin_client_show', ['id' => $clientId]);
    }

    #[Route('/subscriptions/bulk-delete', name: 'admin_subscriptions_bulk_delete', priority: 10, methods: ['POST'])]
    public function bulkDeleteSubscriptions(Request $request): Response
    {
        $idsRaw = $request->request->all('ids');
        if (!\is_array($idsRaw)) {
            $idsRaw = [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRaw), static fn (int $id) => $id > 0)));
        $returnClientId = (int) $request->request->get('return_to_client', 0);

        if ($ids === []) {
            $this->addFlash('danger', 'Выберите абонементы для удаления.');

            return $returnClientId > 0
                ? $this->redirectToRoute('admin_client_show', ['id' => $returnClientId])
                : $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        /** @var list<Subscription> $subs */
        $subs = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Subscription::class, 's')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $deleted = 0;
        foreach ($subs as $sub) {
            $this->purgeSubscription($sub);
            ++$deleted;
        }
        $this->em->flush();
        $this->addFlash('success', 'Удалено абонементов: ' . $deleted . '.');

        if ($returnClientId > 0) {
            return $this->redirectToRoute('admin_client_show', ['id' => $returnClientId]);
        }
        if ($request->request->get('return_to') === 'subscriptions') {
            $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
            $statusFilter = $request->request->get('return_status', '');
            if ($statusFilter !== '') {
                $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode((string) $statusFilter));
            }

            return $redirect;
        }

        return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
    }

    private function purgeSubscription(Subscription $subscription): void
    {
        foreach ($this->em->getRepository(Payment::class)->findBy(['subscription' => $subscription]) as $payment) {
            $payment->setSubscription(null);
        }
        foreach ($this->em->getRepository(Sale::class)->findBy(['subscription' => $subscription]) as $sale) {
            $sale->setSubscription(null);
        }
        $this->em->remove($subscription);
    }

    #[Route('/subscriptions/{id}/change-plan', name: 'admin_subscription_change_plan', methods: ['POST'])]
    public function changeSubscriptionPlan(int $id, Request $request): Response
    {
        $subscription = $this->em->getRepository(Subscription::class)->find($id);
        if (!$subscription) {
            $this->addFlash('danger', 'Абонемент не найден');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $planId = (int) $request->request->get('plan_id');
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($planId);
        if (!$plan) {
            $this->addFlash('danger', 'Тариф не найден');

            return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
        }

        $error = $this->lifecycleService->changePlan($subscription, $plan);
        if ($error !== null) {
            $this->addFlash('danger', $error);
        } else {
            $this->em->flush();
            $this->addFlash('success', 'Тариф абонемента изменён на «' . $plan->getName() . '».');
        }

        return $this->redirectAfterSubscriptionFreezeAction($subscription, $request);
    }

    #[Route('/subscriptions/bulk-dates', name: 'admin_subscriptions_bulk_dates', priority: 10, methods: ['POST'])]
    public function bulkUpdateSubscriptionDates(Request $request): Response
    {
        $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        $statusFilter = (string) $request->request->get('return_status', '');
        if ($statusFilter !== '') {
            $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode($statusFilter));
        }

        $idsRaw = $request->request->all('ids');
        if (!\is_array($idsRaw)) {
            $idsRaw = [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRaw), static fn (int $id) => $id > 0)));

        $startRaw = trim((string) $request->request->get('start_date', ''));
        $endRaw = trim((string) $request->request->get('end_date', ''));

        if ($ids === []) {
            $this->addFlash('danger', 'Выберите хотя бы один абонемент.');

            return $redirect;
        }
        if ($startRaw === '' && $endRaw === '') {
            $this->addFlash('danger', 'Укажите дату начала и/или дату окончания.');

            return $redirect;
        }

        $start = null;
        $end = null;
        try {
            if ($startRaw !== '') {
                $start = new \DateTimeImmutable($startRaw);
            }
            if ($endRaw !== '') {
                $end = new \DateTimeImmutable($endRaw);
            }
        } catch (\Throwable) {
            $this->addFlash('danger', 'Некорректный формат даты.');

            return $redirect;
        }

        if ($start !== null && $end !== null && $end < $start) {
            $this->addFlash('danger', 'Дата окончания не может быть раньше даты начала.');

            return $redirect;
        }

        $updated = 0;
        foreach ($ids as $id) {
            $sub = $this->em->getRepository(Subscription::class)->find($id);
            if (!$sub instanceof Subscription) {
                continue;
            }
            if ($start !== null) {
                $sub->setStartDate($start);
            }
            if ($end !== null) {
                $sub->setEndDate($end);
            }
            // If only start changed and end exists and becomes invalid, clamp end to start.
            if ($start !== null && $end === null && $sub->getEndDate() !== null && $sub->getEndDate() < $sub->getStartDate()) {
                $sub->setEndDate($sub->getStartDate());
            }
            $this->em->persist($sub);
            ++$updated;
        }
        $this->em->flush();
        $this->addFlash('success', 'Даты обновлены у абонементов: ' . $updated . '.');

        return $redirect;
    }

    private function redirectAfterSubscriptionFreezeAction(Subscription $subscription, Request $request): Response
    {
        if ($request->request->get('return_to') === 'subscriptions') {
            $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
            $statusFilter = $request->request->get('return_status', '');
            if ($statusFilter !== '') {
                $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode((string) $statusFilter));
            }

            return $redirect;
        }

        return $this->redirectToRoute('admin_client_show', ['id' => $subscription->getUser()->getId()]);
    }

    #[Route('/bookings/{id}/cancel', name: 'admin_booking_cancel', methods: ['POST'])]
    public function cancelBooking(int $id, Request $request): Response
    {
        $booking = $this->em->getRepository(Booking::class)->find($id);
        if ($booking && in_array($booking->getStatus(), ['confirmed', 'waiting'], true)) {
            if ($booking->getStatus() === 'confirmed') {
                $training = $booking->getTraining();
                $training->setCurrentParticipants(max(0, $training->getCurrentParticipants() - 1));
                $this->em->persist($training);
            }
            $booking->setStatus('cancelled');
            $this->em->flush();
        }

        return $this->redirectToBookingsPreservingDate($request);
    }

    #[Route('/tasks/new', name: 'admin_task_new', methods: ['POST'])]
    public function createTask(Request $request): Response
    {
        $title = (string) $request->request->get('title');
        $clientName = $request->request->get('client_name') ?: null;
        $clientId = $request->request->get('client_id') ? (int) $request->request->get('client_id') : null;
        $type = $request->request->get('type', 'task');
        $status = 'open';

        $dueDate = $request->request->get('due_date');
        $dueTime = $request->request->get('due_time');
        $dueAt = null;
        if ($dueDate) {
            $dateTimeString = $dueDate . ($dueTime ? ' ' . $dueTime : ' 00:00');
            $dueAt = new \DateTimeImmutable($dateTimeString);
        }

        $task = (new Task())
            ->setTitle($title)
            ->setClientName($clientName)
            ->setType($type)
            ->setStatus($status)
            ->setDueAt($dueAt);

        if ($clientId) {
            $user = $this->em->getRepository(User::class)->find($clientId);
            if ($user) {
                $task->setClient($user)->setClientName($user->getName());
            }
        }

        $this->em->persist($task);
        $this->em->flush();

        $returnToClient = $request->request->get('return_to_client') ? (int) $request->request->get('return_to_client') : null;
        if ($returnToClient) {
            return $this->redirectToRoute('admin_client_show', ['id' => $returnToClient]);
        }
        return $this->redirectToRoute('admin_section', ['section' => 'tasks']);
    }

    #[Route('/tasks/{id}/complete', name: 'admin_task_complete', methods: ['POST'])]
    public function completeTask(int $id): Response
    {
        $task = $this->em->getRepository(Task::class)->find($id);
        if ($task) {
            $task->setStatus('done');
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_section', ['section' => 'tasks']);
    }

    #[Route('/tasks/{id}/start', name: 'admin_task_start', methods: ['POST'])]
    public function startTask(int $id): Response
    {
        $task = $this->em->getRepository(Task::class)->find($id);
        if ($task && $task->getStatus() === 'open') {
            $task->setStatus('in_progress');
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'tasks']);
    }

    #[Route('/tasks/{id}/update', name: 'admin_task_update', methods: ['POST'])]
    public function updateTask(int $id, Request $request): Response
    {
        $task = $this->em->getRepository(Task::class)->find($id);
        if (!$task) {
            throw $this->createNotFoundException();
        }

        $task->setTitle((string) $request->request->get('title'));
        $task->setType($request->request->get('type', 'task'));
        $status = $request->request->get('status', $task->getStatus());
        if (in_array($status, ['open', 'in_progress', 'done'], true)) {
            $task->setStatus($status);
        }

        $clientId = $request->request->get('client_id') ? (int) $request->request->get('client_id') : null;
        $clientName = trim((string) $request->request->get('client_name'));
        if ($clientId) {
            $user = $this->em->getRepository(User::class)->find($clientId);
            if ($user) {
                $task->setClient($user)->setClientName($user->getName());
            }
        } else {
            $task->setClient(null)->setClientName($clientName ?: null);
        }

        $dueDate = $request->request->get('due_date');
        $dueTime = $request->request->get('due_time');
        $dueAt = null;
        if ($dueDate) {
            $dueAt = new \DateTimeImmutable($dueDate . ($dueTime ? ' ' . $dueTime : ' 00:00'));
        }
        $task->setDueAt($dueAt);

        $this->em->flush();

        $cid = $task->getClient()?->getId();
        $redirect = $this->redirectToRoute('admin_section', ['section' => 'tasks']);
        if ($cid) {
            $redirect->setTargetUrl($redirect->getTargetUrl() . '?client_id=' . $cid);
        }
        return $redirect;
    }

    #[Route('/tasks/{id}/delete', name: 'admin_task_delete', methods: ['POST'])]
    public function deleteTask(int $id): Response
    {
        $task = $this->em->getRepository(Task::class)->find($id);
        if ($task) {
            $this->em->remove($task);
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'tasks']);
    }

    #[Route('/sales/bulk-delete', name: 'admin_sales_bulk_delete', priority: 10, methods: ['POST'])]
    public function bulkDeleteSales(Request $request): Response
    {
        $idsRaw = $request->request->all('ids');
        if (!\is_array($idsRaw)) {
            $idsRaw = [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRaw), static fn (int $id) => $id > 0)));
        $deleteSubscriptions = $request->request->getBoolean('delete_subscriptions');

        $redirectParams = [
            'section' => 'sales',
            'date_from' => (string) $request->request->get('date_from', ''),
            'date_to' => (string) $request->request->get('date_to', ''),
        ];

        if ($ids === []) {
            $this->addFlash('danger', 'Выберите продажи для удаления.');

            return $this->redirectToRoute('admin_section', $redirectParams);
        }

        /** @var list<Sale> $sales */
        $sales = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Sale::class, 's')
            ->leftJoin('s.subscription', 'sub')->addSelect('sub')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $deletedSales = 0;
        $deletedSubs = 0;
        /** @var array<int, Subscription> $subsToDelete */
        $subsToDelete = [];

        foreach ($sales as $sale) {
            $saleId = $sale->getId();
            if ($saleId === null) {
                continue;
            }

            /** @var list<Payment> $payments */
            $payments = $this->em->getRepository(Payment::class)->findBy(['sale' => $sale]);
            foreach ($payments as $payment) {
                $payment->setSale(null);
            }

            if ($deleteSubscriptions) {
                $sub = $sale->getSubscription();
                if ($sub !== null && $sub->getId() !== null) {
                    $subsToDelete[$sub->getId()] = $sub;
                }
            }

            $sale->setSubscription(null);
            $this->em->remove($sale);
            ++$deletedSales;
        }

        $this->em->flush();

        if ($deleteSubscriptions && $subsToDelete !== []) {
            foreach ($subsToDelete as $sub) {
                /** @var list<Payment> $subPayments */
                $subPayments = $this->em->getRepository(Payment::class)->findBy(['subscription' => $sub]);
                foreach ($subPayments as $payment) {
                    $payment->setSubscription(null);
                }
                // Другие продажи на этот абонемент уже отвязаны или удалены выше.
                $remainingSales = $this->em->getRepository(Sale::class)->findBy(['subscription' => $sub]);
                foreach ($remainingSales as $otherSale) {
                    $otherSale->setSubscription(null);
                }
                $this->em->remove($sub);
                ++$deletedSubs;
            }
            $this->em->flush();
        }

        $msg = 'Удалено продаж: ' . $deletedSales . '.';
        if ($deleteSubscriptions) {
            $msg .= ' Удалено абонементов: ' . $deletedSubs . '.';
        }
        $this->addFlash('success', $msg);

        return $this->redirectToRoute('admin_section', $redirectParams);
    }

    #[Route('/sales/new', name: 'admin_sale_new', methods: ['POST'])]
    public function createSale(Request $request): Response
    {
        $userId = $request->request->get('user_id');
        $clientName = trim((string) $request->request->get('client_name'));
        $productName = (string) $request->request->get('product_name');
        $quantity = max(1, (int) $request->request->get('quantity', 1));
        $price = (float) $request->request->get('price');
        $paymentMethod = (string) $request->request->get('payment_method', SalePaymentMethodCatalog::CASH);
        if (!SalePaymentMethodCatalog::isKnown($paymentMethod)) {
            $paymentMethod = SalePaymentMethodCatalog::CASH;
        }
        $promoCodeRaw = trim((string) $request->request->get('promo_code'));
        $clubId = (int) $request->request->get('club_id');
        $saleClub = $clubId > 0 ? $this->em->getRepository(Club::class)->find($clubId) : null;

        if (SalePaymentMethodCatalog::isZeroSum($paymentMethod)) {
            $price = 0.0;
        }

        $total = $price * $quantity;
        $discountAmount = 0.0;
        $promo = null;

        if ($promoCodeRaw !== '') {
            $promo = $this->em->getRepository(PromoCode::class)->findOneBy(['code' => strtoupper($promoCodeRaw)]);
            if ($promo && $promo->isValid()) {
                if ($promo->getDiscountPercent() !== null) {
                    $discountAmount = round($total * $promo->getDiscountPercent() / 100, 2);
                } elseif ($promo->getDiscountAmount() !== null) {
                    $discountAmount = min($promo->getDiscountAmount(), $total);
                }
                $total = max(0, $total - $discountAmount);
                $promo->incrementUsedCount();
            } else {
                $promo = null;
            }
        }

        $user = null;
        if ($userId) {
            $user = $this->em->getRepository(User::class)->find((int) $userId);
            if ($user) {
                $clientName = $user->getName();
                if (!$saleClub instanceof Club) {
                    $saleClub = $user->getClub();
                }
            }
        }
        if ($clientName === '') {
            return $this->redirectToRoute('admin_section', ['section' => 'sales']);
        }

        $sale = (new Sale())
            ->setClientName($clientName)
            ->setProductName($productName)
            ->setQuantity($quantity)
            ->setPrice($price)
            ->setTotal($total)
            ->setPaymentMethod($paymentMethod)
            ->setDiscountAmount($discountAmount)
            ->setPromoCode($promo)
            ->setClub($saleClub instanceof Club ? $saleClub : null);
        if ($user) {
            $sale->setUser($user);
        }

        $this->em->persist($sale);
        $this->em->flush();

        return $this->redirectToRoute('admin_section', ['section' => 'sales']);
    }

    #[Route('/trainings/new', name: 'admin_training_new', methods: ['POST'])]
    public function createTraining(Request $request): Response
    {
        $name = (string) $request->request->get('name');
        $trainerId = $request->request->get('trainer_id');
        $room = $request->request->get('room') ?: null;
        $maxParticipants = (int) $request->request->get('max_participants', 0);

        $startAtRaw = $request->request->get('start_at');
        $endAtRaw = $request->request->get('end_at');

        // HTML datetime-local: Y-m-d\TH:i
        $startAt = $startAtRaw ? new \DateTimeImmutable($startAtRaw) : null;
        $endAt = $endAtRaw ? new \DateTimeImmutable($endAtRaw) : null;

        if (!$startAt || !$endAt) {
            return $this->redirectToSchedulePreservingDate($request);
        }

        $repeatWeeks = min(12, max(1, (int) $request->request->get('repeat_weeks', 1)));
        $trainingType = (string) $request->request->get('training_type', 'group');
        if (!in_array($trainingType, ['group', 'personal', 'extra'], true)) {
            $trainingType = 'group';
        }
        if ($trainingType === 'personal') {
            $maxParticipants = 1;
        }

        $trainer = null;
        if ($trainerId) {
            $trainer = $this->em->getRepository(Trainer::class)->find((int) $trainerId);
        }

        for ($w = 0; $w < $repeatWeeks; $w++) {
            $weekStart = $startAt->modify('+' . $w . ' weeks');
            $weekEnd = $endAt->modify('+' . $w . ' weeks');

            $training = (new Training())
                ->setName($name)
                ->setDescription(match ($trainingType) {
                    'personal' => 'Персональное занятие',
                    'extra' => 'Дополнительная услуга',
                    default => 'Групповое занятие',
                })
                ->setType($trainingType)
                ->setRoom($room)
                ->setStartAt($weekStart)
                ->setEndAt($weekEnd)
                ->setMaxParticipants($maxParticipants)
                ->setCurrentParticipants(0);

            if ($trainer) {
                $training->setTrainer($trainer)->setTrainerName($trainer->getName());
            }

            $this->em->persist($training);
        }
        $this->em->flush();
        $this->addFlash('success', $repeatWeeks > 1 ? "Добавлено $repeatWeeks тренировок." : 'Тренировка добавлена.');

        return $this->redirectToSchedulePreservingDate($request);
    }

    #[Route('/trainings/{id}/update', name: 'admin_training_update', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function updateTraining(int $id, Request $request): Response
    {
        $training = $this->em->getRepository(Training::class)->find($id);
        if (!$training) {
            throw $this->createNotFoundException();
        }

        $previousStartAt = $training->getStartAt();

        $name = trim((string) $request->request->get('name'));
        $trainerId = $request->request->get('trainer_id');
        $room = $request->request->get('room') ?: null;
        $maxParticipants = (int) $request->request->get('max_participants', $training->getMaxParticipants());

        $trainingType = (string) $request->request->get('training_type', $training->getType());
        if (!in_array($trainingType, ['group', 'personal', 'extra'], true)) {
            $trainingType = $training->getType();
        }
        if ($trainingType === 'personal') {
            $maxParticipants = 1;
        }

        $startAtRaw = $request->request->get('start_at');
        $endAtRaw = $request->request->get('end_at');
        $startAt = $startAtRaw ? new \DateTimeImmutable((string) $startAtRaw) : $training->getStartAt();
        $endAt = $endAtRaw ? new \DateTimeImmutable((string) $endAtRaw) : $training->getEndAt();

        if ($endAt <= $startAt) {
            $this->addFlash('warning', 'Время окончания должно быть позже начала.');

            return $this->redirectToSchedulePreservingDate($request);
        }

        if ($name !== '') {
            $training->setName($name);
        }
        $prevType = $training->getType();
        $training->setType($trainingType);
        if ($prevType !== $trainingType) {
            $training->setDescription(match ($trainingType) {
                'personal' => 'Персональное занятие',
                'extra' => 'Дополнительная услуга',
                default => 'Групповое занятие',
            });
        }
        $training->setRoom($room);
        $maxParticipants = max(0, $maxParticipants);
        if ($maxParticipants < $training->getCurrentParticipants()) {
            $this->addFlash('warning', 'Лимит мест меньше числа записанных. Увеличьте лимит или отмените записи.');

            return $this->redirectToSchedulePreservingDate($request);
        }
        $training->setMaxParticipants($maxParticipants);
        $training->setStartAt($startAt)->setEndAt($endAt);

        $trainer = null;
        if ($trainerId !== null && $trainerId !== '') {
            $trainer = $this->em->getRepository(Trainer::class)->find((int) $trainerId);
        }
        if ($trainer) {
            $training->setTrainer($trainer)->setTrainerName($trainer->getName());
        } else {
            $training->setTrainer(null)->setTrainerName(null);
        }

        $this->em->flush();
        $this->trainingScheduleNotifier->notifyTrainingUpdated($training, $previousStartAt);
        $this->addFlash('success', 'Тренировка обновлена (перенесена).');

        return $this->redirectToSchedulePreservingDate($request);
    }

    #[Route('/trainers/new', name: 'admin_trainer_new', methods: ['POST'])]
    public function createStaff(Request $request): Response
    {
        $name = (string) $request->request->get('name');
        $specialization = $request->request->get('specialization') ?: null;
        $ratingRaw = $request->request->get('rating');
        $rating = $ratingRaw !== null && $ratingRaw !== '' ? (float) $ratingRaw : null;

        $description = $request->request->get('description');
        $description = is_string($description) ? trim($description) : '';
        $description = $description !== '' ? $description : null;
        $phone = $this->normalizeTrainerPhone($request->request->get('phone'));
        $email = $this->normalizeTrainerEmail($request->request->get('email'));
        if ($email !== null && $this->trainerEmailTaken($email)) {
            $this->addFlash('danger', 'Этот email уже указан у другого тренера.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $publicationStatus = Trainer::normalizePublicationStatus(
            $request->request->get('publication_status'),
            Trainer::STATUS_MODERATION,
        );

        $trainer = (new Trainer())
            ->setName($name)
            ->setSpecialization($specialization)
            ->setPhone($phone)
            ->setEmail($email)
            ->setRating($rating)
            ->setDescription($description)
            ->setPublicationStatus($publicationStatus);

        $this->applyTrainerPhotoUpload($request, $trainer);

        $this->em->persist($trainer);
        $this->em->flush();
        $this->applyTrainerRentalDatesFromRequest($trainer, $request);
        $this->addFlash('success', 'Тренер добавлен. В приложении виден только статус «Опубликован».');

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    #[Route('/trainers/{id}/photo', name: 'admin_trainer_photo', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function uploadTrainerPhoto(int $id, Request $request): Response
    {
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer) {
            $this->addFlash('warning', 'Тренер не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $hadPhoto = $trainer->getPhotoUrl() !== null && trim((string) $trainer->getPhotoUrl()) !== '';
        $this->applyTrainerPhotoUpload($request, $trainer, replaceExisting: true);
        if ($trainer->getPhotoUrl() !== null && trim((string) $trainer->getPhotoUrl()) !== '') {
            $this->em->flush();
            $this->addFlash('success', $hadPhoto ? 'Фото заменено.' : 'Фото загружено.');
        }

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    #[Route('/trainers/{id}/photo/delete', name: 'admin_trainer_photo_delete', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function deleteTrainerPhoto(int $id): Response
    {
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer) {
            $this->addFlash('warning', 'Тренер не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $this->removeTrainerPhotoFile($trainer->getPhotoUrl());
        $trainer->setPhotoUrl(null);
        $this->em->flush();
        $this->addFlash('success', 'Фото удалено.');

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    #[Route('/trainers/{id}/publication', name: 'admin_trainer_publication', methods: ['POST'])]
    public function setTrainerPublication(int $id, Request $request): Response
    {
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer) {
            $this->addFlash('warning', 'Тренер не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $status = Trainer::normalizePublicationStatus(
            $request->request->get('publication_status'),
            Trainer::STATUS_HIDDEN,
        );
        $trainer->setPublicationStatus($status);
        $this->em->flush();

        $label = match ($status) {
            Trainer::STATUS_PUBLISHED => 'опубликован (виден в приложении)',
            Trainer::STATUS_MODERATION => 'на модерации (скрыт в приложении)',
            default => 'скрыт в приложении',
        };
        $this->addFlash('success', sprintf('Тренер «%s»: %s.', $trainer->getName(), $label));

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    #[Route('/products/{id}/toggle', name: 'admin_product_toggle', methods: ['POST'])]
    public function toggleProduct(int $id): Response
    {
        $product = $this->em->getRepository(Product::class)->find($id);
        if ($product) {
            $product->setIsActive(!$product->isActive());
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_section', ['section' => 'services']);
    }

    #[Route('/products/{id}/stock', name: 'admin_product_stock', methods: ['POST'])]
    public function updateProductStock(int $id, Request $request): Response
    {
        $product = $this->em->getRepository(Product::class)->find($id);
        if ($product) {
            $qty = $request->request->get('quantity');
            $product->setQuantity($qty !== '' && $qty !== null ? (int) $qty : null);
            $this->em->flush();
        }

        return $this->redirectToRoute('admin_section', ['section' => 'warehouse']);
    }

    #[Route('/trainers/{id}/delete', name: 'admin_trainer_delete', methods: ['POST'])]
    public function deleteTrainer(int $id): Response
    {
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer) {
            $this->addFlash('warning', 'Тренер не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $name = $trainer->getName();
        $this->removeTrainerPhotoFile($trainer->getPhotoUrl());

        // Отвязать staff-аккаунт (FK SET NULL, но снимем явно).
        $staffLinked = $this->em->getRepository(StaffUser::class)->findBy(['trainer' => $trainer]);
        foreach ($staffLinked as $staff) {
            if ($staff instanceof StaffUser) {
                $staff->setTrainer(null);
            }
        }

        // Тренер не удалялся, если были занятия: отвязываем FK, имя в расписании оставляем.
        $trainings = $this->em->getRepository(Training::class)->findBy(['trainer' => $trainer]);
        $detached = 0;
        foreach ($trainings as $training) {
            if (!$training instanceof Training) {
                continue;
            }
            if ($training->getTrainerName() === null || $training->getTrainerName() === '') {
                $training->setTrainerName($name);
            }
            $training->setTrainer(null);
            ++$detached;
        }

        $this->em->remove($trainer);
        $this->em->flush();

        if ($detached > 0) {
            $this->addFlash(
                'success',
                sprintf('Тренер «%s» удалён. Отвязано занятий: %d (в расписании имя сохранено).', $name, $detached),
            );
        } else {
            $this->addFlash('success', sprintf('Тренер «%s» удалён.', $name));
        }

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    #[Route('/trainers/{id}/update', name: 'admin_trainer_update', methods: ['POST'])]
    public function updateTrainer(int $id, Request $request): Response
    {
        $trainer = $this->em->getRepository(Trainer::class)->find($id);
        if (!$trainer) {
            throw $this->createNotFoundException();
        }
        $description = $request->request->get('description');
        $description = is_string($description) ? trim($description) : '';
        $description = $description !== '' ? $description : null;
        $phone = $this->normalizeTrainerPhone($request->request->get('phone'));
        $email = $this->normalizeTrainerEmail($request->request->get('email'));
        if ($email !== null && $this->trainerEmailTaken($email, $trainer->getId())) {
            $this->addFlash('danger', 'Этот email уже указан у другого тренера.');

            return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
        }

        $trainer->setName((string) $request->request->get('name'))
            ->setSpecialization($request->request->get('specialization') ?: null)
            ->setPhone($phone)
            ->setEmail($email)
            ->setDescription($description);
        $ratingRaw = $request->request->get('rating');
        $trainer->setRating($ratingRaw !== '' && $ratingRaw !== null ? (float) $ratingRaw : null);
        if ($request->request->has('publication_status')) {
            $trainer->setPublicationStatus(Trainer::normalizePublicationStatus(
                $request->request->get('publication_status'),
                $trainer->getPublicationStatus(),
            ));
        }
        $this->em->flush();
        $this->applyTrainerRentalDatesFromRequest($trainer, $request);
        $this->addFlash('success', 'Тренер обновлён.');

        return $this->redirectToRoute('admin_section', ['section' => 'trainers']);
    }

    /**
     * StaffUser, привязанный к карточке тренера (по trainer_id или email).
     */
    private function findStaffUserForTrainer(Trainer $trainer): ?StaffUser
    {
        $linked = $this->em->getRepository(StaffUser::class)->findOneBy(['trainer' => $trainer]);
        if ($linked instanceof StaffUser) {
            return $linked;
        }
        $email = $trainer->getEmail();
        if ($email === null || $email === '') {
            return null;
        }

        $byEmail = $this->em->getRepository(StaffUser::class)->findOneBy([
            'email' => mb_strtolower(trim($email)),
        ]);

        return $byEmail instanceof StaffUser ? $byEmail : null;
    }

    /**
     * Создать одобренный StaffUser для миграции аренды (пароль задаст тренер при регистрации).
     */
    private function ensureStaffUserForTrainer(Trainer $trainer): ?StaffUser
    {
        $existing = $this->findStaffUserForTrainer($trainer);
        if ($existing instanceof StaffUser) {
            if ($existing->getTrainer() === null) {
                $existing->setTrainer($trainer);
            }
            if ($existing->getRegistrationStatus() !== StaffUser::REGISTRATION_APPROVED) {
                $existing->setRegistrationStatus(StaffUser::REGISTRATION_APPROVED);
            }
            $roles = $existing->getRoles();
            if (!\in_array('ROLE_TRAINER', $roles, true)) {
                $roles[] = 'ROLE_TRAINER';
                $existing->setRoles($roles);
            }
            $this->em->flush();

            return $existing;
        }

        $email = $trainer->getEmail();
        if ($email === null || trim($email) === '') {
            return null;
        }

        $user = (new StaffUser())
            ->setEmail($email)
            ->setName($trainer->getName() !== '' ? $trainer->getName() : $email)
            ->setRoles(['ROLE_TRAINER'])
            ->setRegistrationStatus(StaffUser::REGISTRATION_APPROVED)
            ->setIsActive(true)
            ->setTrainer($trainer);
        $user->setPassword($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(24))));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Поля rental_until[clubId]=YYYY-MM-DD в форме тренера → StaffClubRental (как после оплаты Unlim).
     * Пустое поле снимает аренду по залу.
     */
    private function applyTrainerRentalDatesFromRequest(Trainer $trainer, Request $request): void
    {
        if (!$request->request->has('rental_until')) {
            return;
        }
        $raw = $request->request->all('rental_until');
        if (!\is_array($raw)) {
            return;
        }

        $settingAny = false;
        foreach ($raw as $dateStr) {
            if (\is_string($dateStr) && trim($dateStr) !== '') {
                $settingAny = true;
                break;
            }
        }

        $staff = $this->findStaffUserForTrainer($trainer);
        if ($staff === null) {
            if (!$settingAny) {
                return;
            }
            $staff = $this->ensureStaffUserForTrainer($trainer);
            if ($staff === null) {
                $this->addFlash(
                    'warning',
                    'Аренду Unlim не сохранили: укажите email тренера — без него нет входа в приложение специалиста.',
                );

                return;
            }
        } elseif ($staff->getTrainer() === null) {
            $staff->setTrainer($trainer);
            $this->em->flush();
        }

        foreach ($this->staffClubRental->catalogClubs($staff) as $club) {
            $clubId = $club->getId();
            if ($clubId === null) {
                continue;
            }
            $key = (string) $clubId;
            if (!\array_key_exists($key, $raw) && !\array_key_exists($clubId, $raw)) {
                continue;
            }
            $dateStr = $raw[$key] ?? $raw[$clubId] ?? '';
            $dateStr = \is_string($dateStr) ? trim($dateStr) : '';
            if ($dateStr === '') {
                $this->staffClubRental->setPaidUntilDate($staff, $club, null);
                continue;
            }
            try {
                $until = new \DateTimeImmutable($dateStr, ClubTimezone::zone());
            } catch (\Exception) {
                $this->addFlash('warning', sprintf('Некорректная дата аренды для «%s».', $club->getName()));
                continue;
            }
            $this->staffClubRental->setPaidUntilDate($staff, $club, $until);
        }
    }

    /** Нормализация телефона тренера: `+7XXXXXXXXXX` или null. */
    private function normalizeTrainerPhone(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', trim($raw)) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '8')) {
            $digits = '7' . substr($digits, 1);
        }
        if (!str_starts_with($digits, '7')) {
            $digits = '7' . $digits;
        }
        $digits = substr($digits, 0, 11);
        if (strlen($digits) !== 11) {
            return null;
        }

        return '+' . $digits;
    }

    private function normalizeTrainerEmail(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }
        $email = mb_strtolower(trim($raw));
        if ($email === '' || !filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $email;
    }

    private function trainerEmailTaken(string $email, ?int $exceptTrainerId = null): bool
    {
        $qb = $this->em->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(Trainer::class, 't')
            ->where('LOWER(t.email) = :email')
            ->setParameter('email', mb_strtolower($email));
        if ($exceptTrainerId !== null && $exceptTrainerId > 0) {
            $qb->andWhere('t.id != :except')->setParameter('except', $exceptTrainerId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    #[Route('/trainings/{id}/delete', name: 'admin_training_delete', methods: ['POST'])]
    public function deleteTraining(int $id, Request $request): Response
    {
        $training = $this->em->getRepository(Training::class)->find($id);
        if ($training && $training->getCurrentParticipants() === 0) {
            $this->trainingScheduleNotifier->notifyTrainingCancelled($training);
            $this->em->remove($training);
            $this->em->flush();
        }

        return $this->redirectToSchedulePreservingDate($request);
    }

    #[Route('/subscriptions/issue', name: 'admin_subscription_issue', methods: ['POST'])]
    public function issueSubscription(Request $request): Response
    {
        $userId = (int) $request->request->get('user_id');
        $planId = (int) $request->request->get('plan_id');

        if (!$userId || !$planId) {
            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $user = $this->em->getRepository(User::class)->find($userId);
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($planId);

        if (!$user || !$plan) {
            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $clubRepo = $this->em->getRepository(Club::class);
        $clubCount = (int) $clubRepo->count([]);
        $clubId = (int) $request->request->get('club_id');
        /** @var Club|null $issueClub */
        $issueClub = $clubId > 0 ? $clubRepo->find($clubId) : null;
        if ($issueClub === null && $clubCount === 1) {
            $issueClub = $clubRepo->findOneBy([]);
        }
        if ($clubCount >= 2 && !$issueClub instanceof Club) {
            $this->addFlash('danger', 'В CRM несколько клубов: при выдаче абонемента обязательно выберите клуб.');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $issueType = trim((string) $request->request->get('issue_type', ''));
        if ($issueType === '' || !isset(SalePaymentMethodCatalog::issueOptions()[$issueType])) {
            $this->addFlash('danger', 'Выберите тип выдачи: сертификат, уже оплачено, бартер, служебный или оплата.');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $returnStatus = $request->request->get('return_status', '');
        if (!$user->hasRequiredDataForSubscription()) {
            $this->addFlash('warning', 'Заполните паспортные данные и дату рождения клиента перед выдачей абонемента.');
            return $this->redirectToRoute('admin_client_show', ['id' => $user->getId()]);
        }

        $singleVisitDenial = $this->singleVisitPurchasePolicy->denialReason($user, $plan);
        if ($singleVisitDenial !== null) {
            $this->addFlash('danger', $singleVisitDenial);

            return $this->redirectToRoute('admin_client_show', ['id' => $user->getId()]);
        }

        $startDateRaw = $request->request->get('start_date');
        $startDate = $startDateRaw
            ? new \DateTimeImmutable($startDateRaw)
            : $this->subscriptionQueue->startDateFor($user, $issueClub, $plan);

        $visitsTotalRaw = $request->request->get('visits_total');
        $freezeDaysTotalRaw = $request->request->get('freeze_days_total');

        $subscription = (new Subscription())
            ->setUser($user)
            ->setPlan($plan)
            ->setStartDate($startDate)
            ->setStatus('active')
            ->setVisitsTotal(
                $visitsTotalRaw !== null && $visitsTotalRaw !== ''
                    ? (int) $visitsTotalRaw
                    : $plan->getVisitsCount()
            )
            ->setVisitsUsed(0)
            ->setFreezeDaysTotal(
                $freezeDaysTotalRaw !== null && $freezeDaysTotalRaw !== ''
                    ? (int) $freezeDaysTotalRaw
                    : $this->freezePolicy->freezeDaysTotalForPlan($plan)
            )
            ->setFreezeDaysUsed(0)
            ->setClub($issueClub);

        if ($plan->getDurationDays() !== null) {
            $subscription->setEndDate(
                $startDate->modify('+' . $plan->getDurationDays() . ' days')
            );
        }

        $this->em->persist($subscription);
        $this->em->flush();

        $salePrice = SalePaymentMethodCatalog::isZeroSum($issueType) ? 0.0 : (float) $plan->getPrice();
        $sale = (new Sale())
            ->setUser($user)
            ->setClientName($user->getName())
            ->setProductName(SalePaymentMethodCatalog::productPrefix($issueType) . ': ' . $plan->getName())
            ->setQuantity(1)
            ->setPrice($salePrice)
            ->setTotal($salePrice)
            ->setPaymentMethod($issueType)
            ->setSubscription($subscription)
            ->setClub($issueClub);
        $this->em->persist($sale);
        $this->em->flush();

        $this->addFlash(
            'success',
            sprintf(
                'Абонемент выдан (%s).%s',
                SalePaymentMethodCatalog::label($issueType),
                SubscriptionQueueService::isWaiting($subscription)
                    ? ' У клиента есть действующий абонемент — новый начнёт действовать с ' . $subscription->getStartDate()->format('d.m.Y') . '.'
                    : '',
            ),
        );
        $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        if ($returnStatus !== '') {
            $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode($returnStatus));
        }
        return $redirect;
    }

    #[Route('/plans/{id}/update', name: 'admin_plan_update', methods: ['POST'])]
    public function updatePlan(int $id, Request $request): Response
    {
        $planRepo = $this->em->getRepository(SubscriptionPlan::class);
        $plan = $planRepo->find($id);
        if (!$plan) {
            throw $this->createNotFoundException();
        }

        $name = trim((string) $request->request->get('name', ''));
        if ($name === '') {
            $this->addFlash('danger', 'Укажите название тарифа.');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $duplicate = $planRepo->findOneBy(['name' => $name]);
        if ($duplicate !== null && $duplicate->getId() !== $plan->getId()) {
            $this->addFlash('warning', 'Тариф с названием «' . $name . '» уже есть.');

            return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
        }

        $type = (string) $request->request->get('type', 'unlimited');
        if (!\in_array($type, ['unlimited', 'limited', 'personal'], true)) {
            $type = 'unlimited';
        }

        $durationRaw = $request->request->get('duration_days');
        $visitsRaw = $request->request->get('visits_count');
        $durationDays = $durationRaw !== null && $durationRaw !== '' ? max(0, (int) $durationRaw) : null;
        $visitsCount = $visitsRaw !== null && $visitsRaw !== '' ? max(0, (int) $visitsRaw) : null;
        if ($durationDays === 0) {
            $durationDays = null;
        }
        if ($visitsCount === 0) {
            $visitsCount = null;
        }

        $description = trim((string) $request->request->get('description', ''));
        $details = trim((string) $request->request->get('details', ''));

        $plan
            ->setName($name)
            ->setDescription($description !== '' ? $description : null)
            ->setDetails($details !== '' ? $details : null)
            ->setPrice((float) $request->request->get('price'))
            ->setType($type)
            ->setDurationDays($durationDays)
            ->setVisitsCount($visitsCount)
            ->setIsPopular((bool) $request->request->get('is_popular', false));

        $this->em->flush();

        $issuedCount = $this->em->getRepository(Subscription::class)->count(['plan' => $plan]);
        if ($issuedCount > 0) {
            $this->addFlash(
                'success',
                'Тариф обновлён. Новые условия действуют только для новых абонементов; у ' . $issuedCount . ' выданных клиентов остаются срок, посещения и заморозка на момент покупки.',
            );
        } else {
            $this->addFlash('success', 'Тарифный план обновлён.');
        }

        return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
    }

    #[Route('/plans/{id}/delete', name: 'admin_plan_delete', methods: ['POST'])]
    public function deletePlan(int $id, Request $request): Response
    {
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find($id);
        if ($plan) {
            $force = $request->request->getBoolean('force');
            try {
                $stats = $this->planDeletionService->delete($plan, $force);
                if ($stats['subscriptions'] > 0 || $stats['payments'] > 0) {
                    $this->addFlash(
                        'success',
                        'Тариф «' . $plan->getName() . '» удалён вместе с ' . $stats['subscriptions'] . ' абонемент(ами) и ' . $stats['payments'] . ' платеж(ами).',
                    );
                } else {
                    $this->addFlash('success', 'Тарифный план удалён.');
                }
            } catch (\RuntimeException $e) {
                $issued = $this->planDeletionService->countIssued($plan);
                $payments = $this->planDeletionService->countPayments($plan);
                $this->addFlash(
                    'warning',
                    'Нельзя удалить тариф: выдано абонементов — ' . $issued . ', платежей — ' . $payments . '. '
                    . 'Измените условия кнопкой «Изменить» или подтвердите удаление вместе со связанными записями.',
                );
            }
        }

        return $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
    }

    #[Route('/products/{id}/update', name: 'admin_product_update', methods: ['POST'])]
    public function updateProduct(int $id, Request $request): Response
    {
        $product = $this->em->getRepository(Product::class)->find($id);
        if (!$product) {
            throw $this->createNotFoundException();
        }

        $newCategory = (string) $request->request->get('category', 'service');
        $product->setName((string) $request->request->get('name'))
            ->setDescription($request->request->get('description') ?: null)
            ->setPrice((float) $request->request->get('price'))
            ->setCategory($newCategory);

        $qty = $request->request->get('quantity');
        if ($newCategory === 'goods' && $qty !== null && $qty !== '') {
            $product->setQuantity((int) $qty);
        } elseif ($newCategory === 'service') {
            $product->setQuantity(null);
        }

        $this->em->flush();
        $this->addFlash('success', 'Товар/услуга обновлены.');

        return $this->redirectToRoute('admin_section', ['section' => 'services']);
    }

    #[Route('/settings/club', name: 'admin_settings_club', methods: ['GET', 'POST'])]
    public function settingsClub(Request $request): Response
    {
        $menu = $this->buildMenu();

        $getSetting = function (string $key, string $default = ''): string {
            return $this->clubSettings->get($key) ?? $default;
        };

        if ($request->isMethod('POST')) {
            $form = (string) $request->request->get('form', 'network');

            if ($form === 'access') {
                $enabledModules = $this->clubModules->enabledKeys();
                if ($request->request->get('perco_enabled') === '1' && !\in_array('access', $enabledModules, true)) {
                    $enabledModules[] = 'access';
                } elseif ($request->request->get('perco_enabled') !== '1') {
                    $enabledModules = array_values(array_filter($enabledModules, static fn (string $k) => $k !== 'access'));
                }
                $this->clubModules->saveEnabledKeys($enabledModules);

                $this->persistSetting('perco_base_url', trim((string) $request->request->get('perco_base_url', '')) ?: null);
                $this->persistSetting('perco_login', trim((string) $request->request->get('perco_login', '')) ?: null);
                $percoPass = (string) $request->request->get('perco_password', '');
                if ($percoPass !== '') {
                    $this->persistSetting('perco_password', $percoPass);
                }
                $percoVerify = $request->request->get('perco_verify_ssl') === '1' ? '1' : '0';
                $this->persistSetting('perco_verify_ssl', $percoVerify);
                $this->persistSetting('perco_entry_device_id', trim((string) $request->request->get('perco_entry_device_id', '')) ?: null);
                $this->persistSetting('perco_cmd_number', trim((string) $request->request->get('perco_cmd_number', '')) ?: null);
                $this->persistSetting('perco_cmd_type', trim((string) $request->request->get('perco_cmd_type', '')) ?: null);
                $this->persistSetting('perco_cmd_value', trim((string) $request->request->get('perco_cmd_value', '')) ?: null);
                $this->persistSetting('perco_cmd_param', trim((string) $request->request->get('perco_cmd_param', '')) ?: null);
                $this->em->flush();
                $this->addFlash('success', 'Настройки СКУД сохранены. Остальные поля сети не менялись.');

                return $this->redirectToRoute('admin_settings_club');
            }

            if ($form === 'modules') {
                $enabledModules = $request->request->all('enabled_modules');
                $moduleKeys = \is_array($enabledModules) ? array_map('strval', $enabledModules) : [];
                // Не снимаем access, если СКУД уже включён через отдельную форму.
                if ($this->clubModules->isEnabled('access') && !\in_array('access', $moduleKeys, true)) {
                    $moduleKeys[] = 'access';
                }
                $this->clubModules->saveEnabledKeys($moduleKeys);
                $this->em->flush();
                $this->addFlash('success', 'Модули CRM обновлены.');

                return $this->redirectToRoute('admin_settings_club');
            }

            if ($form === 'beta') {
                $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
                $this->persistSetting(
                    'crm_show_beta_features',
                    $request->request->getBoolean('crm_show_beta_features') ? '1' : '0',
                );
                $this->em->flush();
                $this->addFlash('success', 'Режим beta-разделов обновлён.');

                return $this->redirectToRoute('admin_settings_club');
            }

            // form=network (по умолчанию) — витрина сети, без СКУД.
            $keys = ['name', 'address', 'phone', 'email', 'working_hours', 'amenities', 'latitude', 'longitude', 'promo_home_title', 'promo_home_subtitle', 'offer_url', 'privacy_url', 'visiting_rules_url', 'safety_rules_url', 'shop_tab_order', 'shop_default_tab', 'hide_empty_shop_tabs', 'network_about', 'contact_phone', 'contact_email', 'trainer_rental_amount_rub', 'welcome_banner_url', 'welcome_legal_text'];
            foreach ($keys as $key) {
                $value = trim((string) ($request->request->get($key) ?? ''));
                $this->clubSettings->set($key, $value !== '' ? $value : null);
            }

            $socialLinks = ClubSocialLinks::normalizeFromRequest(
                $request->request->all('social_type'),
                $request->request->all('social_url'),
            );
            $this->clubSettings->set('social_links', ClubSocialLinks::encode($socialLinks));
            $this->clubSettings->set('contact_website', ClubSocialLinks::firstUrlByType($socialLinks, 'website'));
            $this->clubSettings->set('social_vk', ClubSocialLinks::firstUrlByType($socialLinks, 'vk'));
            $this->clubSettings->set('social_telegram', ClubSocialLinks::firstUrlByType($socialLinks, 'telegram'));
            $rentalRub = trim((string) ($request->request->get('trainer_rental_amount_rub') ?? ''));
            if ($rentalRub !== '' && is_numeric($rentalRub)) {
                $amount = (int) round((float) $rentalRub);
                $this->clubSettings->set(
                    'trainer_rental_amount_kopecks',
                    (string) ($amount * 100)
                );
                foreach ($this->em->getRepository(Club::class)->findAll() as $clubEntity) {
                    if (!$clubEntity instanceof Club) {
                        continue;
                    }
                    if ($clubEntity->getTrainerRentalAmountRub() === null || $clubEntity->getTrainerRentalAmountRub() <= 0) {
                        $clubEntity->setTrainerRentalAmountRub(max(1, $amount));
                    }
                }
            }

            $clubPrices = $request->request->all('trainer_rental_club_price');
            if (\is_array($clubPrices) && $clubPrices !== []) {
                foreach ($clubPrices as $clubIdRaw => $priceRaw) {
                    $clubId = (int) $clubIdRaw;
                    if ($clubId <= 0) {
                        continue;
                    }
                    $clubEntity = $this->em->getRepository(Club::class)->find($clubId);
                    if (!$clubEntity instanceof Club) {
                        continue;
                    }
                    $priceTrim = trim((string) $priceRaw);
                    if ($priceTrim === '' || !is_numeric($priceTrim)) {
                        $clubEntity->setTrainerRentalAmountRub(null);
                    } else {
                        $clubEntity->setTrainerRentalAmountRub((int) round((float) $priceTrim));
                    }
                }
            } elseif ($rentalRub !== '' && is_numeric($rentalRub)) {
                $amount = max(1, (int) round((float) $rentalRub));
                foreach ($this->em->getRepository(Club::class)->findAll() as $clubEntity) {
                    if ($clubEntity instanceof Club) {
                        $clubEntity->setTrainerRentalAmountRub($amount);
                    }
                }
            }

            $this->syncPrimaryClubFromSettings();
            $this->em->flush();
            $this->addFlash('success', 'Настройки сети / витрины сохранены. СКУД не менялся.');

            return $this->redirectToRoute('admin_settings_club');
        }

        $socialLinks = ClubSocialLinks::decode($getSetting('social_links', ''));
        if ($socialLinks === []) {
            $socialLinks = ClubSocialLinks::fromLegacy(
                $getSetting('contact_website', ''),
                $getSetting('social_vk', ''),
                $getSetting('social_telegram', ''),
            );
        }

        return $this->render('admin/settings_club.html.twig', [
            'menu' => $menu,
            'current' => 'settings',
            'club_modules' => ClubModuleRegistry::OPTIONAL,
            'enabled_modules' => $this->clubModules->enabledKeys(),
            'crm_show_beta_features' => ($getSetting('crm_show_beta_features', '0') === '1'),
            'social_catalog' => ClubSocialLinks::CATALOG,
            'social_links' => $socialLinks,
            'club' => [
                'name' => $getSetting('name', 'FitnessClub'),
                'address' => $getSetting('address', 'г. Москва, ул. Примерная, д. 1'),
                'phone' => $getSetting('phone', '+7 (495) 123-45-67'),
                'email' => $getSetting('email', 'info@fitnessclub.ru'),
                'working_hours' => $getSetting('working_hours', 'Пн-Пт: 7:00–23:00, Сб-Вс: 9:00–21:00'),
                'amenities' => $getSetting('amenities', 'Тренажёрный зал, Бассейн, Йога'),
                'latitude' => $getSetting('latitude', '55.7558'),
                'longitude' => $getSetting('longitude', '37.6173'),
                'promo_home_title' => $getSetting('promo_home_title', ''),
                'promo_home_subtitle' => $getSetting('promo_home_subtitle', ''),
                'offer_url' => $getSetting('offer_url', ''),
                'trainer_rental_amount_rub' => $getSetting('trainer_rental_amount_rub', '5000'),
                'privacy_url' => $getSetting('privacy_url', ''),
                'visiting_rules_url' => $getSetting('visiting_rules_url', ''),
                'safety_rules_url' => $getSetting('safety_rules_url', ''),
                'shop_tab_order' => $getSetting('shop_tab_order', '["subscriptions","services","goods"]'),
                'shop_default_tab' => $getSetting('shop_default_tab', 'subscriptions'),
                'hide_empty_shop_tabs' => $getSetting('hide_empty_shop_tabs', '1'),
                'network_about' => $getSetting('network_about', ''),
                'contact_phone' => $getSetting('contact_phone', ''),
                'contact_email' => $getSetting('contact_email', ''),
                'welcome_banner_url' => $getSetting('welcome_banner_url', ''),
                'welcome_legal_text' => $getSetting('welcome_legal_text', ''),
                'android_min_version_code' => $getSetting('android_min_version_code', '0'),
                'android_force_update' => $getSetting('android_force_update', '0'),
                'android_update_message' => $getSetting('android_update_message', ''),
                'android_seen_dobrozal' => $getSetting('android_seen_version_ru_worldcashfit_app', '0'),
                'android_seen_academy' => $getSetting('android_seen_version_ru_academywrestling_app', '0'),
                'perco_enabled' => $getSetting('perco_enabled', '0'),
                'perco_base_url' => $getSetting('perco_base_url', ''),
                'perco_login' => $getSetting('perco_login', ''),
                'perco_verify_ssl' => $getSetting('perco_verify_ssl', '1'),
                'perco_entry_device_id' => $getSetting('perco_entry_device_id', ''),
                'perco_cmd_number' => $getSetting('perco_cmd_number', ''),
                'perco_cmd_type' => $getSetting('perco_cmd_type', ''),
                'perco_cmd_value' => $getSetting('perco_cmd_value', ''),
                'perco_cmd_param' => $getSetting('perco_cmd_param', ''),
            ],
            'rental_clubs' => $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    public function testPercoConnection(): Response
    {
        if (!$this->percoWebClient->isConfigured()) {
            $this->addFlash('warning', 'Заполните и сохраните настройки PERCo-Web, включите интеграцию.');

            return $this->redirectToRoute('admin_settings_club');
        }
        try {
            $this->percoWebClient->testAuthentication();
            $this->addFlash('success', 'PERCo-Web: авторизация успешна (токен получен).');
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'PERCo-Web: ошибка — ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_settings_club');
    }

    /**
     * Синхронизация таблицы clubs с «Настройками клуба»,
     * чтобы экран «Мы на карте» / детали клуба совпадали с «О сети и контакты».
     */
    private function syncPrimaryClubFromSettings(): void
    {
        $get = function (string $key, string $default = ''): string {
            return $this->clubSettings->get($key) ?? $default;
        };

        $name = trim($get('name', 'Доброзал'));
        if ($name === '' || $name === 'FitnessClub') {
            $name = 'Доброзал';
        }
        $address = trim($get('address', ''));
        if ($address === '') {
            $address = 'Адрес не указан';
        }

        $amenitiesRaw = trim($get('amenities', ''));
        $amenities = $amenitiesRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $amenitiesRaw))))
            : [];

        $latRaw = trim($get('latitude', ''));
        $lngRaw = trim($get('longitude', ''));
        $lat = is_numeric($latRaw) ? (float) $latRaw : null;
        $lng = is_numeric($lngRaw) ? (float) $lngRaw : null;

        $phone = trim($get('phone', '')) ?: null;
        $email = trim($get('email', '')) ?: null;
        $hours = trim($get('working_hours', '')) ?: null;

        /** @var list<Club> $clubs */
        $clubs = $this->em->getRepository(Club::class)->findBy([], ['id' => 'ASC']);
        $club = $clubs[0] ?? null;
        if (!$club instanceof Club) {
            $club = new Club();
            $this->em->persist($club);
        }

        $club
            ->setName($name)
            ->setAddress($address)
            ->setPhone($phone)
            ->setEmail($email)
            ->setWorkingHours($hours)
            ->setLatitude($lat)
            ->setLongitude($lng)
            ->setAmenitiesJson($amenities !== [] ? json_encode($amenities, \JSON_UNESCAPED_UNICODE) : null);
    }

    private function persistSetting(string $key, ?string $value): void
    {
        $this->clubSettings->set($key, $value);
    }

    #[Route('/documents/upload', name: 'admin_document_upload', methods: ['POST'])]
    public function uploadDocument(Request $request): Response
    {
        $file = $request->files->get('file');
        $name = trim((string) $request->request->get('name', ''));
        $category = trim((string) $request->request->get('category', '')) ?: null;

        if (!$file || !$file->isValid() || $name === '') {
            return $this->redirectToRoute('admin_section', ['section' => 'documents']);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['pdf'], true)) {
            $this->addFlash('warning', 'Допустим только формат PDF.');
            return $this->redirectToRoute('admin_section', ['section' => 'documents']);
        }

        $uploadDir = $this->getParameter('kernel.project_dir') . '/var/uploads/documents';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $filename = bin2hex(random_bytes(8)) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file->getClientOriginalName());
        $file->move($uploadDir, $filename);

        $doc = (new Document())
            ->setName($name)
            ->setFilename($filename)
            ->setCategory($category);
        $this->em->persist($doc);
        $this->em->flush();
        $this->addFlash('success', 'Документ загружен.');

        return $this->redirectToRoute('admin_section', ['section' => 'documents']);
    }

    #[Route('/documents/{id}/delete', name: 'admin_document_delete', methods: ['POST'])]
    public function deleteDocument(int $id): Response
    {
        $doc = $this->em->getRepository(Document::class)->find($id);
        if ($doc) {
            $path = $this->getParameter('kernel.project_dir') . '/var/uploads/documents/' . $doc->getFilename();
            if (file_exists($path)) {
                unlink($path);
            }
            $this->em->remove($doc);
            $this->em->flush();
            $this->addFlash('success', 'Документ удалён.');
        }
        return $this->redirectToRoute('admin_section', ['section' => 'documents']);
    }

    #[Route('/documents/{id}/download', name: 'admin_document_download', methods: ['GET'])]
    public function downloadDocument(int $id): Response
    {
        $doc = $this->em->getRepository(Document::class)->find($id);
        if (!$doc) {
            throw $this->createNotFoundException();
        }
        $path = $this->getParameter('kernel.project_dir') . '/var/uploads/documents/' . $doc->getFilename();
        if (!file_exists($path)) {
            throw $this->createNotFoundException('Файл не найден.');
        }
        return $this->file($path, $doc->getName() . '.pdf');
    }

    #[Route('/promocodes/{id}/delete', name: 'admin_promo_delete', methods: ['POST'])]
    public function deletePromoCode(int $id): Response
    {
        $promo = $this->em->getRepository(PromoCode::class)->find($id);
        if ($promo) {
            $this->em->remove($promo);
            $this->em->flush();
            $this->addFlash('success', 'Промокод удалён.');
        }
        return $this->redirectToRoute('admin_section', ['section' => 'promocodes']);
    }

    #[Route('/promocodes/{id}/toggle', name: 'admin_promo_toggle', methods: ['POST'])]
    public function togglePromoCode(int $id): Response
    {
        $promo = $this->em->getRepository(PromoCode::class)->find($id);
        if ($promo) {
            $promo->setIsActive(!$promo->isActive());
            $this->em->flush();
        }
        return $this->redirectToRoute('admin_section', ['section' => 'promocodes']);
    }

    #[Route('/promocodes/{id}/update', name: 'admin_promo_update', methods: ['POST'])]
    public function updatePromoCode(int $id, Request $request): Response
    {
        $promo = $this->em->getRepository(PromoCode::class)->find($id);
        if (!$promo) {
            throw $this->createNotFoundException();
        }
        $code = strtoupper(trim((string) $request->request->get('code')));
        $discountPercent = $request->request->get('discount_percent') !== '' ? (float) $request->request->get('discount_percent') : null;
        $discountAmount = $request->request->get('discount_amount') !== '' ? (float) $request->request->get('discount_amount') : null;
        if ($code !== '' && ($discountPercent !== null || $discountAmount !== null)) {
            $promo->setCode($code)
                ->setDiscountPercent($discountPercent)
                ->setDiscountAmount($discountAmount)
                ->setValidFrom($request->request->get('valid_from') ? new \DateTimeImmutable($request->request->get('valid_from')) : null)
                ->setValidTo($request->request->get('valid_to') ? new \DateTimeImmutable($request->request->get('valid_to')) : null)
                ->setUsageLimit($request->request->get('usage_limit') !== '' ? (int) $request->request->get('usage_limit') : null);
            $this->em->flush();
            $this->addFlash('success', 'Промокод обновлён.');
        }
        return $this->redirectToRoute('admin_section', ['section' => 'promocodes']);
    }

    #[Route('/promotions/{id}/update', name: 'admin_promotion_update', methods: ['POST'])]
    public function updatePromotion(int $id, Request $request): Response
    {
        $promotion = $this->em->getRepository(Promotion::class)->find($id);
        if (!$promotion) {
            throw $this->createNotFoundException();
        }

        $promotion
            ->setTitle(trim((string) $request->request->get('title', $promotion->getTitle())))
            ->setSubtitle(($request->request->get('subtitle') !== null && trim((string) $request->request->get('subtitle')) !== '') ? trim((string) $request->request->get('subtitle')) : null)
            ->setButtonText($this->promotionButtonText($request))
            ->setActionType($this->normalizePromotionAction((string) $request->request->get('action_type', 'shop')))
            ->setActionValue(($request->request->get('action_value') !== null && trim((string) $request->request->get('action_value')) !== '') ? trim((string) $request->request->get('action_value')) : null)
            ->setButtonsJson($this->promotionButtonsJson($request))
            ->setBgFrom($this->normalizeHexColor((string) $request->request->get('bg_from', $promotion->getBgFrom())))
            ->setBgTo($this->normalizeHexColor((string) $request->request->get('bg_to', $promotion->getBgTo())))
            ->setSortOrder((int) $request->request->get('sort_order', 100))
            ->setIsActive($request->request->get('is_active') === '1');

        $this->applyPromotionImageUpload($request, $promotion);

        $this->em->flush();
        $this->addFlash('success', 'Акция обновлена.');

        return $this->redirectToRoute('admin_section', ['section' => 'promotions']);
    }

    private function normalizePromotionAction(string $raw): string
    {
        $allowed = [
            'shop', 'subscriptions', 'url', 'none', 'schedule', 'trainers', 'club',
            'profile', 'notifications', 'personal', 'diary', 'contract', 'documents',
            'help', 'visits',
        ];

        return in_array($raw, $allowed, true) ? $raw : 'shop';
    }

    private function promotionButtonText(Request $request): string
    {
        if ($request->request->get('hide_button') === '1') {
            return '';
        }
        $text = trim((string) $request->request->get('button_text', ''));

        return $text !== '' ? $text : 'Подробнее';
    }

    /** Строки «Текст | https://...» → JSON кнопок акции. */
    private function promotionButtonsJson(Request $request): ?string
    {
        $raw = (string) $request->request->get('extra_buttons', '');
        $buttons = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '|')) {
                continue;
            }
            [$text, $url] = array_map('trim', explode('|', $line, 2));
            if ($text === '' || $url === '') {
                continue;
            }
            $buttons[] = [
                'text' => mb_substr($text, 0, 40),
                'url' => mb_substr($url, 0, 500),
            ];
        }

        return $buttons === [] ? null : json_encode($buttons, JSON_UNESCAPED_UNICODE);
    }

    #[Route('/promotions/{id}/toggle', name: 'admin_promotion_toggle', methods: ['POST'])]
    public function togglePromotion(int $id): Response
    {
        $promotion = $this->em->getRepository(Promotion::class)->find($id);
        if ($promotion) {
            $wasActive = $promotion->isActive();
            $promotion->setIsActive(!$wasActive);
            $this->em->flush();
            if (!$wasActive && $promotion->isActive()) {
                $this->promoBroadcastNotifier->notifyPromotionActivated($promotion);
            }
        }

        return $this->redirectToRoute('admin_section', ['section' => 'promotions']);
    }

    #[Route('/promotions/{id}/delete', name: 'admin_promotion_delete', methods: ['POST'])]
    public function deletePromotion(int $id): Response
    {
        $promotion = $this->em->getRepository(Promotion::class)->find($id);
        if ($promotion) {
            $this->em->remove($promotion);
            $this->em->flush();
            $this->addFlash('success', 'Акция удалена.');
        }

        return $this->redirectToRoute('admin_section', ['section' => 'promotions']);
    }

    #[Route('/clients/export', name: 'admin_clients_export', priority: 10, methods: ['GET'])]
    public function exportClients(Request $request): Response
    {
        if (!$this->passportAccess->canExportPassportDetails($this->getUser())) {
            throw $this->createAccessDeniedException('Экспорт паспортных данных доступен только администратору.');
        }

        $clients = $this->buildFilteredClientsList($request);
        $format = strtolower((string) $request->query->get('format', 'csv'));
        if ($format === 'xlsx') {
            return $this->exportClientsAsXlsx($clients, $request);
        }

        $response = new StreamedResponse(function () use ($clients) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($handle, ['ID', 'Имя', 'Email', 'Телефон', 'Клуб', 'Адрес клуба', 'Дата рождения', 'Паспорт', 'Бонусы', 'Теги', 'Создан'], ';');
            foreach ($clients as $u) {
                $passport = ($u->getPassportSeries() && $u->getPassportNumber()) ? $u->getPassportSeries() . ' ' . $u->getPassportNumber() : '—';
                $club = $u->getClub();
                fputcsv($handle, [
                    $u->getId(),
                    $u->getName(),
                    $u->getEmail() ?? '',
                    $u->getPhone() ?? '',
                    $club ? $club->getName() : '—',
                    $club ? $club->getAddress() : '—',
                    $u->getDateOfBirth()?->format('d.m.Y') ?? '—',
                    $passport,
                    $u->getBonusPoints(),
                    $this->clientTagNamesJoined($u),
                    $u->getCreatedAt()->format('d.m.Y H:i'),
                ], ';');
            }
            fclose($handle);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="clients_' . date('Y-m-d_H-i') . '.csv"');
        return $response;
    }

    private function exportClientsAsXlsx(array $clients, Request $request): StreamedResponse
    {
        $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : 0;
        $suffix = '';
        if ($clubId > 0) {
            $c = $this->em->getRepository(Club::class)->find($clubId);
            if ($c instanceof Club) {
                $suffix = '_club' . $clubId;
            }
        }
        $filename = 'clients' . $suffix . '_' . date('Y-m-d_H-i') . '.xlsx';

        $response = new StreamedResponse(function () use ($clients) {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Клиенты');
            $headers = [
                'ID', 'ФИО', 'Email', 'Телефон', 'Клуб', 'Адрес клуба', 'Дата рождения', 'Место рождения', 'Пол',
                'Серия паспорта', 'Номер паспорта', 'Кем выдан', 'Дата выдачи', 'Код подразделения',
                'Адрес регистрации', 'Контакт для экстренной связи', 'Бонусы', 'Теги',
                'Верификация паспорта', 'Создан',
            ];
            $sheet->fromArray($headers, null, 'A1');
            $row = 2;
            foreach ($clients as $u) {
                $club = $u->getClub();
                $sheet->fromArray([
                    $u->getId(),
                    $u->getName(),
                    $u->getEmail(),
                    $u->getPhone(),
                    $club ? $club->getName() : '—',
                    $club ? $club->getAddress() : '—',
                    $u->getDateOfBirth()?->format('d.m.Y') ?? '—',
                    $u->getPlaceOfBirth() ?? '—',
                    $u->getGender() ?? '—',
                    $u->getPassportSeries() ?? '—',
                    $u->getPassportNumber() ?? '—',
                    $u->getPassportIssuedBy() ?? '—',
                    $u->getPassportIssueDate()?->format('d.m.Y') ?? '—',
                    $u->getPassportDepartmentCode() ?? '—',
                    $u->getRegistrationAddress() ?? '—',
                    $u->getEmergencyContact() ?? '—',
                    $u->getBonusPoints(),
                    $this->clientTagNamesJoined($u),
                    $u->getPassportVerificationStatus(),
                    $u->getCreatedAt()->format('d.m.Y H:i'),
                ], null, 'A' . $row);
                ++$row;
            }
            foreach (range('A', 'T') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    #[Route('/visits/clear-hall', name: 'admin_visits_clear_hall', methods: ['POST'])]
    public function clearHall(): Response
    {
        $n = $this->occupancy->forceExitAllCurrentlyInside();
        $this->addFlash('success', $n > 0
            ? ('Отмечен выход: ' . $n . ' чел. Счётчик «в зале» обновлён.')
            : 'В зале никого не было.');

        return $this->redirectToRoute('admin_section', ['section' => 'visits']);
    }

    #[Route('/visits/force-exit/{userId}', name: 'admin_visits_force_exit', requirements: ['userId' => '\\d+'], methods: ['POST'])]
    public function forceExitUser(int $userId): Response
    {
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            $this->addFlash('danger', 'Клиент не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'visits']);
        }

        $clubId = null;
        foreach ($this->occupancy->listCurrentlyInside(null, 200) as $row) {
            if (($row['kind'] ?? '') === 'user' && $row['user']?->getId() === $userId) {
                $clubId = $row['club_id'];
                break;
            }
        }
        $club = $clubId !== null ? $this->em->find(Club::class, $clubId) : null;
        $this->occupancy->forceExit($user, $club instanceof Club ? $club : null);
        $this->addFlash('success', 'Выход отмечен для «' . $user->getName() . '».');

        return $this->redirectToRoute('admin_section', ['section' => 'visits']);
    }

    #[Route('/visits/force-exit-staff/{staffId}', name: 'admin_visits_force_exit_staff', requirements: ['staffId' => '\\d+'], methods: ['POST'])]
    public function forceExitStaff(int $staffId): Response
    {
        $staff = $this->em->getRepository(StaffUser::class)->find($staffId);
        if (!$staff instanceof StaffUser) {
            $this->addFlash('danger', 'Тренер не найден.');

            return $this->redirectToRoute('admin_section', ['section' => 'visits']);
        }

        $clubId = null;
        foreach ($this->occupancy->listCurrentlyInside(null, 200) as $row) {
            if (($row['kind'] ?? '') === 'staff' && $row['staff']?->getId() === $staffId) {
                $clubId = $row['club_id'];
                break;
            }
        }
        $club = $clubId !== null ? $this->em->find(Club::class, $clubId) : null;
        $this->occupancy->forceExitStaff($staff, $club instanceof Club ? $club : null);
        $name = trim($staff->getName()) !== '' ? $staff->getName() : $staff->getEmail();
        $this->addFlash('success', 'Выход отмечен для тренера «' . $name . '».');

        return $this->redirectToRoute('admin_section', ['section' => 'visits']);
    }

    #[Route('/visits/export', name: 'admin_visits_export', methods: ['GET'])]
    public function exportVisits(Request $request): StreamedResponse
    {
        $period = $this->visitPeriodResolver->resolve($request->query->all());
        $clubTz = ClubTimezone::zone();
        $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;

        $qb = $this->em->createQueryBuilder()
            ->select('a', 'c', 'au', 'asf')
            ->from(AccessLog::class, 'a')
            ->leftJoin('a.club', 'c')
            ->leftJoin('a.user', 'au')
            ->leftJoin('a.staffUser', 'asf')
            ->where('a.result = :result')
            ->andWhere('a.eventType = :eventType')
            ->andWhere('a.createdAt >= :from')
            ->andWhere('a.createdAt < :to')
            ->setParameter('result', 'granted')
            ->setParameter('eventType', 'entry')
            ->setParameter('from', $period->from)
            ->setParameter('to', $period->toExclusive)
            ->orderBy('a.createdAt', 'DESC');
        if ($clubId) {
            $qb->andWhere('a.club = :club')->setParameter('club', $clubId);
        }

        /** @var list<AccessLog> $visits */
        $visits = $qb->getQuery()->getResult();
        $this->accessLogStaffLinker->attachMissingStaff($visits);
        $visitExits = $this->visitSessions->exitsForEntries($visits);

        // Плоские строки до StreamedResponse — иначе lazy/EM в колбэке даёт пустой файл.
        /** @var array<int, array{name: string, rows: list<list<string|int>>}> $byClub */
        $byClub = [];
        $allRows = [];
        foreach ($visits as $v) {
            $vx = $visitExits[$v->getId() ?? 0] ?? null;
            $club = $v->getClub();
            $clubKey = $club?->getId() ?? 0;
            $clubName = $club?->getName() ?? 'Без клуба';
            if (!isset($byClub[$clubKey])) {
                $byClub[$clubKey] = ['name' => $clubName, 'rows' => []];
            }
            $row = [
                $v->getId() ?? 0,
                $v->getVisitorDisplayName(),
                $v->getVisitorPhone(),
                $clubName,
                $v->getDeviceId() ?? '—',
                $v->getCreatedAt()->setTimezone($clubTz)->format('d.m.Y H:i:s'),
                $vx !== null
                    ? $vx['exit_at']->setTimezone($clubTz)->format('d.m.Y H:i:s') . ($vx['auto'] ? ' (авто)' : '')
                    : '—',
                $vx !== null ? $vx['duration_min'] : '—',
            ];
            $byClub[$clubKey]['rows'][] = $row;
            $allRows[] = $row;
        }

        uasort($byClub, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $usedTitles = ['Все клубы' => true];
        $clubSheets = [];
        foreach ($byClub as $clubBlock) {
            $title = $this->excelSheetTitle($clubBlock['name'], $usedTitles);
            $usedTitles[$title] = true;
            $clubSheets[] = ['title' => $title, 'rows' => $clubBlock['rows']];
        }

        $filename = sprintf(
            'visits_%s_%s.xlsx',
            $period->dateFromYmd(),
            $period->dateToYmdInclusive(),
        );

        $response = new StreamedResponse(function () use ($clubSheets, $allRows): void {
            $spreadsheet = new Spreadsheet();
            $headers = ['ID', 'Кто', 'Телефон', 'Клуб', 'Устройство', 'Вход (Владивосток)', 'Выход (Владивосток)', 'В зале, мин'];

            $summary = $spreadsheet->getActiveSheet();
            $summary->setTitle('Все клубы');
            $summary->fromArray($headers, null, 'A1');
            $r = 2;
            foreach ($allRows as $row) {
                $summary->fromArray($row, null, 'A' . $r);
                ++$r;
            }
            foreach (range('A', 'H') as $col) {
                $summary->getColumnDimension($col)->setAutoSize(true);
            }

            foreach ($clubSheets as $clubSheet) {
                $sheet = $spreadsheet->createSheet();
                $sheet->setTitle($clubSheet['title']);
                $sheet->fromArray($headers, null, 'A1');
                $r = 2;
                foreach ($clubSheet['rows'] as $row) {
                    $sheet->fromArray($row, null, 'A' . $r);
                    ++$r;
                }
                foreach (range('A', 'H') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            }

            $spreadsheet->setActiveSheetIndex(0);
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        });
        $response->headers->set(
            'Content-Type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    /**
     * Имя листа Excel ≤31 символа, без запрещённых символов, уникальное.
     *
     * @param array<string, true> $usedTitles
     */
    private function excelSheetTitle(string $name, array $usedTitles): string
    {
        $title = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', ' ', $name) ?? 'Клуб';
        $title = trim(preg_replace('/\\s+/u', ' ', $title) ?? '') ?: 'Клуб';
        if (mb_strlen($title) > 31) {
            $title = mb_substr($title, 0, 31);
        }
        $base = $title;
        $n = 2;
        while (isset($usedTitles[$title])) {
            $suffix = ' (' . $n . ')';
            $title = mb_substr($base, 0, max(1, 31 - mb_strlen($suffix))) . $suffix;
            ++$n;
        }

        return $title;
    }

    #[Route('/selfservice/export', name: 'admin_selfservice_export', methods: ['GET'])]
    public function exportSelfservice(Request $request): StreamedResponse
    {
        $dateFrom = $request->query->get('date_from') ? new \DateTimeImmutable($request->query->get('date_from')) : (new \DateTimeImmutable('today'))->modify('-7 days');
        $dateToRaw = $request->query->get('date_to') ?: (new \DateTimeImmutable('today'))->format('Y-m-d');
        $dateTo = (new \DateTimeImmutable($dateToRaw))->modify('+1 day');
        $resultFilter = $request->query->get('result', '');
        $qb = $this->em->createQueryBuilder()
            ->select('a')
            ->from(AccessLog::class, 'a')
            ->where('a.createdAt >= :from')
            ->andWhere('a.createdAt < :to')
            ->setParameter('from', $dateFrom)
            ->setParameter('to', $dateTo)
            ->orderBy('a.createdAt', 'DESC');
        if ($resultFilter === 'granted' || $resultFilter === 'denied') {
            $qb->andWhere('a.result = :result')->setParameter('result', $resultFilter);
        }
        $logs = $qb->getQuery()->getResult();

        $response = new StreamedResponse(function () use ($logs) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($handle, ['ID', 'Дата', 'Клиент', 'Телефон', 'Устройство', 'Результат', 'Причина'], ';');
            foreach ($logs as $v) {
                $user = $v->getUser();
                fputcsv($handle, [
                    $v->getId(),
                    $v->getCreatedAt()->format('d.m.Y H:i:s'),
                    $user ? $user->getName() : '—',
                    $user ? $user->getPhone() : '—',
                    $v->getDeviceId() ?? '—',
                    $v->getResult() === 'granted' ? 'Разрешён' : 'Отклонён',
                    $v->getReason() ?? '—',
                ], ';');
            }
            fclose($handle);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="selfservice_' . $dateFrom->format('Y-m-d') . '_' . $dateToRaw . '.csv"');

        return $response;
    }

    #[Route('/sales/export', name: 'admin_sales_export', priority: 30, methods: ['GET'])]
    public function exportSales(Request $request): Response
    {
        $dateFromRaw = trim((string) $request->query->get('date_from', ''));
        $dateToRaw = trim((string) $request->query->get('date_to', ''));
        $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
        $paymentFilter = trim((string) $request->query->get('payment_method', ''));
        $format = strtolower(trim((string) $request->query->get('format', 'xlsx')));
        if (!\in_array($format, ['xlsx', 'csv'], true)) {
            $format = 'xlsx';
        }

        $conn = $this->em->getConnection();
        $hasSaleClub = $this->salesTableHasClubId();

        $sql = 'SELECT s.id, s.client_name, s.product_name, s.quantity, s.price, s.total,
                       s.payment_method, s.created_at,
                       u.name AS user_name'
            . ($hasSaleClub ? ', c.name AS club_name' : ', NULL AS club_name')
            . ' FROM sales s'
            . ' LEFT JOIN users u ON u.id = s.user_id'
            . ($hasSaleClub ? ' LEFT JOIN clubs c ON c.id = s.club_id' : '')
            . ' WHERE 1=1';
        $params = [];

        if ($dateFromRaw !== '') {
            $sql .= ' AND s.created_at >= :dateFrom';
            $params['dateFrom'] = $dateFromRaw . ' 00:00:00';
        }
        if ($dateToRaw !== '') {
            $sql .= ' AND s.created_at < :dateTo';
            $params['dateTo'] = (new \DateTimeImmutable($dateToRaw))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
        if ($paymentFilter !== '') {
            $sql .= ' AND s.payment_method = :pm';
            $params['pm'] = $paymentFilter;
        }
        $productFilter = trim((string) $request->query->get('product', ''));
        if ($productFilter === 'trainer_rental') {
            $sql .= ' AND s.product_name LIKE :trainerRental';
            $params['trainerRental'] = 'Аренда клуба (тренер)%';
        } elseif (str_starts_with($productFilter, 'plan:')) {
            $plan = $this->em->getRepository(SubscriptionPlan::class)->find((int) substr($productFilter, 5));
            if ($plan instanceof SubscriptionPlan) {
                $sql .= ' AND (
                    EXISTS (SELECT 1 FROM subscriptions psub WHERE psub.id = s.subscription_id AND psub.plan_id = :salePlanId)
                    OR (s.subscription_id IS NULL AND s.product_name LIKE :salePlanName)
                )';
                $params['salePlanId'] = $plan->getId();
                $params['salePlanName'] = '%: ' . $plan->getName();
            }
        }
        if ($clubId && $hasSaleClub) {
            $sql .= ' AND (
                s.club_id = :clubId
                OR (s.club_id IS NULL AND EXISTS (
                    SELECT 1 FROM subscriptions sub WHERE sub.id = s.subscription_id AND sub.club_id = :clubId
                ))
                OR (s.club_id IS NULL AND s.subscription_id IS NULL AND u.club_id = :clubId)
            )';
            $params['clubId'] = $clubId;
        } elseif ($clubId && !$hasSaleClub) {
            $sql .= ' AND (
                EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.id = s.subscription_id AND sub.club_id = :clubId)
                OR (s.subscription_id IS NULL AND u.club_id = :clubId)
            )';
            $params['clubId'] = $clubId;
        }

        $sql .= ' ORDER BY s.created_at DESC';

        try {
            $rows = $conn->fetchAllAssociative($sql, $params);
        } catch (\Throwable $e) {
            return new Response(
                'Ошибка экспорта: ' . $e->getMessage(),
                500,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            );
        }

        $sheetRows = [];
        foreach ($rows as $r) {
            $client = (string) (($r['user_name'] ?? '') !== '' && ($r['user_name'] ?? null) !== null
                ? $r['user_name']
                : ($r['client_name'] ?? ''));
            $productName = (string) ($r['product_name'] ?? '');
            $clubName = trim((string) ($r['club_name'] ?? ''));
            if ($clubName === '' && str_starts_with($productName, 'Аренда клуба (тренер)')) {
                $parts = explode(' — ', $productName);
                if (\count($parts) >= 3) {
                    $clubName = trim((string) $parts[\array_key_last($parts)]);
                }
            }
            $sheetRows[] = [
                (int) ($r['id'] ?? 0),
                $client,
                $productName,
                (int) ($r['quantity'] ?? 0),
                round((float) ($r['price'] ?? 0), 2),
                round((float) ($r['total'] ?? 0), 2),
                SalePaymentMethodCatalog::label((string) ($r['payment_method'] ?? '')),
                $clubName,
                $this->formatSqlDateTime((string) ($r['created_at'] ?? '')),
            ];
        }

        $filenameBase = 'sales';
        if ($dateFromRaw !== '') {
            $filenameBase .= '_' . $dateFromRaw;
        }
        if ($dateToRaw !== '') {
            $filenameBase .= '_' . $dateToRaw;
        }
        if ($clubId) {
            $filenameBase .= '_club' . $clubId;
        }
        $filenameBase .= '_n' . \count($sheetRows);

        if ($format === 'csv') {
            // CSV только как запасной вариант; для WPS/Excel лучше xlsx.
            $lines = ['sep=;', 'ID;Клиент;Товар/услуга;Кол-во;Цена;Сумма;Оплата;Клуб;Дата'];
            foreach ($sheetRows as $row) {
                $lines[] = implode(';', array_map(fn ($v) => $this->csvCell((string) $v), $row));
            }
            if ($sheetRows === []) {
                $lines[] = 'нет строк;;;;;;;;';
            }
            $csv = chr(0xEF) . chr(0xBB) . chr(0xBF) . implode("\r\n", $lines) . "\r\n";

            return new Response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $filenameBase . '.csv"',
                'Content-Length' => (string) \strlen($csv),
                'Cache-Control' => 'no-store',
            ]);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Продажи');
        $sheet->fromArray(
            ['ID', 'Клиент', 'Товар/услуга', 'Кол-во', 'Цена', 'Сумма', 'Оплата', 'Клуб', 'Дата'],
            null,
            'A1',
        );
        if ($sheetRows !== []) {
            $sheet->fromArray($sheetRows, null, 'A2');
        } else {
            $sheet->setCellValue('A2', 'Нет продаж за выбранный период');
        }
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'sales_xlsx_');
        if ($tmp === false) {
            return new Response('Не удалось создать временный файл', 500);
        }
        try {
            (new Xlsx($spreadsheet))->save($tmp);
            $binary = file_get_contents($tmp);
        } finally {
            @unlink($tmp);
            $spreadsheet->disconnectWorksheets();
        }
        if ($binary === false || $binary === '') {
            return new Response('Пустой Excel после генерации', 500);
        }

        return new Response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filenameBase . '.xlsx"',
            'Content-Length' => (string) \strlen($binary),
            'Cache-Control' => 'no-store',
        ]);
    }

    private function csvCell(string $value): string
    {
        $value = str_replace(['"', "\r", "\n"], ['""', ' ', ' '], $value);
        if (str_contains($value, ';') || str_contains($value, '"')) {
            return '"' . $value . '"';
        }

        return $value;
    }

    private function formatSqlDateTime(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($raw))->format('d.m.Y H:i');
        } catch (\Throwable) {
            return $raw;
        }
    }

    private function salesTableHasClubId(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $cols = $this->em->getConnection()->createSchemaManager()->listTableColumns('sales');
            $cached = isset($cols['club_id']);
        } catch (\Throwable) {
            $cached = false;
        }

        return $cached;
    }

    /**
     * Фильтр продаж по клубу: sale.club, иначе клуб абонемента / клиента (старые записи без sales.club_id).
     */
    private function applySaleClubFilter(QueryBuilder $qb, ?Club $club): void
    {
        if (!$club instanceof Club) {
            return;
        }
        if (!$this->salesTableHasClubId()) {
            $qb->andWhere(
                '(ss.club = :saleClub) OR (IDENTITY(ss.club) IS NULL AND su.club = :saleClub)'
            )->setParameter('saleClub', $club);

            return;
        }
        $qb->andWhere(
            '(s.club = :saleClub)
             OR (s.club IS NULL AND ss.club = :saleClub)
             OR (s.club IS NULL AND IDENTITY(ss.club) IS NULL AND su.club = :saleClub)'
        )->setParameter('saleClub', $club);
    }

    /**
     * Фильтр «Абонемент» в продажах: plan:{id} — тариф (по абонементу продажи или по названию
     * «…: {тариф}» у старых записей), trainer_rental — аренда клуба тренером.
     *
     * @return string нормализованное значение фильтра ('' = не применён)
     */
    private function applySaleProductFilter(QueryBuilder $qb, string $filter): string
    {
        if ($filter === 'trainer_rental') {
            $qb->andWhere('s.productName LIKE :trainerRental')
                ->setParameter('trainerRental', 'Аренда клуба (тренер)%');

            return $filter;
        }
        if (!str_starts_with($filter, 'plan:')) {
            return '';
        }
        $plan = $this->em->getRepository(SubscriptionPlan::class)->find((int) substr($filter, 5));
        if (!$plan instanceof SubscriptionPlan) {
            return '';
        }
        $qb->andWhere('(IDENTITY(ss.plan) = :salePlanId) OR (s.subscription IS NULL AND s.productName LIKE :salePlanName)')
            ->setParameter('salePlanId', $plan->getId())
            ->setParameter('salePlanName', '%: ' . $plan->getName());

        return $filter;
    }

    #[Route('/{section}', name: 'admin_section', methods: ['GET', 'POST'])]
    public function section(string $section, Request $request): Response
    {
        $menu = $this->buildMenu();
        if (!isset($menu[$section])) {
            throw $this->createNotFoundException();
        }

        if ($section === 'onboarding') {
            $staff = $this->getUser();
            $userId = $staff instanceof StaffUser ? (string) $staff->getId() : 'guest';
            $questData = $this->onboardingQuestCatalog->exportForSections(array_keys($menu));

            return $this->render('admin/onboarding.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'questData' => $questData,
                'questDataJson' => json_encode($questData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
                'userId' => $userId,
            ]);
        }

        // Специальная страница для клиентов с данными из БД
        if ($section === 'clients') {
            $search = trim((string) $request->query->get('q', ''));
            $tagId = $request->query->get('tag_id') ? (int) $request->query->get('tag_id') : null;
            $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
            $subscriptionFilter = trim((string) $request->query->get('subscription', ''));
            $page = max(1, (int) $request->query->get('page', 1));
            $perPage = 50;
            $allTags = $this->em->getRepository(Tag::class)->findBy([], ['name' => 'ASC']);
            $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
            $subscriptionPlans = $this->planCatalog->sortForDisplay(
                $this->em->getRepository(SubscriptionPlan::class)->findAll()
            );
            $totalClients = $this->countFilteredClients($request);
            $totalPages = max(1, (int) ceil($totalClients / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            $clients = $this->buildFilteredClientsList($request, $perPage, ($page - 1) * $perPage);
            $subscriptionSummaries = $this->buildClientSubscriptionSummaries($clients);
            $clientsWithoutSubscriptionCount = $this->countClientsWithoutSubscription();

            return $this->render('admin/clients.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'clients' => $clients,
                'search' => $search,
                'allTags' => $allTags,
                'allClubs' => $allClubs,
                'subscriptionPlans' => $subscriptionPlans,
                'filterTagId' => $tagId,
                'filterClubId' => $clubId,
                'filterSubscription' => $subscriptionFilter,
                'subscriptionSummaries' => $subscriptionSummaries,
                'clientsWithoutSubscriptionCount' => $clientsWithoutSubscriptionCount,
                'page' => $page,
                'perPage' => $perPage,
                'totalClients' => $totalClients,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'subscriptions') {
            $planRepo = $this->em->getRepository(SubscriptionPlan::class);

            if ($request->isMethod('POST')) {
                if ($request->request->get('add_all_plan_templates')) {
                    $added = 0;
                    foreach ($this->planCatalog->all() as $key => $template) {
                        if ($planRepo->findOneBy(['name' => $template['name']]) !== null) {
                            continue;
                        }
                        $plan = new SubscriptionPlan();
                        $this->planCatalog->applyTemplate($plan, $key);
                        $this->em->persist($plan);
                        ++$added;
                    }
                    $this->em->flush();
                    $this->addFlash(
                        $added > 0 ? 'success' : 'info',
                        $added > 0
                            ? 'Добавлено стандартных тарифов: ' . $added . '.'
                            : 'Все стандартные тарифы уже есть в CRM.',
                    );
                } else {
                    $templateKey = (string) $request->request->get('plan_template', '');
                    $template = $this->planCatalog->find($templateKey);
                    if ($template === null) {
                        $this->addFlash('danger', 'Выберите тариф из списка.');
                    } elseif ($planRepo->findOneBy(['name' => $template['name']]) !== null) {
                        $this->addFlash('warning', 'Тариф «' . $template['name'] . '» уже добавлен в CRM.');
                    } else {
                        $plan = new SubscriptionPlan();
                        $this->planCatalog->applyTemplate($plan, $templateKey);
                        $plan->setIsPopular((bool) $request->request->get('is_popular', false));
                        $this->em->persist($plan);
                        $this->em->flush();
                        $this->addFlash('success', 'Тариф «' . $plan->getName() . '» добавлен.');
                    }
                }

                $redirect = $this->redirectToRoute('admin_section', ['section' => 'subscriptions']);
                $sf = $request->query->get('status', '');
                if ($sf !== '') {
                    $redirect->setTargetUrl($redirect->getTargetUrl() . '?status=' . urlencode($sf));
                }

                return $redirect;
            }

            $plans = $this->planCatalog->sortForDisplay($planRepo->findAll());
            $issuedRows = $this->em->createQueryBuilder()
                ->select('IDENTITY(s.plan) AS planId', 'COUNT(s.id) AS cnt')
                ->from(Subscription::class, 's')
                ->groupBy('s.plan')
                ->getQuery()
                ->getArrayResult();
            $issuedByPlan = [];
            foreach ($issuedRows as $row) {
                $issuedByPlan[(int) $row['planId']] = (int) $row['cnt'];
            }
            $statusFilter = $request->query->get('status', '');
            $subsQb = $this->em->createQueryBuilder()
                ->select('s', 'u', 'p', 'c')
                ->from(Subscription::class, 's')
                ->leftJoin('s.user', 'u')
                ->leftJoin('s.plan', 'p')
                ->leftJoin('s.club', 'c')
                ->orderBy('s.id', 'DESC');
            if ($statusFilter === 'active' || $statusFilter === 'frozen' || $statusFilter === 'cancelled') {
                $subsQb->andWhere('s.status = :status')->setParameter('status', $statusFilter);
            } elseif ($statusFilter === 'expired') {
                $today = new \DateTimeImmutable('today');
                $subsQb->andWhere('s.endDate IS NOT NULL')
                    ->andWhere('s.endDate < :today')
                    ->setParameter('today', $today);
            }
            [$subscriptions, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($subsQb, 's', $request);

            return $this->render('admin/subscription_plans.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'plans' => $plans,
                'issuedByPlan' => $issuedByPlan,
                'planTemplates' => $this->planCatalog->all(),
                'availablePlanTemplates' => $this->planCatalog->availableFor($plans),
                'clubs' => $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']),
                'subscriptions' => $subscriptions,
                'statusFilter' => $statusFilter,
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'services') {
            $categoryFilter = $request->query->get('category', '');
            if ($request->isMethod('POST')) {
                $product = (new Product())
                    ->setName($request->request->get('name'))
                    ->setDescription($request->request->get('description') ?: null)
                    ->setPrice((float) $request->request->get('price'))
                    ->setCategory($request->request->get('category', 'service'));

                $this->em->persist($product);
                $this->em->flush();

                $redirect = $this->redirectToRoute('admin_section', ['section' => 'services']);
                if ($categoryFilter !== '') {
                    $redirect->setTargetUrl($redirect->getTargetUrl() . '?category=' . urlencode($categoryFilter));
                }
                return $redirect;
            }

            $products = $this->em->getRepository(Product::class)->findBy([], ['id' => 'ASC']);
            if (in_array($categoryFilter, ['service', 'goods'], true)) {
                $products = array_values(array_filter($products, fn (Product $p) => $p->getCategory() === $categoryFilter));
            }

            return $this->render('admin/products.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'products' => $products,
                'categoryFilter' => $categoryFilter,
            ]);
        }

        if ($section === 'leads') {
            $statusFilter = $request->query->get('status', '');
            $sourceFilter = $request->query->get('source', '');
            $qb = $this->em->createQueryBuilder()
                ->select('l', 'cu')
                ->from(Lead::class, 'l')
                ->leftJoin('l.convertedUser', 'cu')
                ->orderBy('l.id', 'DESC');
            if ($statusFilter !== '' && in_array($statusFilter, ['new', 'trial_scheduled', 'trial_visited', 'converted', 'inactive'], true)) {
                $qb->andWhere('l.status = :status')->setParameter('status', $statusFilter);
            }
            if ($sourceFilter !== '' && LeadSource::isValid($sourceFilter)) {
                $qb->andWhere('l.source = :source')->setParameter('source', $sourceFilter);
            }
            [$leads, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 'l', $request);

            $sourceStats = [];
            foreach (LeadSource::keys() as $srcKey) {
                $sourceStats[$srcKey] = (int) $this->em->getRepository(Lead::class)->count(['source' => $srcKey]);
            }

            $funnel = [
                'new' => $this->em->getRepository(Lead::class)->count(['status' => 'new']),
                'trial_scheduled' => $this->em->getRepository(Lead::class)->count(['status' => 'trial_scheduled']),
                'trial_visited' => $this->em->getRepository(Lead::class)->count(['status' => 'trial_visited']),
                'converted' => $this->em->getRepository(Lead::class)->count(['status' => 'converted']),
                'inactive' => $this->em->getRepository(Lead::class)->count(['status' => 'inactive']),
            ];

            return $this->render('admin/leads.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'leads' => $leads,
                'statusFilter' => $statusFilter,
                'sourceFilter' => $sourceFilter,
                'funnel' => $funnel,
                'sourceStats' => $sourceStats,
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'tasks') {
            $statusFilter = $request->query->get('status', 'open');
            $typeFilter = $request->query->get('type', '');
            $clientId = $request->query->get('client_id') ? (int) $request->query->get('client_id') : null;
            $qb = $this->em->createQueryBuilder()
                ->select('t', 'tc')
                ->from(Task::class, 't')
                ->leftJoin('t.client', 'tc')
                ->orderBy('t.dueAt', 'ASC')
                ->addOrderBy('t.id', 'DESC');
            if ($statusFilter !== 'all' && in_array($statusFilter, ['open', 'in_progress', 'done'], true)) {
                $qb->andWhere('t.status = :status')->setParameter('status', $statusFilter);
            }
            if ($typeFilter !== '' && in_array($typeFilter, ['task', 'call', 'meeting'], true)) {
                $qb->andWhere('t.type = :type')->setParameter('type', $typeFilter);
            }
            $filterClient = null;
            if ($clientId) {
                $filterClient = $this->em->getRepository(User::class)->find($clientId);
                if ($filterClient) {
                    $qb->andWhere('t.client = :filterClient')->setParameter('filterClient', $filterClient);
                }
            }
            [$tasks, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 't', $request);

            return $this->render('admin/tasks.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'tasks' => $tasks,
                'statusFilter' => $statusFilter,
                'typeFilter' => $typeFilter,
                'clientId' => $clientId,
                'filterClient' => $filterClient,
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'sales') {
            // По умолчанию — последние 30 дней (пока пользователь сам не отправил фильтр дат).
            $hasDateQuery = $request->query->has('date_from') || $request->query->has('date_to');
            $dateFromRaw = $request->query->get('date_from');
            $dateToRaw = $request->query->get('date_to');
            if (!$hasDateQuery) {
                $dateFromRaw = (new \DateTimeImmutable('-29 days'))->format('Y-m-d');
                $dateToRaw = (new \DateTimeImmutable('today'))->format('Y-m-d');
            }
            $dateFrom = $dateFromRaw ? new \DateTimeImmutable((string) $dateFromRaw) : null;
            $dateTo = $dateToRaw ? (new \DateTimeImmutable((string) $dateToRaw))->modify('+1 day') : null;
            $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
            $paymentFilter = trim((string) $request->query->get('payment_method', ''));
            $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
            $filterClub = null;
            if ($clubId) {
                $filterClub = $this->em->getRepository(Club::class)->find($clubId);
                if (!$filterClub instanceof Club) {
                    $filterClub = null;
                    $clubId = null;
                }
            }
            $qb = $this->em->createQueryBuilder()
                ->select('s', 'su', 'sp', 'ss')
                ->from(Sale::class, 's')
                ->leftJoin('s.user', 'su')
                ->leftJoin('s.promoCode', 'sp')
                ->leftJoin('s.subscription', 'ss')
                ->orderBy('s.createdAt', 'DESC');
            if ($this->salesTableHasClubId()) {
                $qb->addSelect('sc')->leftJoin('s.club', 'sc');
            }
            if ($dateFrom) {
                $qb->andWhere('s.createdAt >= :from')->setParameter('from', $dateFrom);
            }
            if ($dateTo) {
                $qb->andWhere('s.createdAt < :to')->setParameter('to', $dateTo);
            }
            $this->applySaleClubFilter($qb, $filterClub);
            if ($paymentFilter !== '') {
                $qb->andWhere('s.paymentMethod = :pm')->setParameter('pm', $paymentFilter);
            }
            $productFilter = trim((string) $request->query->get('product', ''));
            $productFilter = $this->applySaleProductFilter($qb, $productFilter);
            $sumQb = clone $qb;
            $sumQb->resetDQLPart('orderBy');
            $filteredTotal = (float) $sumQb
                ->select('COALESCE(SUM(s.total), 0)')
                ->getQuery()
                ->getSingleScalarResult();
            [$sales, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 's', $request);
            $products = $this->em->getRepository(Product::class)->findBy(['isActive' => true], ['name' => 'ASC']);
            $salePlans = $this->planCatalog->sortForDisplay(
                $this->em->getRepository(SubscriptionPlan::class)->findAll()
            );

            return $this->render('admin/sales.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'sales' => $sales,
                'products' => $products,
                'clubs' => $allClubs,
                'salePlans' => $salePlans,
                'filterProduct' => $productFilter,
                'filterClubId' => $clubId,
                'filterPaymentMethod' => $paymentFilter,
                'dateFrom' => $dateFromRaw,
                'dateTo' => $dateToRaw,
                'filteredTotal' => $filteredTotal,
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'bookings') {
            // По умолчанию — сегодня; пустая дата в query = все даты (с пагинацией).
            $bookDateRaw = $request->query->get('date');
            if ($bookDateRaw === null) {
                $bookDate = new \DateTimeImmutable('today');
            } elseif ($bookDateRaw === '') {
                $bookDate = null;
            } else {
                $bookDate = new \DateTimeImmutable((string) $bookDateRaw);
            }
            $qb = $this->em->createQueryBuilder()
                ->select('b', 't', 'bu')
                ->from(Booking::class, 'b')
                ->join('b.training', 't')
                ->leftJoin('b.user', 'bu')
                ->orderBy('t.startAt', 'DESC');
            if ($bookDate) {
                $dayEnd = $bookDate->modify('+1 day');
                $qb->andWhere('t.startAt >= :start')->andWhere('t.startAt < :end')
                    ->setParameter('start', $bookDate)->setParameter('end', $dayEnd);
            }
            [$bookings, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 'b', $request);

            return $this->render('admin/bookings.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'bookings' => $bookings,
                'bookDate' => $bookDate?->format('Y-m-d'),
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'visits') {
            $period = $this->visitPeriodResolver->resolve($request->query->all());
            $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
            $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
            $filterClub = $clubId ? $this->em->getRepository(Club::class)->find($clubId) : null;
            if (!$filterClub instanceof Club) {
                $filterClub = null;
                $clubId = null;
            }
            $visitStats = $this->visitReport->countByClub($period->from, $period->toExclusive);
            $qb = $this->em->createQueryBuilder()
                ->select('a', 'c', 'au', 'asf', 'astr')
                ->from(AccessLog::class, 'a')
                ->leftJoin('a.club', 'c')
                ->leftJoin('a.user', 'au')
                ->leftJoin('a.staffUser', 'asf')
                ->leftJoin('asf.trainer', 'astr')
                ->where('a.result = :result')
                ->andWhere('a.eventType = :eventType')
                ->andWhere('a.createdAt >= :from')
                ->andWhere('a.createdAt < :to')
                ->setParameter('result', 'granted')
                ->setParameter('eventType', 'entry')
                ->setParameter('from', $period->from)
                ->setParameter('to', $period->toExclusive)
                ->orderBy('a.createdAt', 'DESC');
            if ($filterClub instanceof Club) {
                $qb->andWhere('a.club = :club')->setParameter('club', $filterClub);
            }
            [$accessLogs, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 'a', $request, 100);
            $this->accessLogStaffLinker->attachMissingStaff($accessLogs);

            return $this->render('admin/visits.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'visits' => $accessLogs,
                'visitExits' => $this->visitSessions->exitsForEntries($accessLogs),
                'visitPeriod' => $period,
                'visitStats' => $visitStats,
                'clubs' => $allClubs,
                'filterClubId' => $clubId,
                'currentlyInside' => $this->occupancy->countCurrentlyInside($filterClub),
                'currentlyInsideList' => $this->occupancy->listCurrentlyInside($filterClub, 100),
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'schedule') {
            $scheduleDate = $request->query->get('date') ? new \DateTimeImmutable($request->query->get('date')) : new \DateTimeImmutable('today');
            $dayStart = $scheduleDate;
            $dayEnd = $scheduleDate->modify('+1 day');
            $qb = $this->em->createQueryBuilder()
                ->select('t')
                ->from(Training::class, 't')
                ->where('t.startAt >= :start')
                ->andWhere('t.startAt < :end')
                ->setParameter('start', $dayStart)
                ->setParameter('end', $dayEnd)
                ->orderBy('t.startAt', 'ASC');
            $trainings = $qb->getQuery()->getResult();
            $trainers = $this->em->getRepository(Trainer::class)->findBy([], ['id' => 'ASC']);
            $bookingsByTraining = [];
            foreach ($trainings as $t) {
                $bookingsByTraining[$t->getId()] = [];
            }
            if ($trainings !== []) {
                $trainingIds = array_map(static fn (Training $t) => $t->getId(), $trainings);
                /** @var list<Booking> $dayBookings */
                $dayBookings = $this->em->createQueryBuilder()
                    ->select('b', 'bu', 'bt')
                    ->from(Booking::class, 'b')
                    ->join('b.training', 'bt')
                    ->leftJoin('b.user', 'bu')
                    ->where('bt.id IN (:ids)')
                    ->andWhere('b.status IN (:statuses)')
                    ->setParameter('ids', $trainingIds)
                    ->setParameter('statuses', ['confirmed', 'waiting'])
                    ->orderBy('b.bookedAt', 'ASC')
                    ->getQuery()
                    ->getResult();
                foreach ($dayBookings as $booking) {
                    $tid = $booking->getTraining()?->getId();
                    if ($tid === null) {
                        continue;
                    }
                    $bookingsByTraining[$tid][] = $booking;
                }
            }

            return $this->render('admin/schedule.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'trainings' => $trainings,
                'trainers' => $trainers,
                'bookingsByTraining' => $bookingsByTraining,
                'scheduleDate' => $scheduleDate->format('Y-m-d'),
            ]);
        }

        if ($section === 'trainers') {
            $trainers = $this->em->getRepository(Trainer::class)->findBy([], ['id' => 'ASC']);
            $rentalClubs = $this->staffClubRental->catalogClubs();
            $rentalsByTrainerId = [];
            foreach ($trainers as $trainer) {
                $staff = $this->findStaffUserForTrainer($trainer);
                if ($staff === null) {
                    continue;
                }
                $map = [];
                foreach ($this->staffClubRental->rentalsForStaff($staff) as $rental) {
                    $map[$rental->getClub()->getId()] = $rental->getPaidUntil()->format('Y-m-d');
                }
                if ($map !== []) {
                    $rentalsByTrainerId[$trainer->getId()] = $map;
                }
            }

            return $this->render('admin/staff.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'trainers' => $trainers,
                'rentalClubs' => $rentalClubs,
                'rentalsByTrainerId' => $rentalsByTrainerId,
            ]);
        }

        if ($section === 'selfservice') {
            $logDateFrom = $request->query->get('date_from') ? new \DateTimeImmutable($request->query->get('date_from')) : (new \DateTimeImmutable('today'))->modify('-3 days');
            $logDateToRaw = $request->query->get('date_to') ?: (new \DateTimeImmutable('today'))->format('Y-m-d');
            $logDateTo = (new \DateTimeImmutable($logDateToRaw))->modify('+1 day');
            $resultFilter = $request->query->get('result', '');
            $qb = $this->em->createQueryBuilder()
                ->select('a', 'au')
                ->from(AccessLog::class, 'a')
                ->leftJoin('a.user', 'au')
                ->where('a.createdAt >= :from')
                ->andWhere('a.createdAt < :to')
                ->setParameter('from', $logDateFrom)
                ->setParameter('to', $logDateTo)
                ->orderBy('a.createdAt', 'DESC');
            if ($resultFilter === 'granted' || $resultFilter === 'denied') {
                $qb->andWhere('a.result = :result')->setParameter('result', $resultFilter);
            }
            [$logs, $page, $totalItems, $totalPages, $perPage] = $this->paginateQb($qb, 'a', $request, 100);

            return $this->render('admin/selfservice.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'logs' => $logs,
                'dateFrom' => $logDateFrom->format('Y-m-d'),
                'dateTo' => $logDateToRaw,
                'resultFilter' => $resultFilter,
                'page' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'totalPages' => $totalPages,
            ]);
        }

        if ($section === 'analytics') {
            $periodFilter = $request->query->get('period', 'today');
            $todayStart = new \DateTimeImmutable('today');
            $periodEnd = $todayStart->modify('+1 day');
            $periodStart = match ($periodFilter) {
                'week' => $todayStart->modify('-6 days'),
                'month' => $todayStart->modify('first day of this month'),
                default => $todayStart,
            };

            $qb = $this->em->createQueryBuilder();
            $revenuePeriod = (float) (clone $qb)->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $periodStart)->setParameter('end', $periodEnd)
                ->getQuery()->getSingleScalarResult();

            $revenueToday = (float) (clone $qb)->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $todayStart)->setParameter('end', $todayStart->modify('+1 day'))
                ->getQuery()->getSingleScalarResult();

            $weekStart = $todayStart->modify('-6 days');
            $monthStart = $todayStart->modify('first day of this month');
            $revenueWeek = (float) (clone $qb)->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $weekStart)->setParameter('end', $periodEnd)
                ->getQuery()->getSingleScalarResult();

            $revenueMonth = (float) (clone $qb)->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $monthStart)->setParameter('end', $periodEnd)
                ->getQuery()->getSingleScalarResult();

            $visitsPeriod = (int) $this->em->createQueryBuilder()
                ->select('COUNT(a.id)')
                ->from(AccessLog::class, 'a')
                ->where('a.result = :result')
                ->andWhere('a.createdAt >= :start')
                ->andWhere('a.createdAt < :end')
                ->setParameter('result', 'granted')
                ->setParameter('start', $periodStart)
                ->setParameter('end', $periodEnd)
                ->getQuery()->getSingleScalarResult();

            $visitsToday = (int) $this->em->createQueryBuilder()
                ->select('COUNT(a.id)')
                ->from(AccessLog::class, 'a')
                ->where('a.result = :result')
                ->andWhere('a.createdAt >= :start')
                ->andWhere('a.createdAt < :end')
                ->setParameter('result', 'granted')
                ->setParameter('start', $todayStart)
                ->setParameter('end', $todayStart->modify('+1 day'))
                ->getQuery()->getSingleScalarResult();

            $visitsWeek = (int) $this->em->createQueryBuilder()
                ->select('COUNT(a.id)')
                ->from(AccessLog::class, 'a')
                ->where('a.result = :result')
                ->andWhere('a.createdAt >= :start')
                ->andWhere('a.createdAt < :end')
                ->setParameter('result', 'granted')
                ->setParameter('start', $weekStart)
                ->setParameter('end', $periodEnd)
                ->getQuery()->getSingleScalarResult();

            $leadsTotal = (int) $this->em->getRepository(Lead::class)->count([]);
            $leadsConverted = (int) $this->em->getRepository(Lead::class)->count(['status' => 'converted']);
            $conversionRate = $leadsTotal > 0 ? round($leadsConverted / $leadsTotal * 100, 1) : 0;

            $activeSubsCount = (int) $this->em->getRepository(Subscription::class)->count(['status' => 'active']);
            $newSubsToday = (int) $this->em->createQueryBuilder()
                ->select('COUNT(s.id)')
                ->from(Subscription::class, 's')
                ->where('s.startDate >= :start')
                ->andWhere('s.startDate < :end')
                ->setParameter('start', $todayStart)
                ->setParameter('end', $todayStart->modify('+1 day'))
                ->getQuery()->getSingleScalarResult();

            $topProducts = $this->em->createQueryBuilder()
                ->select('s.productName, SUM(s.quantity) as qty, SUM(s.total) as total')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $periodStart)->setParameter('end', $periodEnd)
                ->groupBy('s.productName')
                ->orderBy('total', 'DESC')
                ->setMaxResults(10)
                ->getQuery()->getResult();

            return $this->render('admin/analytics.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'periodFilter' => $periodFilter,
                'revenuePeriod' => $revenuePeriod,
                'visitsPeriod' => $visitsPeriod,
                'revenueToday' => $revenueToday,
                'revenueWeek' => $revenueWeek,
                'revenueMonth' => $revenueMonth,
                'visitsToday' => $visitsToday,
                'visitsWeek' => $visitsWeek,
                'leadsTotal' => $leadsTotal,
                'leadsConverted' => $leadsConverted,
                'conversionRate' => $conversionRate,
                'activeSubsCount' => $activeSubsCount,
                'newSubsToday' => $newSubsToday,
                'topProducts' => $topProducts,
            ]);
        }

        if ($section === 'cashdesk') {
            $cashDate = $request->query->get('date') ? new \DateTimeImmutable($request->query->get('date')) : new \DateTimeImmutable('today');
            $dayStart = $cashDate;
            $dayEnd = $cashDate->modify('+1 day');
            $clubId = $request->query->get('club_id') ? (int) $request->query->get('club_id') : null;
            $allClubs = $this->em->getRepository(Club::class)->findBy([], ['name' => 'ASC']);
            $qbBase = $this->em->createQueryBuilder()
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :start')->andWhere('s.createdAt < :end')
                ->setParameter('start', $dayStart)->setParameter('end', $dayEnd);
            if ($clubId) {
                if ($this->salesTableHasClubId()) {
                    $qbBase->andWhere('s.club = :club')->setParameter('club', $clubId);
                } else {
                    // Колонки ещё нет — не фильтруем по клубу в кассе.
                    $clubId = null;
                }
            }
            $revenueToday = (float) (clone $qbBase)->select('COALESCE(SUM(s.total), 0)')
                ->andWhere('s.paymentMethod NOT IN (:nonRev)')
                ->setParameter('nonRev', [
                    SalePaymentMethodCatalog::BARTER,
                    SalePaymentMethodCatalog::SERVICE,
                    SalePaymentMethodCatalog::BONUS,
                ])
                ->getQuery()->getSingleScalarResult();
            $salesTodayQb = (clone $qbBase)
                ->select('s')
                ->orderBy('s.createdAt', 'DESC');
            if ($this->salesTableHasClubId()) {
                $salesTodayQb->addSelect('sc')->leftJoin('s.club', 'sc');
            }
            $salesToday = $salesTodayQb->getQuery()->getResult();
            $breakdownRaw = (clone $qbBase)
                ->select('s.paymentMethod, SUM(s.total) as totalSum')
                ->groupBy('s.paymentMethod')
                ->getQuery()->getArrayResult();
            $paymentBreakdown = array_map(fn ($r) => ['paymentMethod' => $r['paymentMethod'], 'totalSum' => (float) $r['totalSum']], $breakdownRaw);

            return $this->render('admin/cashdesk.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'revenueToday' => $revenueToday,
                'salesToday' => $salesToday,
                'paymentBreakdown' => $paymentBreakdown,
                'cashDate' => $cashDate->format('Y-m-d'),
                'clubs' => $allClubs,
                'filterClubId' => $clubId,
            ]);
        }

        if ($section === 'warehouse') {
            $products = $this->em->getRepository(Product::class)->findBy([], ['name' => 'ASC']);
            $lowStockProducts = array_values(array_filter($products, fn (Product $p) => $p->getCategory() === 'goods' && $p->getQuantity() !== null && $p->getQuantity() < 5));

            return $this->render('admin/warehouse.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'products' => $products,
                'lowStockProducts' => $lowStockProducts,
            ]);
        }

        if ($section === 'mobileapps') {
            if ($request->isMethod('POST') && $request->request->get('form') === 'app_update') {
                $minCode = trim((string) $request->request->get('android_min_version_code', ''));
                $message = trim((string) $request->request->get('android_update_message', ''));
                $this->clubSettings->set('android_min_version_code', $minCode !== '' ? $minCode : null);
                $this->clubSettings->set('android_update_message', $message !== '' ? $message : null);
                $this->clubSettings->set(
                    'android_force_update',
                    $request->request->getBoolean('android_force_update') ? '1' : '0',
                );
                $this->em->flush();
                $this->addFlash('success', 'Настройки обновления Android сохранены.');

                return $this->redirectToRoute('admin_section', ['section' => 'mobileapps']);
            }

            if ($request->isMethod('POST') && $request->request->get('form') === 'android_reset_seen') {
                $this->clubSettings->set('android_seen_version_ru_worldcashfit_app', '0');
                $this->clubSettings->set('android_seen_version_ru_academywrestling_app', '0');
                $this->em->flush();
                $this->addFlash('success', 'Сброшен «маяк» версии Android. Ложный баннер обновления больше не должен показываться, пока кто-то снова не откроет сборку новее, чем в Play.');

                return $this->redirectToRoute('admin_section', ['section' => 'mobileapps']);
            }

            if ($request->isMethod('POST') && $request->request->get('form') === 'ios_app_update') {
                $iosMinVersion = trim((string) $request->request->get('ios_min_version', ''));
                $iosMessage = trim((string) $request->request->get('ios_update_message', ''));
                $this->clubSettings->set('ios_min_version', $iosMinVersion !== '' ? $iosMinVersion : null);
                $this->clubSettings->set('ios_update_message', $iosMessage !== '' ? $iosMessage : null);
                $this->clubSettings->set(
                    'ios_force_update',
                    $request->request->getBoolean('ios_force_update') ? '1' : '0',
                );
                $this->em->flush();
                $this->addFlash('success', 'Настройки обновления iOS сохранены.');

                return $this->redirectToRoute('admin_section', ['section' => 'mobileapps']);
            }

            $clubName = $this->clubSettings->get('name');
            $clubAddress = $this->clubSettings->get('address');
            $clubConfigured = ($clubName !== null && $clubName !== '') || ($clubAddress !== null && $clubAddress !== '');

            $plansCount = (int) $this->em->getRepository(SubscriptionPlan::class)->count([]);
            $trainersCount = (int) $this->em->getRepository(Trainer::class)->count([]);
            $productsActiveCount = (int) $this->em->getRepository(Product::class)->count(['isActive' => true]);
            $pushTokensCount = (int) $this->em->createQueryBuilder()
                ->select('COUNT(p.id)')
                ->from(\App\Entity\PushToken::class, 'p')
                ->getQuery()->getSingleScalarResult();

            $recentAccessLogs = $this->em->createQueryBuilder()
                ->select('a')
                ->from(AccessLog::class, 'a')
                ->orderBy('a.createdAt', 'DESC')
                ->setMaxResults(15)
                ->getQuery()->getResult();

            return $this->render('admin/mobileapps.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'clubConfigured' => $clubConfigured,
                'plansCount' => $plansCount,
                'trainersCount' => $trainersCount,
                'productsActiveCount' => $productsActiveCount,
                'pushTokensCount' => $pushTokensCount,
                'recentAccessLogs' => $recentAccessLogs,
                'android_min_version_code' => $this->clubSettings->get('android_min_version_code') ?? '0',
                'android_force_update' => $this->clubSettings->get('android_force_update') ?? '0',
                'android_update_message' => $this->clubSettings->get('android_update_message') ?? '',
                'android_seen_dobrozal' => $this->clubSettings->get('android_seen_version_ru_worldcashfit_app') ?? '0',
                'android_seen_academy' => $this->clubSettings->get('android_seen_version_ru_academywrestling_app') ?? '0',
                'ios_min_version' => $this->clubSettings->get('ios_min_version') ?? '',
                'ios_force_update' => $this->clubSettings->get('ios_force_update') ?? '',
                'ios_update_message' => $this->clubSettings->get('ios_update_message') ?? '',
            ]);
        }

        if ($section === 'app_support') {
            $staff = $this->getUser();
            $canMutate = $staff instanceof StaffUser && $this->adminMenuBuilder->canMutateAdmin($staff);

            if ($request->isMethod('POST') && $canMutate) {
                $ticketId = (int) $request->request->get('ticket_id');
                $status = (string) $request->request->get('status');
                if ($ticketId > 0 && in_array($status, SupportTicket::allowedStatuses(), true)) {
                    $ticket = $this->em->find(SupportTicket::class, $ticketId);
                    if ($ticket instanceof SupportTicket) {
                        $ticket->setStatus($status);
                        $this->em->flush();
                        $this->addFlash('success', 'Статус обновлён.');
                    }
                }

                return $this->redirectToRoute('admin_section', ['section' => 'app_support']);
            }

            $tickets = $this->em->createQueryBuilder()
                ->select('t')
                ->from(SupportTicket::class, 't')
                ->orderBy('t.createdAt', 'DESC')
                ->setMaxResults(200)
                ->getQuery()
                ->getResult();

            return $this->render('admin/app_support.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'tickets' => $tickets,
                'canMutate' => $canMutate,
            ]);
        }

        if ($section === 'messengers') {
            return $this->render('admin/messengers.html.twig', [
                'menu' => $menu,
                'current' => $section,
            ]);
        }

        if ($section === 'calls') {
            return $this->render('admin/calls.html.twig', [
                'menu' => $menu,
                'current' => $section,
            ]);
        }

        if ($section === 'comments') {
            $notes = $this->em->createQueryBuilder()
                ->select('n')
                ->from(ClientNote::class, 'n')
                ->orderBy('n.createdAt', 'DESC')
                ->setMaxResults(50)
                ->getQuery()->getResult();
            $leadsWithComments = $this->em->getRepository(Lead::class)->findBy(
                [],
                ['id' => 'DESC'],
                30
            );
            $leadsWithComments = array_filter($leadsWithComments, fn (Lead $l) => $l->getComment() !== null && $l->getComment() !== '');

            return $this->render('admin/comments.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'notes' => $notes,
                'leadsWithComments' => array_values($leadsWithComments),
            ]);
        }

        if ($section === 'deals') {
            $dateFromRaw = $request->query->get('date_from');
            $dateToRaw = $request->query->get('date_to');
            $qb = $this->em->createQueryBuilder()
                ->select('l')
                ->from(Lead::class, 'l')
                ->where('l.status = :status')
                ->setParameter('status', 'converted')
                ->orderBy('l.createdAt', 'DESC');
            if ($dateFromRaw) {
                $qb->andWhere('l.createdAt >= :from')->setParameter('from', new \DateTimeImmutable($dateFromRaw));
            }
            if ($dateToRaw) {
                $qb->andWhere('l.createdAt < :to')->setParameter('to', (new \DateTimeImmutable($dateToRaw))->modify('+1 day'));
            }
            $deals = $qb->getQuery()->getResult();

            return $this->render('admin/deals.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'deals' => $deals,
                'dateFrom' => $dateFromRaw,
                'dateTo' => $dateToRaw,
            ]);
        }

        if ($section === 'documents') {
            $searchQ = trim((string) $request->query->get('q', ''));
            $categoryFilter = trim((string) $request->query->get('category', ''));
            $qb = $this->em->createQueryBuilder()
                ->select('d')
                ->from(Document::class, 'd')
                ->orderBy('d.createdAt', 'DESC');
            if ($searchQ !== '') {
                $qb->andWhere('d.name LIKE :q')->setParameter('q', '%' . $searchQ . '%');
            }
            if ($categoryFilter !== '') {
                $qb->andWhere('d.category LIKE :cat')->setParameter('cat', '%' . $categoryFilter . '%');
            }
            $documents = $qb->getQuery()->getResult();

            return $this->render('admin/documents.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'documents' => $documents,
                'searchQ' => $searchQ,
                'categoryFilter' => $categoryFilter,
            ]);
        }

        if ($section === 'promocodes') {
            if ($request->isMethod('POST')) {
                $code = strtoupper(trim((string) $request->request->get('code')));
                $discountPercent = $request->request->get('discount_percent') !== '' ? (float) $request->request->get('discount_percent') : null;
                $discountAmount = $request->request->get('discount_amount') !== '' ? (float) $request->request->get('discount_amount') : null;
                $validFromRaw = $request->request->get('valid_from');
                $validToRaw = $request->request->get('valid_to');
                $usageLimit = $request->request->get('usage_limit') !== '' ? (int) $request->request->get('usage_limit') : null;

                if ($code !== '' && ($discountPercent !== null || $discountAmount !== null)) {
                    $promo = (new PromoCode())
                        ->setCode($code)
                        ->setDiscountPercent($discountPercent)
                        ->setDiscountAmount($discountAmount)
                        ->setValidFrom($validFromRaw ? new \DateTimeImmutable($validFromRaw) : null)
                        ->setValidTo($validToRaw ? new \DateTimeImmutable($validToRaw) : null)
                        ->setUsageLimit($usageLimit);
                    $this->em->persist($promo);
                    $this->em->flush();
                    $this->addFlash('success', 'Промокод создан.');
                }
                return $this->redirectToRoute('admin_section', ['section' => 'promocodes']);
            }

            $promoCodes = $this->em->getRepository(PromoCode::class)->findBy([], ['createdAt' => 'DESC']);

            return $this->render('admin/promocodes.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'promoCodes' => $promoCodes,
            ]);
        }

        if ($section === 'promotions') {
            if ($request->isMethod('POST')) {
                $title = trim((string) $request->request->get('title', ''));
                if ($title !== '') {
                    $promotion = (new Promotion())
                        ->setTitle($title)
                        ->setSubtitle(($request->request->get('subtitle') !== null && trim((string) $request->request->get('subtitle')) !== '') ? trim((string) $request->request->get('subtitle')) : null)
                        ->setButtonText($this->promotionButtonText($request))
                        ->setActionType($this->normalizePromotionAction((string) $request->request->get('action_type', 'shop')))
                        ->setActionValue(($request->request->get('action_value') !== null && trim((string) $request->request->get('action_value')) !== '') ? trim((string) $request->request->get('action_value')) : null)
                        ->setButtonsJson($this->promotionButtonsJson($request))
                        ->setBgFrom($this->normalizeHexColor((string) $request->request->get('bg_from', '#F97316')))
                        ->setBgTo($this->normalizeHexColor((string) $request->request->get('bg_to', '#3B82F6')))
                        ->setSortOrder((int) $request->request->get('sort_order', 100))
                        ->setIsActive($request->request->get('is_active') === '1');

                    $this->applyPromotionImageUpload($request, $promotion);
                    $this->em->persist($promotion);
                    $this->em->flush();
                    $this->addFlash('success', 'Акция создана.');
                } else {
                    $this->addFlash('warning', 'Укажите заголовок акции.');
                }

                return $this->redirectToRoute('admin_section', ['section' => 'promotions']);
            }

            $promotions = $this->em->getRepository(Promotion::class)->findBy([], ['sortOrder' => 'ASC', 'id' => 'DESC']);

            return $this->render('admin/promotions.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'promotions' => $promotions,
            ]);
        }

        if ($section === 'tags') {
            $tags = $this->em->getRepository(Tag::class)->findBy([], ['name' => 'ASC']);
            return $this->render('admin/tags.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'tags' => $tags,
            ]);
        }

        if ($section === 'client_groups') {
            $groups = $this->em->getRepository(ClientGroup::class)->findBy([], ['name' => 'ASC']);

            return $this->render('admin/client_groups.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'groups' => $groups,
            ]);
        }

        if ($section === 'finance') {
            $dateFromRaw = $request->query->get('date_from') ?: (new \DateTimeImmutable('first day of this month'))->format('Y-m-d');
            $dateToRaw = $request->query->get('date_to') ?: (new \DateTimeImmutable('last day of this month'))->format('Y-m-d');
            $dateFrom = new \DateTimeImmutable($dateFromRaw);
            $dateTo = (new \DateTimeImmutable($dateToRaw))->modify('+1 day');

            $income = (float) $this->em->createQueryBuilder()
                ->select('COALESCE(SUM(s.total), 0)')
                ->from(Sale::class, 's')
                ->where('s.createdAt >= :from')->andWhere('s.createdAt < :to')
                ->setParameter('from', $dateFrom)->setParameter('to', $dateTo)
                ->getQuery()->getSingleScalarResult();

            $expenses = $this->em->getRepository(Expense::class)->findBy(
                [],
                ['date' => 'DESC', 'id' => 'DESC'],
                100
            );
            $dateToExclusive = (new \DateTimeImmutable($dateToRaw))->modify('+1 day');
            $expensesInPeriod = array_values(array_filter($expenses, fn (Expense $e) => $e->getDate() >= $dateFrom && $e->getDate() < $dateToExclusive));
            $expenseTotal = array_sum(array_map(fn (Expense $e) => $e->getAmount(), $expensesInPeriod));

            return $this->render('admin/finance.html.twig', [
                'menu' => $menu,
                'current' => $section,
                'dateFrom' => $dateFrom->format('Y-m-d'),
                'dateTo' => $dateToRaw,
                'income' => $income,
                'expenseTotal' => $expenseTotal,
                'profit' => $income - $expenseTotal,
                'expenses' => $expensesInPeriod,
                'allExpenses' => array_slice($expenses, 0, 50),
            ]);
        }

        if ($section === 'settings') {
            return $this->render('admin/settings.html.twig', [
                'menu' => $menu,
                'current' => $section,
            ]);
        }

        return $this->render('admin/section.html.twig', [
            'menu' => $menu,
            'current' => $section,
            'title' => $menu[$section],
        ]);
    }

    /**
     * @return array{0: list<object>, 1: int, 2: int, 3: int, 4: int} [items, page, total, totalPages, perPage]
     */
    private function paginateQb(QueryBuilder $qb, string $alias, Request $request, int $perPage = 50): array
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $countQb = clone $qb;
        $countQb->resetDQLPart('orderBy');
        $countQb->select('COUNT(DISTINCT ' . $alias . '.id)');
        $total = (int) $countQb->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $items = $qb
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return [$items, $page, $total, $totalPages, $perPage];
    }

    private function normalizeHexColor(string $value): string
    {
        $c = strtoupper(trim($value));
        if (!str_starts_with($c, '#')) {
            $c = '#' . $c;
        }
        if (!preg_match('/^#[0-9A-F]{6}$/', $c)) {
            return '#F97316';
        }
        return $c;
    }

    private function applyPromotionImageUpload(Request $request, Promotion $promotion): void
    {
        $file = $request->files->get('image_file');
        if (!$file instanceof UploadedFile) {
            return;
        }
        if (!$file->isValid()) {
            if ($file->getError() !== \UPLOAD_ERR_NO_FILE) {
                $this->addFlash('warning', 'Изображение не принято: ' . $file->getErrorMessage());
            }

            return;
        }
        try {
            $promotion->setImagePath($this->storePromotionImage($file));
        } catch (\Throwable $e) {
            $this->addFlash('warning', $e->getMessage());
        }
    }

    private function applyTrainerPhotoUpload(Request $request, Trainer $trainer, bool $replaceExisting = false): void
    {
        $file = $request->files->get('photo') ?? $request->files->get('photo_file');
        if (!$file instanceof UploadedFile) {
            if ($replaceExisting) {
                $this->addFlash('warning', 'Выберите файл фото (jpg, png, webp).');
            }

            return;
        }
        if (!$file->isValid()) {
            if ($file->getError() !== \UPLOAD_ERR_NO_FILE) {
                $this->addFlash('warning', 'Фото не принято: ' . $file->getErrorMessage());
            }

            return;
        }
        try {
            $old = $trainer->getPhotoUrl();
            $path = $this->storeTrainerPhoto($file);
            $trainer->setPhotoUrl($path);
            if ($old !== null && $old !== $path) {
                $this->removeTrainerPhotoFile($old);
            }
        } catch (\Throwable $e) {
            $this->addFlash('warning', $e->getMessage());
        }
    }

    private function storeTrainerPhoto(UploadedFile $file): string
    {
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($file->getClientOriginalName(), \PATHINFO_EXTENSION));
        if (!\in_array($ext, $allowed, true)) {
            try {
                $g = strtolower((string) ($file->guessExtension() ?: ''));
                if (\in_array($g, $allowed, true)) {
                    $ext = $g;
                }
            } catch (\Throwable) {
            }
        }
        if (!\in_array($ext, $allowed, true)) {
            throw new \RuntimeException('Формат фото: jpg, png, webp.');
        }

        $uploadsDir = $this->getParameter('kernel.project_dir') . '/public/uploads/trainers';
        if (!is_dir($uploadsDir) && !mkdir($uploadsDir, 0775, true) && !is_dir($uploadsDir)) {
            throw new \RuntimeException('Не удалось создать директорию для фото.');
        }

        $filename = 'trainer_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $file->move($uploadsDir, $filename);

        return '/uploads/trainers/' . $filename;
    }

    private function removeTrainerPhotoFile(?string $photoUrl): void
    {
        if ($photoUrl === null || trim($photoUrl) === '') {
            return;
        }
        $path = trim($photoUrl);
        // Удаляем только локальные загрузки, внешние URL не трогаем.
        if (!str_starts_with($path, '/uploads/trainers/')) {
            return;
        }
        $absolute = $this->getParameter('kernel.project_dir') . '/public' . $path;
        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }

    private function storePromotionImage(UploadedFile $file): string
    {
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        // Имя файла — без symfony/mime; guessExtension() без пакета symfony/mime даёт предупреждение/сбой.
        $ext = strtolower(pathinfo($file->getClientOriginalName(), \PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            try {
                $g = strtolower((string) ($file->guessExtension() ?: ''));
                if (in_array($g, $allowed, true)) {
                    $ext = $g;
                }
            } catch (\Throwable) {
                // нет MimeTypes — остаёмся по имени файла
            }
        }
        if (!in_array($ext, $allowed, true)) {
            throw new \RuntimeException('Формат изображения: jpg, png, webp (расширение файла: ' . ($ext !== '' ? $ext : 'не определено') . ').');
        }

        $uploadsDir = $this->getParameter('kernel.project_dir') . '/public/uploads/promotions';
        if (!is_dir($uploadsDir) && !mkdir($uploadsDir, 0775, true) && !is_dir($uploadsDir)) {
            throw new \RuntimeException('Не удалось создать директорию для изображений.');
        }

        $filename = 'promo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $file->move($uploadsDir, $filename);

        return '/uploads/promotions/' . $filename;
    }
}

