<?php

namespace App\Controller\Api;

use App\Entity\AccessAlarm;
use App\Entity\AccessLog;
use App\Entity\Club;
use App\Entity\GatewayCommand;
use App\Entity\GuestPass;
use App\Entity\StaffNotification;
use App\Entity\StaffUser;
use App\Entity\User;
use App\Service\Integration\FitnessClubEntryQrTimestamp;
use App\Service\Integration\WiegandEntryQrCodec;
use App\Service\Integration\SubscriptionGateResolver;
use App\Service\Api\SubscriptionLifecycleService;
use App\Service\Reports\OccupancyService;
use App\Service\Security\AccessAlarmNotifier;
use App\Service\Staff\StaffClubRentalService;
use App\Service\Staff\StaffEventNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Точки входа для ПК-шлюза, который ставится В КАЖДОМ КЛУБЕ (франшиза).
 *
 * Авторизация: Authorization: Bearer <Club.gatewayToken>
 *
 * Архитектура:
 *  1. Шлюз получает QR (с приложения / считывателя) → POST /api/v1/gateway/access/entry (вход)
 *     или POST /api/v1/gateway/access/exit (выход тем же форматом FITNESSCLUB:ENTRY:… что и на входе).
 *     Если клиент уже в зале (последнее granted-событие сегодня — entry), повторный вызов /entry
 *     автоматически фиксируется как exit без списания посещения (один турникет на вход/выход).
 *     На входе CRM валидирует QR, проверяет абонемент, пишет AccessLog, возвращает open_device — параметры
 *     команды для локального PERCo. Шлюз сам шлёт команду в LAN PERCo-Web (см. perco_client.py).
 *     На выходе — только фиксация события выхода в журнале (без проверки абонемента), ответ access_granted: true.
 *  2. Шлюз опрашивает GET /api/v1/gateway/commands (короткий poll ~2 c) и выполняет приходящие команды
 *     (в т.ч. «Открыть дверь» из админки CRM), затем подтверждает /commands/{id}/ack.
 *     Важно: CRM работает на PHP-FPM с несколькими воркерами — длинный long-poll на одном
 *     php -S блокировал бы все mobile/API запросы.
 *  3. Шлюз шлёт heartbeat — POST /api/v1/gateway/heartbeat — для мониторинга связности.
 *
 * Зачем такая схема: облачная CRM не имеет (и не должна иметь) сетевого доступа в LAN
 * каждого клуба. Локальный шлюз снимает требования к VPN и публикации PERCo наружу.
 */
#[Route('/api/v1/gateway')]
class GatewayController extends AbstractController
{
    private const LONG_POLL_SECONDS = 2.0;
    private const POLL_INTERVAL_US = 400_000;
    private const COMMAND_BATCH_LIMIT = 5;
    /** Эхо PERCo / двойной скан того же QR — не писать второй лог. */
    private const QR_DEDUPE_SECONDS = 90;
    /** Сразу после входа не считать повторный скан выходом (эхо считывателя). */
    private const EXIT_GRACE_SECONDS = 45;
    /** Ручной сканер на ресепшене: эха PERCo нет, QR в приложении меняется каждые 15 с. */
    private const RECEPTION_QR_DEDUPE_SECONDS = 15;
    private const RECEPTION_EXIT_GRACE_SECONDS = 10;

    private int $qrDedupeSeconds = self::QR_DEDUPE_SECONDS;
    private int $exitGraceSeconds = self::EXIT_GRACE_SECONDS;

    private const ALARM_TYPES = [
        AccessAlarm::TYPE_TAILGATING,
        AccessAlarm::TYPE_GROUP_ENTRY,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriptionGateResolver $subscriptionGateResolver,
        private readonly SubscriptionLifecycleService $subscriptionLifecycle,
        private readonly AccessAlarmNotifier $accessAlarmNotifier,
        private readonly StaffEventNotifier $staffEventNotifier,
        private readonly OccupancyService $occupancyService,
        private readonly StaffClubRentalService $clubRentals,
    ) {
    }

