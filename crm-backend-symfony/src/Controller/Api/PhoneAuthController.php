<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\StaffNotification;
use App\Entity\User;
use App\Service\Api\MobileAuthTokenIssuer;
use App\Service\Auth\AuthAbuseGuard;
use App\Service\Auth\ClientIp;
use App\Service\Auth\EmailVerificationService;
use App\Service\Auth\PhoneNormalizer;
use App\Service\Auth\OtpCooldownException;
use App\Service\Auth\PhoneOtpService;
use App\Service\Auth\SmartCaptchaGate;
use App\Service\Auth\YandexSmartCaptchaVerifier;
use App\Service\Lead\LeadIngestionService;
use App\Service\Lead\LeadSource;
use App\Service\MobileClientPayloadApplier;
use App\Service\Staff\StaffEventNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/auth')]
class PhoneAuthController extends AbstractController
{
    public function __construct(
        private readonly PhoneOtpService $otp,
        private readonly EntityManagerInterface $em,
        private readonly MobileAuthTokenIssuer $mobileTokens,
        private readonly MobileClientPayloadApplier $payloadApplier,
        private readonly LeadIngestionService $leadIngestion,
        private readonly StaffEventNotifier $staffEventNotifier,
        private readonly EmailVerificationService $emailVerification,
        private readonly AuthAbuseGuard $abuse,
        private readonly YandexSmartCaptchaVerifier $smartCaptcha,
        private readonly SmartCaptchaGate $captchaGate,
    ) {
    }

    #[Route('/otp/channels', name: 'api_auth_otp_channels', methods: ['GET'])]
    public function channels(): JsonResponse
    {
        return $this->json(['channels' => $this->otp->channelStatuses()]);
    }

    #[Route('/otp/request', name: 'api_auth_otp_request', methods: ['POST'])]
    public function requestOtp(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'otp');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $phone = (string) ($data['phone'] ?? '');
        if ($this->smartCaptcha->isEnabled()) {
            $this->captchaGate->noteAttempt($request, $phone);
            if ($this->captchaGate->needsChallenge($request, $phone)) {
                $token = trim((string) ($data['smart_captcha_token'] ?? $data['smart-token'] ?? ''));
                if ($token === '') {
                    return $this->json([
                        'error' => 'Подтвердите, что код запрашиваете вы.',
                        'code' => 'smart_captcha_required',
                    ], 400);
                }
                if (!$this->smartCaptcha->verify($token, ClientIp::from($request))) {
                    return $this->json([
                        'error' => 'Проверка не пройдена. Попробуйте ещё раз.',
                        'code' => 'smart_captcha_failed',
                    ], 400);
                }
                $this->captchaGate->rememberPass($request, $phone);
            }
        }

        try {
            $payload = $this->otp->request(
                $phone,
                strtolower(trim((string) ($data['channel'] ?? ''))),
            );
        } catch (OtpCooldownException $e) {
            return $this->otpError($e->errorCode, $e->retryAfterSec);
        } catch (\DomainException $e) {
            return $this->otpError($e->getMessage());
        }

