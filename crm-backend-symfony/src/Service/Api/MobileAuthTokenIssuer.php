<?php

namespace App\Service\Api;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Выдача пары access/refresh для мобильного API.
 * Срок не ставим: сессия живёт, пока человек сам не выйдет или не снесёт приложение.
 */
final class MobileAuthTokenIssuer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{token: string, refresh_token: string, user: array<string, mixed>}
     */
    public function issue(User $user, bool $rotateRefresh): array
    {
        $accessToken = bin2hex(random_bytes(32));
        $user
            ->setApiAccessToken($accessToken)
            ->setApiAccessTokenExpiresAt(null);

        // $rotateRefresh намеренно игнорируется. Иначе повторный вход затирает refresh,
        // следующий запуск получает invalid_refresh и выкидывает из аккаунта.
        // Новый refresh — только если его ещё нет. Сброс — revokeSession() при «Выйти».
        if ($user->getApiRefreshToken() === null || $user->getApiRefreshToken() === '') {
            $user->setApiRefreshToken(bin2hex(random_bytes(32)));
        }

        $this->em->flush();

        return [
            'token' => $accessToken,
            'refresh_token' => (string) $user->getApiRefreshToken(),
            'user' => $this->userArray($user),
        ];
    }

    public function revokeSession(User $user): void
    {
        $user
            ->setApiAccessToken(null)
            ->setApiAccessTokenExpiresAt(null)
            ->setApiRefreshToken(null);
        $this->em->flush();
    }

    /** @return array<string, mixed> */
    public function userArray(User $user): array
    {
        return [
            'id' => 'user-' . $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'phone' => $user->getPhone(),
            'avatar_url' => $user->getAvatarUrl(),
            'bonus_points' => $user->getBonusPoints(),
            'passport_verification_status' => $user->getPassportVerificationStatus(),
            'date_of_birth' => $user->getDateOfBirth()?->format('Y-m-d'),
            'passport_series' => $user->getPassportSeries(),
            'passport_number' => $user->getPassportNumber(),
            'passport_issued_by' => $user->getPassportIssuedBy(),
            'passport_issue_date' => $user->getPassportIssueDate()?->format('Y-m-d'),
            'registration_address' => $user->getRegistrationAddress(),
            'created_at' => $user->getCreatedAt()->format('Y-m-d\TH:i:s'),
            'is_verified' => $user->isVerified(),
            'sber_id' => $user->getSberId(),
            'club_id' => $user->getClub()?->getId(),
            'club_name' => $user->getClub()?->getName(),
            'entry_qr_format' => $user->getClub()?->getEntryQrFormat(),
            'email_verified' => $user->isEmailVerified(),
        ];
    }
}