    #[Route('/access/entry', name: 'api_gateway_access_entry', methods: ['POST'])]
    public function entry(Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $qr = (string) ($data['qr'] ?? '');
        $deviceId = isset($data['device_id']) ? (string) $data['device_id'] : ('club-' . $club->getId());
        // false — раздельные считыватели: повторный скан на входе не пишет exit.
        $allowExitToggle = !\array_key_exists('allow_exit_toggle', $data)
            || filter_var($data['allow_exit_toggle'], \FILTER_VALIDATE_BOOLEAN);
        $reception = filter_var($data['reception'] ?? false, \FILTER_VALIDATE_BOOLEAN);
        $this->qrDedupeSeconds = $reception ? self::RECEPTION_QR_DEDUPE_SECONDS : self::QR_DEDUPE_SECONDS;
        $this->exitGraceSeconds = $reception ? self::RECEPTION_EXIT_GRACE_SECONDS : self::EXIT_GRACE_SECONDS;

        $log = (new AccessLog())
            ->setRawData($qr)
            ->setDeviceId($deviceId)
            ->setEventType('entry')
            ->setResult('denied')
            ->setClub($club);

        $entryParsed = $this->parseGatewayEntryQr($qr);
        if ($entryParsed === null) {
            return $this->denied($log, 'invalid_format', 400);
        }

        if ($entryParsed['kind'] === 'guest') {
            return $this->handleGuestPassEntry($club, $entryParsed['parts'], $log);
        }

        if ($entryParsed['kind'] === 'staff') {
            return $this->handleStaffEntry($club, $entryParsed['parts'], $log, $allowExitToggle);
        }

        // Wiegand (7 цифр): в payload нет признака «клиент/тренер» — только id % 10000.
        // Разные приложения дают одинаковые цифры; при коллизии с клиентом приоритет — тренер
        // с активной арендой на этот зал (иначе staffapp блокировался бы из‑за чужого абонемента).
        if ($entryParsed['kind'] === 'wiegand') {
            $uidMod = (int) $entryParsed['user_id'];
            $staffMatches = $this->findStaffWithValidRentalByWiegandMod($club, $uidMod);
            if (\count($staffMatches) > 1) {
                return $this->denied($log, 'ambiguous_qr', 409, ['club_id' => $club->getId()]);
            }
            if ($staffMatches !== []) {
                return $this->grantStaffEntryValidated($club, $staffMatches[0], $log, $allowExitToggle);
            }
            // Иначе — клиентский путь ниже (тот же user_id / timestamp из Wiegand).
        }

        $userId = $entryParsed['user_id'];
        $timestamp = $entryParsed['timestamp_ms'];
        $timeSegment = $entryParsed['time_segment'];

        /** @var User|null $user */
        $user = $this->em->getRepository(User::class)->find($userId);
        if (!$user) {
            return $this->denied($log, 'user_not_found', 404);
        }

        $log->setUser($user);

        if ($user->isBlocked()) {
            return $this->denied($log, 'user_blocked', 403);
        }

        // Тот же QR уже прошёл (скан + эхо PERCo) — не плодим entry/exit и не списываем посещение.
        $dup = $this->occupancyService->findRecentGrantedByRawQr($qr, $this->qrDedupeSeconds);
        if ($dup !== null) {
            $passage = ($dup['event_type'] === 'exit') ? 'exit' : 'entry';

            return $this->json($this->grantedPayload($club, [
                'access_granted' => true,
                'reason' => 'ok',
                'passage' => $passage,
                'duplicate' => true,
                'duplicate_reason' => 'same_qr',
                'success' => true,
                'user' => [
                    'id' => 'user-' . $user->getId(),
                    'name' => $user->getName(),
                    'phone' => $user->getPhone(),
                ],
            ]));
        }

        // Выход: повторный скан с НОВЫМ QR, если человек уже в зале (один считыватель).
        // При allow_exit_toggle=false (раздельные вход/выход) — отказ already_inside, не exit.
        if ($this->occupancyService->isUserCurrentlyInside($user, null)) {
            if (!$allowExitToggle) {
                return $this->denied($log, 'already_inside', 403);
            }

            $sinceEntry = $this->occupancyService->secondsSinceLastGrantedEntry($user, null);
            if ($sinceEntry !== null && $sinceEntry < $this->exitGraceSeconds) {
                return $this->json($this->grantedPayload($club, [
                    'access_granted' => true,
                    'reason' => 'ok',
                    'passage' => 'entry',
                    'duplicate' => true,
                    'duplicate_reason' => 'just_entered',
                    'seconds_since_entry' => $sinceEntry,
                    'exit_grace_seconds' => $this->exitGraceSeconds,
                    'success' => true,
                    'user' => [
                        'id' => 'user-' . $user->getId(),
                        'name' => $user->getName(),
                        'phone' => $user->getPhone(),
                    ],
                ]));
            }

            $log->setEventType('exit')
                ->setResult('granted')
                ->setReason('ok');
            $this->em->persist($log);
            $this->em->flush();
            $this->occupancyService->notifyPresenceChanged($club);

            return $this->json($this->grantedPayload($club, [
                'access_granted' => true,
                'reason' => 'ok',
                'passage' => 'exit',
                'success' => true,
                'user' => [
                    'id' => 'user-' . $user->getId(),
                    'name' => $user->getName(),
                    'phone' => $user->getPhone(),
                ],
            ]));
        }

        // Окно валидности QR — только для входа; выход время не проверяет.
        $nowMs = (int) (microtime(true) * 1000);
        $deltaMs = abs($nowMs - $timestamp);
        if (!FitnessClubEntryQrTimestamp::isFresh($timestamp, $nowMs)) {
            return $this->denied($log, 'qr_expired', 400, [
                'delta_ms' => $deltaMs,
                'server_now_ms' => $nowMs,
                'qr_timestamp_ms' => $timestamp,
                'qr_time_segment' => $timeSegment,
            ]);
        }

        [$activeSub, $deny] = $this->subscriptionGateResolver->resolveForEntry($user, $club);
        if (!$activeSub) {
            $reason = match ($deny) {
                'wrong_club' => 'subscription_wrong_club',
                'visits_exhausted' => 'visits_exhausted',
                default => 'no_active_subscription',
            };

            return $this->denied($log, $reason, 403, $deny === 'wrong_club' ? ['club_id' => $club->getId()] : []);
        }

        if (!$this->subscriptionLifecycle->consumeVisitForEntry($activeSub)) {
            return $this->denied($log, 'visits_exhausted', 403);
        }

        $log->setResult('granted')->setReason('ok');
        $this->em->persist($log);
        $this->em->flush();
        $this->occupancyService->notifyPresenceChanged($club);

        return $this->json($this->grantedPayload($club, [
            'access_granted' => true,
            'reason' => 'ok',
            'passage' => 'entry',
            'user' => [
                'id' => 'user-' . $user->getId(),
                'name' => $user->getName(),
                'phone' => $user->getPhone(),
            ],
        ]));
    }