        return $this->json($payload);
    }

    #[Route('/otp/verify', name: 'api_auth_otp_verify', methods: ['POST'])]
    public function verifyOtp(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'otp');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $phone = (string) ($data['phone'] ?? '');
        try {
            $result = $this->otp->verify(
                $phone,
                (string) ($data['code'] ?? ''),
            );
        } catch (\DomainException $e) {
            if (\in_array($e->getMessage(), ['invalid_code', 'otp_locked'], true)) {
                $this->captchaGate->recordFailure($phone);
            }

            return $this->otpError($e->getMessage());
        }

        if (isset($result['user']) && $result['user'] instanceof User) {
            $user = $result['user'];
            if (!$user->isEmailVerified()) {
                try {
                    $this->emailVerification->ensureConfirmationSent($user);
                } catch (\Throwable) {
                }

                return $this->json([
                    'error' => EmailVerificationService::VERIFICATION_REQUIRED_MESSAGE,
                    'code' => 'email_verification_required',
                ], 403);
            }

            return $this->json($this->mobileTokens->issue($user, true));
        }

        return $this->json([
            'registration_required' => true,
            'otp_ticket' => $result['otp_ticket'],
            'phone' => $result['phone'],
        ]);
    }

    #[Route('/otp/max-webhook', name: 'api_auth_otp_max_webhook', methods: ['POST'])]
    public function maxWebhook(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            $data = $request->request->all();
        }
        $this->otp->handleMaxWebhook(\is_array($data) ? $data : []);

        return $this->json(['ok' => true]);
    }

    #[Route('/register/check-email', name: 'api_auth_register_check_email', methods: ['POST'])]
    public function checkEmail(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'register');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Некорректный email', 'code' => 'invalid_email'], 400);
        }

        $existing = $this->findUserByEmail($email);
        if ($existing === null) {
            return $this->json(['exists' => false]);
        }

        // Номер подтверждён по SMS и совпадает с номером в аккаунте — это вход, а не регистрация.
        $ticket = trim((string) ($data['otp_ticket'] ?? ''));
        $verifiedPhone = $ticket !== '' ? $this->otp->peekRegistrationTicketPhone($ticket) : null;
        if ($verifiedPhone !== null
            && !$existing->isBlocked()
            && PhoneNormalizer::national10($existing->getPhone()) === PhoneNormalizer::national10($verifiedPhone)
        ) {
            if (!$existing->isEmailVerified()) {
                try {
                    $this->emailVerification->ensureConfirmationSent($existing);
                } catch (\Throwable) {
                }

                return $this->json([
                    'exists' => true,
                    'error' => EmailVerificationService::VERIFICATION_REQUIRED_MESSAGE,
                    'code' => 'email_verification_required',
                ], 403);
            }
            $this->otp->consumeRegistrationTicket($ticket);

            return $this->json(['exists' => true] + $this->mobileTokens->issue($existing, true));
        }

        return $this->json([
            'exists' => true,
            'masked_phone' => PhoneNormalizer::mask($existing->getPhone()),
            'message' => 'Такой телефон или email уже используются. Пожалуйста, используйте «Вход». Если не помните пароль — войдите с помощью SMS или восстановите пароль.',
        ]);
    }

    #[Route('/register/phone', name: 'api_auth_register_phone', methods: ['POST'])]
    public function registerPhone(Request $request): JsonResponse
    {
        $blocked = $this->abuse->enforceFromRequest($request, 'register');
        if ($blocked !== null) {
            return $blocked;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $ticket = trim((string) ($data['otp_ticket'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => 'Некорректный email', 'code' => 'invalid_email'], 400);
        }
        if ($name === '') {
            return $this->json(['error' => 'Укажите фамилию и имя', 'code' => 'missing_name'], 400);
        }
        if ($this->findUserByEmail($email) !== null) {
            return $this->json([
                'error' => 'Такой телефон или email уже используются. Пожалуйста, используйте «Вход». Если не помните пароль — войдите с помощью SMS или восстановите пароль.',
                'code' => 'email_taken',
            ], 409);
        }

        try {
            $challenge = $this->otp->consumeRegistrationTicket($ticket);
        } catch (\DomainException $e) {
            return $this->otpError($e->getMessage());
        }

        $phone = $challenge->getPhone();
        if ($this->otp->findUserByPhoneIncludingBlocked($phone) !== null) {
            return $this->json([
                'error' => 'Такой телефон или email уже используются. Пожалуйста, используйте «Вход». Если не помните пароль — войдите с помощью SMS или восстановите пароль.',
                'code' => 'phone_taken',
            ], 409);
        }

        $user = (new User())
            ->setEmail($email)
            ->setName(mb_substr($name, 0, 100))
            ->setPhone($phone)
            ->setBonusPoints(0)
            ->setIsBlocked(false)
            ->setPasswordHash(null);

        $this->payloadApplier->applyRegistrationPayload($user, $data);
        $this->em->persist($user);
        $this->em->flush();

        $referralCode = trim((string) ($data['referral_code'] ?? $data['promo_code'] ?? ''));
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
            $this->leadIngestion->attachUserIfOpenLead($phone, $user, 'Клиент зарегистрировался в приложении');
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
            $this->emailVerification->sendConfirmation($user);
        } catch (\Throwable) {
        }

        return $this->json([
            'error' => EmailVerificationService::VERIFICATION_REQUIRED_MESSAGE,
            'code' => 'email_verification_required',
        ], 403);
    }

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

    private function otpError(string $code, ?int $retryAfterSec = null): JsonResponse
    {
        $map = [
            'invalid_phone' => [400, 'Укажите номер телефона полностью'],
            'invalid_channel' => [400, 'Не удалось выбрать способ отправки кода'],
            'channel_unavailable' => [503, 'Не удалось отправить код. Используйте другие варианты входа.'],
            'channel_undeliverable' => [422, 'Не удалось отправить код. Используйте другие варианты входа.'],
            'channel_failed' => [503, 'Не удалось отправить код. Используйте другие варианты входа.'],
            'otp_rate_limited' => [429, 'За час можно отправить не больше пяти SMS. Попробуйте позже или войдите другим способом.'],
            'otp_too_soon' => [429, 'Повторная отправка будет доступна через несколько секунд'],
            'otp_not_found' => [400, 'Сначала запросите код'],
            'otp_expired' => [400, 'Код устарел, запросите новый'],
            'otp_locked' => [429, 'Слишком много попыток. Запросите новый код'],
            'invalid_code' => [400, 'Неверный код'],
            'invalid_ticket' => [400, 'Сессия регистрации устарела, подтвердите номер снова'],
            'ticket_expired' => [400, 'Сессия регистрации истекла, подтвердите номер снова'],
            'user_blocked' => [403, 'Аккаунт заблокирован. Обратитесь в клуб.'],
        ];
        [$status, $message] = $map[$code] ?? [400, 'Не удалось обработать код'];
        $payload = ['error' => $message, 'code' => $code];
        if ($retryAfterSec !== null && $retryAfterSec > 0) {
            $payload['retry_after_sec'] = $retryAfterSec;
        }

        return $this->json($payload, $status);
    }
}
