<?php

namespace App\Controller\Api;

use App\Entity\StaffNotification;
use App\Entity\User;
use App\Service\Api\MobileAuthTokenIssuer;
use App\Service\Auth\AuthAbuseGuard;
use App\Service\Lead\LeadIngestionService;
use App\Service\Lead\LeadSource;
use App\Service\MobileClientPayloadApplier;
use App\Service\Staff\StaffEventNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/api/v1/auth')]
class AuthController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MobileClientPayloadApplier $mobileClientPayloadApplier,
        private readonly MobileAuthTokenIssuer $mobileTokens,
        private readonly LeadIngestionService $leadIngestion,
        private readonly StaffEventNotifier $staffEventNotifier,
        private readonly \App\Service\Auth\EmailVerificationService $emailVerification,
        private readonly AuthAbuseGuard $abuse,
        private readonly \App\Service\Auth\PhoneOtpService $phoneOtp,
    ) {}

    private const CONTACT_TAKEN_MESSAGE = 'Такой телефон или email уже используются. Пожалуйста, используйте «Вход». Если не помните пароль — войдите с помощью SMS или восстановите пароль.';

    #[Route('/login', name: 'api_auth_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'login');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');

        if ($email === '') {
            return $this->json(['error' => 'Укажите email', 'code' => 'missing_email'], 400);
        }

        $user = $this->findUserByEmail($email);

        if ($password === '') {
            if ($user !== null && $this->userPasswordNotSet($user)) {
                $hint = $this->loginHintForUser($user);

                return $this->json([
                    'error' => $hint['message'],
                    'code' => $hint['code'],
                ], 401);
            }
            return $this->json(['error' => 'Введите пароль', 'code' => 'missing_password'], 400);
        }

        if (!$user) {
            return $this->json(['error' => 'Неверный email или пароль', 'code' => 'invalid_credentials'], 401);
        }
        if ($this->userPasswordNotSet($user)) {
            $hint = $this->loginHintForUser($user);

            return $this->json([
                'error' => $hint['message'],
                'code' => $hint['code'],
            ], 401);
        }
        if (!password_verify($password, (string) $user->getPasswordHash())) {
            return $this->json(['error' => 'Неверный email или пароль', 'code' => 'invalid_credentials'], 401);
        }

        if ($user->isBlocked()) {
            return $this->json(['error' => 'Аккаунт заблокирован. Обратитесь в клуб.', 'code' => 'user_blocked'], 403);
        }

        $unverified = $this->emailVerificationRequired($user, $this->appBridgeFrom($data));
        if ($unverified !== null) {
            return $unverified;
        }

        return $this->json($this->mobileTokens->issue($user, true));
    }

    /**
     * Подсказка для экрана входа: есть ли аккаунт и нужен ли пароль.
     * Не раскрывает лишнего — только то, что и так видно при попытке входа.
     */
    #[Route('/login-hint', name: 'api_auth_login_hint', methods: ['POST'])]
    public function loginHint(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'login');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));

        if ($email === '') {
            return $this->json(['error' => 'Укажите email', 'code' => 'missing_email'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Некорректный email', 'code' => 'invalid_email'], 400);
        }

        $user = $this->findUserByEmail($email);

        return $this->json($this->loginHintForUser($user));
    }

    private function loginHintForUser(?User $user): array
    {
        if ($user === null) {
            return [
                'message' => 'Введите пароль. Если аккаунта ещё нет — пройдите регистрацию.',
                'code' => 'email_unknown',
            ];
        }

        if ($this->userPasswordNotSet($user)) {
            return [
                'message' => 'Аккаунт с этим email уже есть. Войдите с помощью SMS или восстановите пароль.',
                'code' => 'password_not_set',
            ];
        }

        return [
            'message' => 'Введите пароль',
            'code' => 'password_required',
        ];
    }

    #[Route('/register', name: 'api_auth_register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'register');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $name = trim((string) ($data['name'] ?? 'Новый пользователь'));
        $phone = trim((string) ($data['phone'] ?? '+7 900 000-00-00'));
        $password = (string) ($data['password'] ?? '');

        if ($email === '') {
            return $this->json(['error' => 'Укажите email'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Некорректный email', 'code' => 'invalid_email'], 400);
        }
        if (mb_strlen($password) < 6) {
            return $this->json(['error' => 'Пароль должен быть не менее 6 символов', 'code' => 'weak_password'], 400);
        }

        if (\strlen(\App\Service\Auth\PhoneNormalizer::national10($phone)) !== 10) {
            return $this->json(['error' => 'Укажите номер телефона полностью', 'code' => 'invalid_phone'], 400);
        }

        $existing = $this->findUserByEmail($email);
        $phoneOwner = $this->phoneOtp->findUserByPhoneIncludingBlocked($phone);
        if ($existing !== null || $phoneOwner !== null) {
            return $this->json([
                'error' => self::CONTACT_TAKEN_MESSAGE,
                'code' => $existing !== null ? 'email_taken' : 'phone_taken',
            ], 409);
        }

        $user = (new User())
            ->setEmail($email)
            ->setName($name)
            ->setPhone($phone)
            ->setBonusPoints(0)
            ->setIsBlocked(false)
            ->setPasswordHash(password_hash($password, PASSWORD_BCRYPT));

        $this->mobileClientPayloadApplier->applyRegistrationPayload($user, $data);

        $this->em->persist($user);
        $this->em->flush();

        $referralCode = trim((string) ($data['referral_code'] ?? $data['promo_code'] ?? $data['referralCode'] ?? ''));
        if ($referralCode !== '') {
            try {
                $this->leadIngestion->ingest(
                    $name,
                    $phone,
                    $email,
                    LeadSource::REFERRAL,
                    'Регистрация по рекомендации. Код: ' . $referralCode,
                    $user,
                );
                $this->em->flush();
            } catch (\InvalidArgumentException) {
            }
        } else {
            $this->leadIngestion->attachUserIfOpenLead(
                $phone,
                $user,
                'Клиент зарегистрировался в приложении',
            );
            $this->em->flush();
        }

        $this->staffEventNotifier->notifyBySection(
            'clients',
            StaffNotification::TYPE_CLIENT,
            'Новый клиент в приложении',
            sprintf('%s (%s) зарегистрировался', $user->getName(), $user->getEmail()),
            $user->getId() !== null ? (string) $user->getId() : null,
        );

        try {
            $this->emailVerification->sendConfirmation($user, $this->appBridgeFrom($data));
        } catch (\Throwable) {
        }

        return $this->json($this->emailVerification->verificationRequiredPayload($user, $this->appBridgeFrom($data)), 403);
    }

    #[Route('/email-wait', name: 'api_auth_email_wait', methods: ['POST'])]
    public function emailWait(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $waitToken = trim((string) ($data['wait_token'] ?? ''));
        $user = $this->emailVerification->findUserByWaitToken($waitToken);
        if ($user === null || $user->isBlocked()) {
            return $this->json(['error' => 'Сессия подтверждения не найдена', 'code' => 'invalid_wait'], 401);
        }
        if (!$user->isEmailVerified()) {
            return $this->json($this->emailVerification->verificationRequiredPayload($user, $this->appBridgeFrom($data)), 403);
        }

        $this->emailVerification->clearLoginTicket($user);

        return $this->json($this->mobileTokens->issue($user, false));
    }

    #[Route('/email-ticket', name: 'api_auth_email_ticket', methods: ['POST'])]
    public function emailTicket(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'login');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $ticket = trim((string) ($data['ticket'] ?? ''));
        $user = $this->emailVerification->consumeLoginTicket($ticket);
        if ($user === null) {
            return $this->json(['error' => 'Ссылка входа устарела. Откройте приложение ещё раз.', 'code' => 'invalid_email_ticket'], 401);
        }

        return $this->json($this->mobileTokens->issue($user, false));
    }

    private function emailVerificationRequired(User $user, ?string $appBridge = null): ?JsonResponse
    {
        if ($user->isEmailVerified()) {
            return null;
        }

        return $this->json($this->emailVerification->verificationRequiredPayload($user, $appBridge), 403);
    }

    private function appBridgeFrom(array $data): ?string
    {
        $bridge = trim((string) ($data['app_bridge'] ?? $data['appBridge'] ?? ''));

        return $bridge !== '' ? $bridge : null;
    }

    #[Route('/refresh', name: 'api_auth_refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $refresh = $this->extractBearerToken($request);
        if ($refresh === null || $refresh === '') {
            return $this->json(['error' => 'Требуется refresh-токен', 'code' => 'missing_refresh'], 401);
        }

        $user = $this->withoutOrganizationFilter(
            fn () => $this->em->getRepository(User::class)->findOneBy(['apiRefreshToken' => $refresh]),
        );
        if ($user === null || $user->isBlocked()) {
            return $this->json(['error' => 'Недействительный refresh-токен', 'code' => 'invalid_refresh'], 401);
        }
        if (!$user->isEmailVerified()) {
            return $this->json(['error' => 'Недействительный refresh-токен', 'code' => 'invalid_refresh'], 401);
        }

        return $this->json($this->mobileTokens->issue($user, false));
    }

    #[Route('/logout', name: 'api_auth_logout', methods: ['POST'])]
    public function logout(Request $request): JsonResponse
    {
        $user = $this->resolveUserFromAccessOrRefresh($request);
        if ($user !== null) {
            $this->mobileTokens->revokeSession($user);
        }

        return $this->json(['success' => true]);
    }

    private function resolveUserFromAccessOrRefresh(Request $request): ?User
    {
        $bearer = $this->extractBearerToken($request);
        if ($bearer === null || $bearer === '') {
            return null;
        }

        $byAccess = $this->withoutOrganizationFilter(
            fn () => $this->em->getRepository(User::class)->findOneBy(['apiAccessToken' => $bearer]),
        );
        if ($byAccess !== null) {
            return $byAccess;
        }

        return $this->withoutOrganizationFilter(
            fn () => $this->em->getRepository(User::class)->findOneBy(['apiRefreshToken' => $bearer]),
        );
    }

    /**
     * Токен сессии ищется по всему users, без фильтра организации.
     * На /auth/refresh в заголовке refresh, а не access: резолвер организации
     * не находит пользователя и включает чужой organization_id — тогда свой
     * refresh выглядит как invalid_refresh и приложение выкидывает на вход.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withoutOrganizationFilter(callable $fn): mixed
    {
        $filters = $this->em->getFilters();
        $wasEnabled = $filters->isEnabled('organization');
        // suspend/restore сохраняет organization_id. disable+enable создаёт пустой
        // фильтр, и любой следующий запрос к CRM отвечает 500.
        if ($wasEnabled) {
            $filters->suspend('organization');
        }
        try {
            return $fn();
        } finally {
            if ($wasEnabled) {
                $filters->restore('organization');
            }
        }
    }

    private function extractBearerToken(Request $request): ?string
    {
        $auth = $request->headers->get('Authorization', '');
        if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
            return trim($m[1], " \t\"'");
        }

        return null;
    }

    /** Поиск по email без учёта регистра (Сбер ID может сохранить mixed case). */
    private function findUserByEmail(string $email): ?User
    {
        $normalized = mb_strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        return $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('LOWER(u.email) = :email')
            ->setParameter('email', $normalized)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function userPasswordNotSet(User $user): bool
    {
        $hash = $user->getPasswordHash();

        return $hash === null || trim((string) $hash) === '';
    }
}