    /**
     * Выход из зала по тому же QR, что и для входа (FITNESSCLUB:ENTRY:…), без проверки абонемента —
     * как {@see AccessController::exit} для шлюза с Bearer gateway_token клуба.
     */
    #[Route('/access/exit', name: 'api_gateway_access_exit', methods: ['POST'])]
    public function exit(Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $qr = (string) ($data['qr'] ?? '');
        $deviceId = isset($data['device_id']) ? (string) $data['device_id'] : ('club-' . $club->getId());

        $log = (new AccessLog())
            ->setRawData($qr)
            ->setDeviceId($deviceId)
            ->setEventType('exit')
            ->setResult('denied')
            ->setClub($club);

        $parts = explode(':', $qr);
        if (count($parts) >= 3 && $parts[0] === 'FITNESSCLUB' && $parts[1] === 'STAFF') {
            return $this->handleStaffExit($club, $parts, $log);
        }

        if (WiegandEntryQrCodec::isPayload($qr)) {
            // Выход: без окна 15 с — достаточно checksum и UUUU (как parseGatewayExitUserId ниже).
            $uidMod = WiegandEntryQrCodec::userIdModFromPayload($qr);
            if ($uidMod === null) {
                return $this->denied($log, 'invalid_format', 400);
            }
            $staffMatches = $this->findStaffWithValidRentalByWiegandMod($club, $uidMod);
            if (\count($staffMatches) > 1) {
                return $this->denied($log, 'ambiguous_qr', 409, ['club_id' => $club->getId()]);
            }
            if ($staffMatches !== []) {
                return $this->grantStaffExit($club, $staffMatches[0], $log);
            }
        }

        $userId = $this->parseGatewayExitUserId($qr);
        if ($userId === null) {
            return $this->denied($log, 'invalid_format', 400);
        }

        /** @var User|null $user */
        $user = $this->em->getRepository(User::class)->find($userId);
        if ($user) {
            $log->setUser($user);
        }

        $log->setResult('granted')->setReason('ok');
        $this->em->persist($log);
        $this->em->flush();
        $this->occupancyService->notifyPresenceChanged($club);

        $payload = [
            'access_granted' => true,
            'reason' => 'ok',
            'passage' => 'exit',
            'success' => true,
        ];
        if ($user) {
            $payload['user'] = [
                'id' => 'user-' . $user->getId(),
                'name' => $user->getName(),
                'phone' => $user->getPhone(),
            ];
        }

        return $this->json($this->grantedPayload($club, $payload));
    }

