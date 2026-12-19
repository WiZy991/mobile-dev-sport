<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Service\Notification\ClientEmailNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class EmailVerificationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientEmailNotifier $emailNotifier,
        #[Autowire('%env(default:sber_id_redirect_uri_default:DEFAULT_URI)%')]
        private readonly string $publicBaseUrl = '',
    ) {
    }

    public const VERIFICATION_REQUIRED_MESSAGE = 'Мы отправили письмо на ваш email. Подтвердите адрес по ссылке из письма — после этого вы сразу войдёте в аккаунт.';

    public function sendConfirmation(User $user, ?string $appBridge = null): void
    {
        $email = trim($user->getEmail());
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $token = bin2hex(random_bytes(24));
        $user
            ->setEmailVerifyToken($token)
            ->setEmailVerifyTokenExpiresAt(new \DateTimeImmutable('+2 days'));
        $this->em->flush();

        $base = rtrim($this->publicBaseUrl, '/');
        if ($base === '') {
            $base = 'https://worldcashfit.ru';
        }
        $scheme = EmailLoginTicket::schemeFromBridge((string) $appBridge);
        $link = $base . '/verify-email?token=' . urlencode($token) . '&app=' . urlencode($scheme);
        $this->emailNotifier->send(
            $email,
            'Подтвердите email',
            "Здравствуйте!\n\nПодтвердите адрес электронной почты, перейдя по ссылке:\n{$link}\n\nСсылка действует 48 часов. Если вы не регистрировались в приложении, просто проигнорируйте письмо.\n",
        );
    }

    /** Повторно шлёт письмо, только если прошлой ссылки нет или она уже истекла. */
    public function ensureConfirmationSent(User $user, ?string $appBridge = null): void
    {
        if ($user->isEmailVerified()) {
            return;
        }
        $token = trim((string) $user->getEmailVerifyToken());
        $expires = $user->getEmailVerifyTokenExpiresAt();
        if ($token !== '' && $expires !== null && $expires > new \DateTimeImmutable() && !EmailLoginTicket::isLoginTicket($token)) {
            return;
        }
        $this->sendConfirmation($user, $appBridge);
    }

    public function ensureWaitToken(User $user): string
    {
        $current = trim((string) $user->getApiRefreshToken());
        if ($current !== '') {
            return $current;
        }
        $wait = bin2hex(random_bytes(32));
        $user->setApiRefreshToken($wait);
        $this->em->flush();

        return $wait;
    }

    /**
     * @return array{error: string, code: string, wait_token: string}
     */
    public function verificationRequiredPayload(User $user, ?string $appBridge = null): array
    {
        try {
            $this->ensureConfirmationSent($user, $appBridge);
        } catch (\Throwable) {
        }

        return [
            'error' => self::VERIFICATION_REQUIRED_MESSAGE,
            'code' => 'email_verification_required',
            'wait_token' => $this->ensureWaitToken($user),
        ];
    }

    /**
     * Подтверждает email и выдаёт одноразовый билет для входа в приложение.
     * Повторное открытие той же ссылки, пока билет жив, возвращает тот же билет.
     */
    public function confirmByToken(string $token): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $user = $this->findUserByVerifyToken($token);
        if (!$user instanceof User) {
            return null;
        }
        $expires = $user->getEmailVerifyTokenExpiresAt();
        if ($expires === null || $expires <= new \DateTimeImmutable()) {
            return null;
        }
        if ($user->isEmailVerified() && EmailLoginTicket::isLoginTicket($token)) {
            return $token;
        }
        if ($user->isEmailVerified()) {
            return null;
        }
        $loginTicket = EmailLoginTicket::create();
        $user
            ->setEmailVerifiedAt(new \DateTimeImmutable())
            ->setEmailVerifyToken($loginTicket)
            ->setEmailVerifyTokenExpiresAt(new \DateTimeImmutable('+30 minutes'));
        $this->em->flush();

        return $loginTicket;
    }

    public function findUserByWaitToken(string $waitToken): ?User
    {
        $waitToken = trim($waitToken);
        if ($waitToken === '') {
            return null;
        }

        return $this->withoutOrganizationFilter(
            fn () => $this->em->getRepository(User::class)->findOneBy(['apiRefreshToken' => $waitToken]),
        );
    }

    public function consumeLoginTicket(string $ticket): ?User
    {
        $ticket = trim($ticket);
        if (!EmailLoginTicket::isLoginTicket($ticket)) {
            return null;
        }
        $user = $this->findUserByVerifyToken($ticket);
        if (!$user instanceof User || !$user->isEmailVerified() || $user->isBlocked()) {
            return null;
        }
        $expires = $user->getEmailVerifyTokenExpiresAt();
        if ($expires === null || $expires <= new \DateTimeImmutable()) {
            return null;
        }
        $user
            ->setEmailVerifyToken(null)
            ->setEmailVerifyTokenExpiresAt(null);
        $this->em->flush();

        return $user;
    }

    public function clearLoginTicket(User $user): void
    {
        if (!EmailLoginTicket::isLoginTicket((string) $user->getEmailVerifyToken())) {
            return;
        }
        $user
            ->setEmailVerifyToken(null)
            ->setEmailVerifyTokenExpiresAt(null);
        $this->em->flush();
    }

    private function findUserByVerifyToken(string $token): ?User
    {
        return $this->withoutOrganizationFilter(function () use ($token) {
            $user = $this->em->getRepository(User::class)->findOneBy(['emailVerifyToken' => $token]);

            return $user instanceof User ? $user : null;
        });
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withoutOrganizationFilter(callable $fn): mixed
    {
        $filters = $this->em->getFilters();
        $suspended = false;
        if ($filters->isEnabled('organization')) {
            $filters->suspend('organization');
            $suspended = true;
        }
        try {
            return $fn();
        } finally {
            if ($suspended) {
                $filters->restore('organization');
            }
        }
    }
}
