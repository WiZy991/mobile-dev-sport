<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\AccessLog;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
use App\Entity\User;
use App\Service\ClubTimezone;
use Doctrine\ORM\EntityManagerInterface;

/**
 * С 1 января 2027 разовое посещение можно купить только один раз
 * и только если клиент ещё ни разу не проходил в клуб.
 */
final class SingleVisitPurchasePolicy
{
    public const EFFECTIVE_FROM = '2027-01-01';

    public const DENIAL_MESSAGE = 'Разовое посещение доступно только новым клиентам, которые ещё не были в клубе, и только один раз.';

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function isSingleVisitPlan(SubscriptionPlan $plan): bool
    {
        return $plan->getVisitsCount() === 1;
    }

    public function isRestrictionActive(?\DateTimeImmutable $now = null): bool
    {
        $now ??= ClubTimezone::now();
        $from = new \DateTimeImmutable(self::EFFECTIVE_FROM . ' 00:00:00', ClubTimezone::zone());

        return $now >= $from;
    }

    public function denialReason(?User $user, SubscriptionPlan $plan, ?\DateTimeImmutable $now = null): ?string
    {
        if (!$this->isRestrictionActive($now) || !$this->isSingleVisitPlan($plan)) {
            return null;
        }
        if ($user === null) {
            return self::DENIAL_MESSAGE;
        }
        if ($this->hasGrantedVisit($user) || $this->alreadyHadSingleVisit($user)) {
            return self::DENIAL_MESSAGE;
        }

        return null;
    }

    public function canPurchase(?User $user, SubscriptionPlan $plan, ?\DateTimeImmutable $now = null): bool
    {
        return $this->denialReason($user, $plan, $now) === null;
    }

    private function hasGrantedVisit(User $user): bool
    {
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(AccessLog::class, 'a')
            ->andWhere('a.user = :user')
            ->andWhere('a.eventType = :entry')
            ->andWhere('a.result = :granted')
            ->setParameter('user', $user)
            ->setParameter('entry', 'entry')
            ->setParameter('granted', 'granted')
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    private function alreadyHadSingleVisit(User $user): bool
    {
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Subscription::class, 's')
            ->join('s.plan', 'p')
            ->andWhere('s.user = :user')
            ->andWhere('p.visitsCount = 1 OR s.visitsTotal = 1')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }
}