    /**
     * Тревога доступа от шлюза клуба: камера зафиксировала проход вдвоём по одному QR (tailgating).
     *
     * Дверь уже открыта СКУД по одному QR; событие — только уведомление (не блокирует проход).
     * Тело: { type, qr, user_id?, device_id?, people_count, details? }.
     */
    #[Route('/access/alarm', name: 'api_gateway_access_alarm', methods: ['POST'])]
    public function alarm(Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $qr = (string) ($data['qr'] ?? '');
        $type = $this->normalizeAlarmType((string) ($data['type'] ?? AccessAlarm::TYPE_TAILGATING));
        $deviceId = isset($data['device_id']) ? (string) $data['device_id'] : ('club-' . $club->getId());
        $peopleCount = max(2, (int) ($data['people_count'] ?? 2));
        $details = is_array($data['details'] ?? null) ? $data['details'] : [];

        $user = $this->resolveUserFromQr($qr, $data['user_id'] ?? null, $club);

        $alarm = (new AccessAlarm())
            ->setClub($club)
            ->setUser($user)
            ->setType($type)
            ->setDeviceId($deviceId)
            ->setPeopleCount($peopleCount)
            ->setRawData($qr !== '' ? mb_substr($qr, 0, 255) : null)
            ->setDetails($details !== [] ? $details : null)
            ->setAccessLog($this->findRecentEntryLog($club, $user));

        $this->em->persist($alarm);
        $this->em->flush();

        try {
            $this->accessAlarmNotifier->notifyTailgating($alarm);
        } catch (\Throwable) {
            // Уведомления не должны ронять приём тревоги: событие уже сохранено.
        }

        return $this->json([
            'ok' => true,
            'alarm_id' => $alarm->getId(),
            'people_count' => $peopleCount,
        ]);
    }

