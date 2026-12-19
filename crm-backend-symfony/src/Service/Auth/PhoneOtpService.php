<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\PhoneOtpChallenge;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PhoneOtpService
{
    private const TTL_SECONDS = 300;
    private const MAX_ATTEMPTS = 5;
    private const HOUR_LIMIT = 5;
    private const TICKET_TTL_SECONDS = 1800;

    /** @var array<string, OtpSenderInterface> */
    private array $senders = [];

    /**
     * @param iterable<OtpSenderInterface> $senders
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[AutowireIterator('app.otp_sender')]
        iterable $senders,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug = false,
    ) {
        foreach ($senders as $sender) {
            $this->senders[$sender->channel()] = $sender;
        }
    }

    /** @return list<array{id: string, available: bool}> */
    public function channelStatuses(): array
    {
        $out = [];
        foreach (OtpChannel::all() as $id) {
            $sender = $this->senders[$id] ?? null;
            $out[] = [
                'id' => $id,
                'available' => $this->debug || ($sender instanceof OtpSenderInterface && $sender->isConfigured()),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function request(string $rawPhone, string $channel): array
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            throw new \DomainException('invalid_phone');
        }
        $channel = strtolower(trim($channel));
        if ($channel === '' || OtpChannel::isAuto($channel) || !OtpChannel::isValid($channel)) {
            // auto / пустой / старые telegram|max|whatsapp → SMS.
            $channel = OtpChannel::AUTO;
        }
        $channel = $this->resolveChannel($channel);

        $sender = $this->senders[$channel] ?? null;
        $configured = $sender instanceof OtpSenderInterface && $sender->isConfigured();
        if (!$configured && !$this->debug) {
            throw new \DomainException('channel_unavailable');
        }

        $priorCount = $this->assertRateLimit($phone);

        $code = (string) random_int(100000, 999999);
        $challenge = new PhoneOtpChallenge();
        $challenge
            ->setPhone($phone)
            ->setChannel($channel)
            ->setCodeHash(password_hash($code, PASSWORD_BCRYPT))
            ->setExpiresAt(new \DateTimeImmutable('+' . self::TTL_SECONDS . ' seconds'))
            ->setDeeplinkToken(bin2hex(random_bytes(12)));

        $delivery = OtpDeliveryResult::success(
            null,
            'Код отправлен в SMS на ваш номер телефона',
        );
        if ($configured && $sender instanceof OtpSenderInterface) {
            $delivery = $sender->send($phone, $code, new PhoneOtpChallengeContext(
                (string) $challenge->getDeeplinkToken(),
            ));
            if (!$delivery->ok) {
                throw new \DomainException($delivery->errorCode ?? 'channel_failed');
            }
            $challenge->setSentAt(new \DateTimeImmutable());
        }

        $this->em->persist($challenge);
        $this->em->flush();

        $payload = [
            'ok' => true,
            'channel' => $channel,
            'resend_after_sec' => $this->resendAfterForResponse($phone, $priorCount),
            'sent_count' => $priorCount + 1,
            'ttl_sec' => self::TTL_SECONDS,
            'instruction' => $delivery->instruction
                ?? 'Код отправлен в SMS на ваш номер телефона',
        ];
        if ($delivery->deeplink !== null) {
            $payload['deeplink'] = $delivery->deeplink;
        }
        // Код в ответе — только при локальной разработке без SMS-провайдера: иначе вход без доступа к телефону.
        if ($this->debug && !$configured) {
            $payload['dev_code'] = $code;
        }

        return $payload;
    }

    /**
     * @return array{user: User}|array{registration_required: true, otp_ticket: string, phone: string}
     */
    public function verify(string $rawPhone, string $code): array
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            throw new \DomainException('invalid_phone');
        }
        $code = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            throw new \DomainException('invalid_code');
        }

        $challenge = $this->latestOpenChallenge($phone);
        if ($challenge === null) {
            throw new \DomainException('otp_not_found');
        }
        if ($challenge->isExpired()) {
            throw new \DomainException('otp_expired');
        }
        if ($challenge->getAttempts() >= self::MAX_ATTEMPTS) {
            throw new \DomainException('otp_locked');
        }

        $challenge->incrementAttempts();
        $this->em->flush();

        if (!password_verify($code, $challenge->getCodeHash())) {
            throw new \DomainException('invalid_code');
        }

        $user = $this->findUserByPhone($phone);
        if ($user instanceof User) {
            if ($user->isBlocked()) {
                throw new \DomainException('user_blocked');
            }
            $challenge->setConsumedAt(new \DateTimeImmutable());
            $challenge->setDeliveryCode(null);
            $this->em->flush();

            return ['user' => $user];
        }

        $ticket = bin2hex(random_bytes(24));
        $challenge
            ->setRegistrationTicket($ticket)
            ->setRegistrationTicketExpiresAt(new \DateTimeImmutable('+' . self::TICKET_TTL_SECONDS . ' seconds'))
            ->setConsumedAt(new \DateTimeImmutable())
            ->setDeliveryCode(null);
        $this->em->flush();

        return [
            'registration_required' => true,
            'otp_ticket' => $ticket,
            'phone' => $phone,
        ];
    }

    /** Телефон, подтверждённый по SMS, для ещё не использованного билета регистрации. */
    public function peekRegistrationTicketPhone(string $ticket): ?string
    {
        $ticket = trim($ticket);
        if ($ticket === '') {
            return null;
        }
        $challenge = $this->em->getRepository(PhoneOtpChallenge::class)->findOneBy([
            'registrationTicket' => $ticket,
        ]);
        if (!$challenge instanceof PhoneOtpChallenge) {
            return null;
        }
        $expires = $challenge->getRegistrationTicketExpiresAt();
        if ($expires === null || $expires <= new \DateTimeImmutable()) {
            return null;
        }

        return $challenge->getPhone();
    }

    public function consumeRegistrationTicket(string $ticket): PhoneOtpChallenge
    {
        $ticket = trim($ticket);
        if ($ticket === '') {
            throw new \DomainException('invalid_ticket');
        }
        $challenge = $this->em->getRepository(PhoneOtpChallenge::class)->findOneBy([
            'registrationTicket' => $ticket,
        ]);
        if (!$challenge instanceof PhoneOtpChallenge) {
            throw new \DomainException('invalid_ticket');
        }
        $expires = $challenge->getRegistrationTicketExpiresAt();
        if ($expires === null || $expires <= new \DateTimeImmutable()) {
            throw new \DomainException('ticket_expired');
        }
        $challenge->setRegistrationTicket(null);
        $challenge->setRegistrationTicketExpiresAt(null);
        $this->em->flush();

        return $challenge;
    }

    public function handleMaxWebhook(array $payload): void
    {
        $text = $this->extractMaxStartText($payload);
        $chatId = $this->extractMaxChatId($payload);
        if ($text === null || $chatId === null) {
            return;
        }
        $token = $this->extractStartToken($text);
        if ($token === null) {
            return;
        }
        $challenge = $this->em->getRepository(PhoneOtpChallenge::class)->findOneBy([
            'deeplinkToken' => $token,
        ]);
        if (!$challenge instanceof PhoneOtpChallenge || $challenge->isExpired()) {
            return;
        }
        $code = $challenge->getDeliveryCode();
        if ($code === null || $code === '') {
            return;
        }
        $sender = $this->senders[OtpChannel::MAX] ?? null;
        if ($sender instanceof MaxBotOtpSender && $sender->deliverCodeToChat($chatId, $code)) {
            $challenge->setDeliveryCode(null);
            $challenge->setSentAt(new \DateTimeImmutable());
            $this->em->flush();
        }
    }

    public function findUserByPhone(string $phoneE164): ?User
    {
        return $this->findUserByPhoneInternal($phoneE164, true);
    }

    /** Для регистрации: занятый номер нельзя обойти даже у заблокированного аккаунта. */
    public function findUserByPhoneIncludingBlocked(string $phoneE164): ?User
    {
        return $this->findUserByPhoneInternal($phoneE164, false);
    }

    private function findUserByPhoneInternal(string $phoneE164, bool $activeOnly): ?User
    {
        $national = PhoneNormalizer::national10($phoneE164);
        if (strlen($national) !== 10) {
            return null;
        }

        $qb = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.phone LIKE :tail')
            ->setParameter('tail', PhoneNormalizer::looseLikePattern($national))
            ->orderBy('u.id', 'DESC')
            ->setMaxResults(20);
        if ($activeOnly) {
            $qb->andWhere('u.isBlocked = false');
        }

        /** @var list<User> $candidates */
        $candidates = $qb->getQuery()->getResult();

        foreach ($candidates as $user) {
            if (PhoneNormalizer::national10($user->getPhone()) === $national) {
                return $user;
            }
        }

        return null;
    }

    private function latestOpenChallenge(string $phone): ?PhoneOtpChallenge
    {
        /** @var PhoneOtpChallenge|null $row */
        $row = $this->em->createQueryBuilder()
            ->select('c')
            ->from(PhoneOtpChallenge::class, 'c')
            ->where('c.phone = :phone')
            ->andWhere('c.consumedAt IS NULL')
            ->orderBy('c.id', 'DESC')
            ->setParameter('phone', $phone)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    /**
     * Пустой / auto → первый настроенный sender (сейчас SMS).
     */
    private function resolveChannel(string $requested): string
    {
        if (!OtpChannel::isAuto($requested)) {
            return $requested;
        }
        foreach (OtpChannel::autoPriority() as $id) {
            $sender = $this->senders[$id] ?? null;
            if ($sender instanceof OtpSenderInterface && $sender->isConfigured()) {
                return $id;
            }
        }
        if ($this->debug) {
            return OtpChannel::SMS;
        }

        throw new \DomainException('channel_unavailable');
    }

    /** Сколько секунд клиент должен ждать до следующей отправки после этого запроса. */
    /**
     * Пауза после успешной отправки.
     * 1-я — 30 с, 2-я — 90 с, 3-я и 4-я — 120 с, 5-я — до конца часового окна.
     */
    private function resendAfterForResponse(string $phone, int $priorCount): int
    {
        $sent = $priorCount + 1;
        if ($sent >= self::HOUR_LIMIT) {
            return $this->secondsUntilHourSlotFrees($phone);
        }

        return $this->minIntervalBeforeNextRequest($sent);
    }

    /** Сколько секунд должно пройти после предыдущей SMS, если в этом часе уже $priorCount отправок. */
    private function minIntervalBeforeNextRequest(int $priorCount): int
    {
        return match ($priorCount) {
            0 => 0,
            1 => 30,
            2 => 90,
            default => 120,
        };
    }

    private function secondsUntilHourSlotFrees(string $phone): int
    {
        $sinceHour = new \DateTimeImmutable('-1 hour');
        $oldest = $this->em->createQueryBuilder()
            ->select('c')
            ->from(PhoneOtpChallenge::class, 'c')
            ->where('c.phone = :phone')
            ->andWhere('c.createdAt >= :since')
            ->orderBy('c.createdAt', 'ASC')
            ->setParameter('phone', $phone)
            ->setParameter('since', $sinceHour)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$oldest instanceof PhoneOtpChallenge) {
            return 3600;
        }

        return max(1, $oldest->getCreatedAt()->getTimestamp() + 3600 - time());
    }

    /** @return int число challenge за последний час до этой отправки */
    private function assertRateLimit(string $phone): int
    {
        $sinceHour = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');
        $countHour = (int) $this->em->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(PhoneOtpChallenge::class, 'c')
            ->where('c.phone = :phone')
            ->andWhere('c.createdAt >= :since')
            ->setParameter('phone', $phone)
            ->setParameter('since', $sinceHour)
            ->getQuery()
            ->getSingleScalarResult();
        if ($countHour >= self::HOUR_LIMIT) {
            throw new OtpCooldownException('otp_rate_limited', $this->secondsUntilHourSlotFrees($phone));
        }

        $minInterval = $this->minIntervalBeforeNextRequest($countHour);
        if ($minInterval > 0) {
            $latest = $this->em->createQueryBuilder()
                ->select('c')
                ->from(PhoneOtpChallenge::class, 'c')
                ->where('c.phone = :phone')
                ->orderBy('c.id', 'DESC')
                ->setParameter('phone', $phone)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
            if ($latest instanceof PhoneOtpChallenge) {
                $elapsed = time() - $latest->getCreatedAt()->getTimestamp();
                if ($elapsed < $minInterval) {
                    throw new OtpCooldownException('otp_too_soon', $minInterval - $elapsed);
                }
            }
        }

        return $countHour;
    }

    private function extractMaxStartText(array $payload): ?string
    {
        $candidates = [
            $payload['message']['body']['text'] ?? null,
            $payload['message']['text'] ?? null,
            $payload['update']['message']['body']['text'] ?? null,
        ];
        foreach ($candidates as $text) {
            if (\is_string($text) && trim($text) !== '') {
                return trim($text);
            }
        }

        return null;
    }

    private function extractMaxChatId(array $payload): int|string|null
    {
        $candidates = [
            $payload['message']['recipient']['chat_id'] ?? null,
            $payload['message']['chat_id'] ?? null,
            $payload['chat_id'] ?? null,
        ];
        foreach ($candidates as $id) {
            if ($id !== null && $id !== '') {
                return $id;
            }
        }

        return null;
    }

    private function extractStartToken(string $text): ?string
    {
        if (preg_match('/start(?:\s|=)([a-f0-9]{16,64})/i', $text, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('/^\/start\s+([a-f0-9]{16,64})/i', $text, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('/^[a-f0-9]{16,64}$/i', $text)) {
            return strtolower($text);
        }

        return null;
    }
}