    private function resolveUserFromQr(string $qr, mixed $userIdInput, ?Club $club = null): ?User
    {
        // Wiegand (Седанка и др.) + FITNESSCLUB:ENTRY — тот же разбор, что на входе/выходе.
        $userId = $this->parseGatewayExitUserId($qr) ?? 0;
        if ($userId <= 0 && $userIdInput !== null) {
            $userId = (int) $userIdInput;
        }
        if ($userId > 0) {
            $user = $this->em->getRepository(User::class)->find($userId);
            if ($user instanceof User) {
                return $user;
            }
        }

        // Запасной путь: недавний granted entry с тем же QR (если checksum/окно времени уже не сошлись).
        if ($club instanceof Club && $qr !== '') {
            $log = $this->em->getRepository(AccessLog::class)->createQueryBuilder('l')
                ->andWhere('l.club = :club')
                ->andWhere('l.rawData = :qr')
                ->andWhere('l.result = :granted')
                ->andWhere('l.user IS NOT NULL')
                ->setParameter('club', $club)
                ->setParameter('qr', mb_substr($qr, 0, 255))
                ->setParameter('granted', 'granted')
                ->orderBy('l.createdAt', 'DESC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
            if ($log instanceof AccessLog && $log->getUser() instanceof User) {
                return $log->getUser();
            }
        }

        return null;
    }

    private function findRecentEntryLog(Club $club, ?User $user): ?AccessLog
    {
        if (!$user instanceof User) {
            return null;
        }

        return $this->em->getRepository(AccessLog::class)->findOneBy(
            ['club' => $club, 'user' => $user, 'eventType' => 'entry', 'result' => 'granted'],
            ['createdAt' => 'DESC']
        );
    }

    #[Route('/heartbeat', name: 'api_gateway_heartbeat', methods: ['POST'])]
    public function heartbeat(Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $club->setGatewayLastSeenAt(new \DateTime());
        $this->em->flush();

        $body = json_decode($request->getContent(), true);
        $payload = is_array($body) ? $body : [];

        return $this->json([
            'ok' => true,
            'club_id' => $club->getId(),
            'club_name' => $club->getName(),
            'server_time' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'received' => array_intersect_key($payload, array_flip(['version', 'os', 'perco_status'])),
        ]);
    }

    #[Route('/commands', name: 'api_gateway_commands_poll', methods: ['GET'])]
    public function poll(Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $club->setGatewayLastSeenAt(new \DateTime());
        $this->em->flush();

        $deadline = microtime(true) + self::LONG_POLL_SECONDS;
        do {
            $commands = $this->fetchPendingCommands($club);
            if ($commands !== []) {
                break;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            // ignoreUserAbort=false — корректно завершаем цикл, если клиент ушёл.
            if (connection_aborted()) {
                return new JsonResponse(['commands' => []]);
            }
            usleep(self::POLL_INTERVAL_US);
        } while (true);

        $now = new \DateTimeImmutable();
        $payload = [];
        foreach ($commands ?? [] as $cmd) {
            $cmd->setStatus(GatewayCommand::STATUS_DELIVERED)->setDeliveredAt($now);
            $payload[] = $this->serializeCommand($cmd);
        }
        if ($commands) {
            $this->em->flush();
        }

        return $this->json([
            'club_id' => $club->getId(),
            'commands' => $payload,
            'server_time' => $now->format(DATE_ATOM),
        ]);
    }

    #[Route('/commands/{id}/ack', name: 'api_gateway_commands_ack', methods: ['POST'])]
    public function ack(int $id, Request $request): JsonResponse
    {
        $club = $this->authenticateClub($request);
        if ($club instanceof JsonResponse) {
            return $club;
        }

        $cmd = $this->em->getRepository(GatewayCommand::class)->find($id);
        if (!$cmd || $cmd->getClub()->getId() !== $club->getId()) {
            return $this->json(['ok' => false, 'reason' => 'not_found'], 404);
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $statusInput = (string) ($body['status'] ?? GatewayCommand::STATUS_DONE);
        $status = match ($statusInput) {
            GatewayCommand::STATUS_FAILED => GatewayCommand::STATUS_FAILED,
            default => GatewayCommand::STATUS_DONE,
        };

        $cmd->setStatus($status)
            ->setDoneAt(new \DateTimeImmutable())
            ->setResult(is_array($body['result'] ?? null) ? $body['result'] : []);
        $this->em->flush();

        return $this->json(['ok' => true, 'id' => $cmd->getId(), 'status' => $cmd->getStatus()]);
    }

    private function authenticateClub(Request $request): Club|JsonResponse
    {
        $token = $this->extractBearer($request);
        if ($token === '') {
            return $this->json(['ok' => false, 'reason' => 'unauthorized', 'message' => 'Authorization: Bearer <gateway_token>'], 401);
        }

        $club = $this->em->getRepository(Club::class)->findOneBy(['gatewayToken' => $token]);
        if (!$club instanceof Club) {
            return $this->json(['ok' => false, 'reason' => 'unauthorized'], 401);
        }

        return $club;
    }

    private function extractBearer(Request $request): string
    {
        $auth = (string) $request->headers->get('Authorization', '');
        if (str_starts_with($auth, 'Bearer ')) {
            return trim(substr($auth, 7));
        }

        return trim((string) $request->headers->get('X-Gateway-Token', ''));
    }

    /**
     * Проход тренера: FITNESSCLUB:STAFF:{staffId}:{base62Ts} — при активной аренде.
     *
     * @param string[] $parts
     */
    private function handleStaffEntry(Club $club, array $parts, AccessLog $log, bool $allowExitToggle = true): JsonResponse
    {
        if (count($parts) !== 4) {
            return $this->denied($log, 'invalid_format', 400);
        }

        $staffId = (int) $parts[2];
        $timestamp = FitnessClubEntryQrTimestamp::parseToUnixMs($parts[3]);
        if ($staffId <= 0 || $timestamp === null) {
            return $this->denied($log, 'invalid_format', 400);
        }

        /** @var StaffUser|null $staff */
        $staff = $this->em->getRepository(StaffUser::class)->find($staffId);
        if (!$staff instanceof StaffUser) {
            return $this->denied($log, 'staff_not_found', 404);
        }

        $log->setStaffUser($staff);

        $dup = $this->occupancyService->findRecentGrantedByRawQr($log->getRawData(), $this->qrDedupeSeconds);
        if ($dup !== null) {
            $passage = ($dup['event_type'] === 'exit') ? 'exit' : 'entry';

            return $this->json($this->grantedPayload($club, [
                'access_granted' => true,
                'reason' => 'ok',
                'passage' => $passage,
                'duplicate' => true,
                'duplicate_reason' => 'same_qr',
                'success' => true,
                'user' => [
                    'id' => 'staff-' . $staff->getId(),
                    'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                    'phone' => $staff->getTrainer()?->getPhone(),
                ],
            ]));
        }

        $nowMs = (int) (microtime(true) * 1000);
        $deltaMs = abs($nowMs - $timestamp);
        if (!FitnessClubEntryQrTimestamp::isFresh($timestamp, $nowMs)) {
            return $this->denied($log, 'qr_expired', 400, [
                'delta_ms' => $deltaMs,
                'server_now_ms' => $nowMs,
                'qr_timestamp_ms' => $timestamp,
                'qr_time_segment' => $parts[3],
            ]);
        }

        return $this->grantStaffEntryValidated($club, $staff, $log, $allowExitToggle);
    }

    /**
     * Wiegand / ascii STAFF после проверки окна времени: approval + аренда на зал.
     */
    private function grantStaffEntryValidated(
        Club $club,
        StaffUser $staff,
        AccessLog $log,
        bool $allowExitToggle = true,
    ): JsonResponse {
        $log->setStaffUser($staff);

        $dup = $this->occupancyService->findRecentGrantedByRawQr($log->getRawData(), $this->qrDedupeSeconds);
        if ($dup !== null) {
            $passage = ($dup['event_type'] === 'exit') ? 'exit' : 'entry';

            return $this->json($this->grantedPayload($club, [
                'access_granted' => true,
                'reason' => 'ok',
                'passage' => $passage,
                'duplicate' => true,
                'duplicate_reason' => 'same_qr',
                'success' => true,
                'user' => [
                    'id' => 'staff-' . $staff->getId(),
                    'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                    'phone' => $staff->getTrainer()?->getPhone(),
                ],
            ]));
        }

        if ($staff->getRegistrationStatus() !== StaffUser::REGISTRATION_APPROVED) {
            return $this->denied($log, 'staff_not_approved', 403);
        }
        if ($staff->requiresTrainerRental()) {
            if (!$this->clubRentals->hasAnyValidRental($staff)) {
                return $this->denied($log, 'staff_rental_expired', 403);
            }
            if (!$this->clubRentals->hasValidRentalForClub($staff, $club)) {
                return $this->denied($log, 'staff_rental_wrong_club', 403, ['club_id' => $club->getId()]);
            }
        }

        // Повторный скан при одном считывателе = выход (как у клиентов).
        if ($this->occupancyService->isStaffCurrentlyInside($staff, null)) {
            if (!$allowExitToggle) {
                return $this->denied($log, 'already_inside', 403);
            }

            $sinceEntry = $this->occupancyService->secondsSinceLastGrantedStaffEntry($staff, null);
            if ($sinceEntry !== null && $sinceEntry < $this->exitGraceSeconds) {
                return $this->json($this->grantedPayload($club, [
                    'access_granted' => true,
                    'reason' => 'ok',
                    'passage' => 'entry',
                    'duplicate' => true,
                    'duplicate_reason' => 'just_entered',
                    'seconds_since_entry' => $sinceEntry,
                    'exit_grace_seconds' => $this->exitGraceSeconds,
                    'success' => true,
                    'user' => [
                        'id' => 'staff-' . $staff->getId(),
                        'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                        'phone' => $staff->getTrainer()?->getPhone(),
                    ],
                ]));
            }

            $log->setEventType('exit')->setResult('granted')->setReason('ok');
            $this->em->persist($log);
            $this->em->flush();
            $this->occupancyService->notifyPresenceChanged($club);

            return $this->json($this->grantedPayload($club, [
                'access_granted' => true,
                'reason' => 'ok',
                'passage' => 'exit',
                'success' => true,
                'user' => [
                    'id' => 'staff-' . $staff->getId(),
                    'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                    'phone' => $staff->getTrainer()?->getPhone(),
                ],
            ]));
        }

        $log->setResult('granted')->setReason('ok');
        $this->em->persist($log);
        $this->em->flush();
        $this->occupancyService->notifyPresenceChanged($club);

        return $this->json($this->grantedPayload($club, [
            'access_granted' => true,
            'reason' => 'ok',
            'passage' => 'entry',
            'success' => true,
            'user' => [
                'id' => 'staff-' . $staff->getId(),
                'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                'phone' => $staff->getTrainer()?->getPhone(),
            ],
        ]));
    }

    /**
     * StaffUser с id % 10000 == $uidMod и действующей арендой на $club.
     *
     * @return list<StaffUser>
     */
    private function findStaffWithValidRentalByWiegandMod(Club $club, int $uidMod): array
    {
        if ($uidMod < 0 || $uidMod >= WiegandEntryQrCodec::USER_MOD) {
            return [];
        }

        /** @var list<StaffUser> $candidates */
        $candidates = $this->em->createQueryBuilder()
            ->select('s')
            ->from(StaffUser::class, 's')
            ->where('MOD(s.id, :modBase) = :uidMod')
            ->setParameter('modBase', WiegandEntryQrCodec::USER_MOD)
            ->setParameter('uidMod', $uidMod)
            ->getQuery()
            ->getResult();

        $out = [];
        foreach ($candidates as $staff) {
            if (!$staff instanceof StaffUser) {
                continue;
            }
            if ($staff->getRegistrationStatus() !== StaffUser::REGISTRATION_APPROVED) {
                continue;
            }
            if ($staff->requiresTrainerRental() && !$this->clubRentals->hasValidRentalForClub($staff, $club)) {
                continue;
            }
            $out[] = $staff;
        }

        return $out;
    }

    /**
     * @param string[] $parts
     */
    private function handleStaffExit(Club $club, array $parts, AccessLog $log): JsonResponse
    {
        if (count($parts) < 3) {
            return $this->denied($log, 'invalid_format', 400);
        }

        $staffId = (int) $parts[2];
        /** @var StaffUser|null $staff */
        $staff = $staffId > 0 ? $this->em->getRepository(StaffUser::class)->find($staffId) : null;

        return $this->grantStaffExit($club, $staff, $log);
    }

    private function grantStaffExit(Club $club, ?StaffUser $staff, AccessLog $log): JsonResponse
    {
        if ($staff instanceof StaffUser) {
            $log->setStaffUser($staff);
        }
        $log->setResult('granted')->setReason('ok');
        $this->em->persist($log);
        $this->em->flush();
        $this->occupancyService->notifyPresenceChanged($club);

        $payload = [
            'access_granted' => true,
            'reason' => 'ok',
            'passage' => 'exit',
            'success' => true,
        ];
        if ($staff instanceof StaffUser) {
            $payload['user'] = [
                'id' => 'staff-' . $staff->getId(),
                'name' => $staff->getName() !== '' ? $staff->getName() : $staff->getEmail(),
                'phone' => $staff->getTrainer()?->getPhone(),
            ];
        }

        return $this->json($this->grantedPayload($club, $payload));
    }

    /**
     * @param string[] $parts
     */
    private function handleGuestPassEntry(Club $club, array $parts, AccessLog $log): JsonResponse
    {
        $passId = (int) $parts[2];
        $token = $parts[3] ?? '';

        /** @var GuestPass|null $guestPass */
        $guestPass = $this->em->getRepository(GuestPass::class)->find($passId);
        if (!$guestPass || !$guestPass->isActive() || $guestPass->getQrToken() !== $token) {
            return $this->denied($log, 'guest_pass_invalid', 400);
        }

        $owner = $guestPass->getOwner();
        $log->setUser($owner)->setResult('granted')->setReason('ok')->setClub($club);

        $guestPass->setStatus(GuestPass::STATUS_USED)
            ->setUsedAt(new \DateTimeImmutable());

        $this->em->persist($log);
        $this->em->persist($guestPass);
        $this->em->flush();

        $guestName = $guestPass->getGuestName() ?: ('Гость ' . $owner->getName());
        $this->staffEventNotifier->notifyBySection(
            'visits',
            StaffNotification::TYPE_GUEST_PASS,
            'Гостевой пропуск использован',
            sprintf('%s вошёл в %s (владелец: %s)', $guestName, $club->getName(), $owner->getName()),
            $guestPass->getId() !== null ? (string) $guestPass->getId() : null,
        );

        return $this->json($this->grantedPayload($club, [
            'access_granted' => true,
            'reason' => 'ok',
            'user' => [
                'id' => 'guest-' . $guestPass->getId(),
                'name' => $guestPass->getGuestName() ?: ('Гость ' . $owner->getName()),
                'phone' => $owner->getPhone(),
            ],
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra  Доп. поля в JSON (например отладка qr_expired для шлюза).
     */
    private function denied(AccessLog $log, string $reason, int $status, array $extra = []): JsonResponse
    {
        $log->setReason($reason);
        $this->em->persist($log);
        $this->em->flush();

        return $this->json(array_merge([
            'access_granted' => false,
            'reason' => $reason,
            'message' => match ($reason) {
                'visits_exhausted' => 'Лимит посещений по абонементу исчерпан',
                'no_active_subscription' => 'Нет действующего абонемента',
                'subscription_wrong_club' => 'Абонемент оформлен на другой клуб',
                'user_blocked' => 'Клиент заблокирован',
                'qr_expired' => 'QR-код устарел, обновите в приложении',
                'already_inside' => 'Клиент уже в зале — используйте считыватель выхода',
                'staff_rental_expired' => 'Аренда тренера не оплачена или истекла',
                'staff_rental_wrong_club' => 'Аренда оформлена на другой зал',
                'staff_not_approved' => 'Учётная запись тренера не одобрена',
                'staff_not_found' => 'Тренер не найден',
                'ambiguous_qr' => 'Конфликт QR (несколько аккаунтов с одним кодом) — обратитесь в клуб',
                default => null,
            },
        ], $extra), $status);
    }

    /**
     * @param  array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function grantedPayload(Club $club, array $base): array
    {
        $deviceId = $club->getPercoEntryDeviceId();
        if ($deviceId !== null && $deviceId > 0) {
            // Команда «открыть» в формате PERCo-Web: cmdNumber/cmdType/cmdValue/cmdParam.
            // Конкретные значения зависят от модели контроллера; передаём дефолты, шлюз
            // может перекрыть их через свою конфигурацию (см. config.ini).
            $base['open_device'] = [
                'device_id' => $deviceId,
                'cmd_number' => 1,
                'cmd_type' => 1,
                'cmd_value' => 1,
                'cmd_param' => 0,
            ];
        }

        return $base;
    }

    /**
     * @return GatewayCommand[]
     */
    private function fetchPendingCommands(Club $club): array
    {
        $this->em->clear(GatewayCommand::class);

        return $this->em->getRepository(GatewayCommand::class)
            ->createQueryBuilder('c')
            ->andWhere('c.club = :club')
            ->andWhere('c.status = :s')
            ->setParameter('club', $club)
            ->setParameter('s', GatewayCommand::STATUS_PENDING)
            ->orderBy('c.id', 'ASC')
            ->setMaxResults(self::COMMAND_BATCH_LIMIT)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCommand(GatewayCommand $cmd): array
    {
        return [
            'id' => $cmd->getId(),
            'kind' => $cmd->getKind(),
            'payload' => $cmd->getPayload(),
            'created_at' => $cmd->getCreatedAt()->format(DATE_ATOM),
            'expires_at' => $cmd->getExpiresAt()?->format(DATE_ATOM),
        ];
    }

    private function normalizeAlarmType(string $type): string
    {
        $normalized = trim(mb_strtolower($type));
        if ($normalized === '') {
            return AccessAlarm::TYPE_TAILGATING;
        }
        if (in_array($normalized, self::ALARM_TYPES, true)) {
            return $normalized;
        }

        return AccessAlarm::TYPE_TAILGATING;
    }

    /**
     * @return array{
     *     kind: string,
     *     user_id?: int,
     *     timestamp_ms?: int,
     *     time_segment?: string,
     *     parts?: list<string>
     * }|null
     * kind: guest|staff|wiegand|entry
     */
    private function parseGatewayEntryQr(string $qr): ?array
    {
        if (WiegandEntryQrCodec::isPayload($qr)) {
            $parsed = WiegandEntryQrCodec::parse($qr);
            if ($parsed === null) {
                return null;
            }

            return [
                'kind' => 'wiegand',
                'user_id' => $parsed['user_id'],
                'timestamp_ms' => $parsed['timestamp_ms'],
                'time_segment' => $parsed['time_segment'],
            ];
        }

        $parts = explode(':', $qr);
        if (count($parts) < 4 || $parts[0] !== 'FITNESSCLUB') {
            return null;
        }
        if ($parts[1] === 'GUEST') {
            return ['kind' => 'guest', 'parts' => $parts];
        }
        if ($parts[1] === 'STAFF') {
            return ['kind' => 'staff', 'parts' => $parts];
        }
        if ($parts[1] !== 'ENTRY' || count($parts) !== 4) {
            return null;
        }

        $timestamp = FitnessClubEntryQrTimestamp::parseToUnixMs($parts[3]);
        if ($timestamp === null) {
            return null;
        }

        $userExternalId = $parts[2];
        $userId = str_starts_with($userExternalId, 'user-')
            ? (int) substr($userExternalId, 5)
            : (int) $userExternalId;

        return [
            'kind' => 'entry',
            'user_id' => $userId,
            'timestamp_ms' => $timestamp,
            'time_segment' => $parts[3],
        ];
    }

    private function parseGatewayExitUserId(string $qr): ?int
    {
        if (WiegandEntryQrCodec::isPayload($qr)) {
            $parsed = WiegandEntryQrCodec::parse($qr);
            if ($parsed !== null) {
                return $parsed['user_id'];
            }
            // Выход без окна времени: берём user id из нормализованной строки.
            $normalized = WiegandEntryQrCodec::normalize($qr);
            if ($normalized === null) {
                return null;
            }
            $userLen = \strlen($normalized) === WiegandEntryQrCodec::LEGACY_LENGTH ? 5 : 4;

            return (int) substr($normalized, 0, $userLen);
        }

        $parts = explode(':', $qr);
        if (count($parts) < 3 || $parts[0] !== 'FITNESSCLUB' || $parts[1] !== 'ENTRY') {
            return null;
        }

        $userExternalId = $parts[2];

        return str_starts_with($userExternalId, 'user-')
            ? (int) substr($userExternalId, 5)
            : (int) $userExternalId;
    }
}
