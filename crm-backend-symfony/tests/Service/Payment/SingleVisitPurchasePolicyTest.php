<?php

declare(strict_types=1);

namespace App\Tests\Service\Payment;

use App\Entity\SubscriptionPlan;
use App\Service\ClubTimezone;
use App\Service\Payment\SingleVisitPurchasePolicy;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class SingleVisitPurchasePolicyTest extends TestCase
{
    public function testRestrictionStartsOnFirstOfJanuaryVladivostok(): void
    {
        $policy = new SingleVisitPurchasePolicy($this->createMock(EntityManagerInterface::class));
        $zone = ClubTimezone::zone();

        self::assertFalse($policy->isRestrictionActive(new \DateTimeImmutable('2026-12-31 23:59:59', $zone)));
        self::assertTrue($policy->isRestrictionActive(new \DateTimeImmutable('2027-01-01 00:00:00', $zone)));
    }

    public function testOnlyOneVisitPlansAreSingleVisit(): void
    {
        $policy = new SingleVisitPurchasePolicy($this->createMock(EntityManagerInterface::class));

        $single = (new SubscriptionPlan())->setName('Разовое')->setPrice(990)->setType('limited')->setVisitsCount(1);
        $month = (new SubscriptionPlan())->setName('Месяц')->setPrice(6000)->setType('unlimited')->setVisitsCount(null);
        $pack = (new SubscriptionPlan())->setName('8 посещений')->setPrice(4000)->setType('limited')->setVisitsCount(8);

        self::assertTrue($policy->isSingleVisitPlan($single));
        self::assertFalse($policy->isSingleVisitPlan($month));
        self::assertFalse($policy->isSingleVisitPlan($pack));
    }

    public function testBeforeCutoffSingleVisitStaysAvailableWithoutUser(): void
    {
        $policy = new SingleVisitPurchasePolicy($this->createMock(EntityManagerInterface::class));
        $plan = (new SubscriptionPlan())->setName('Разовое')->setPrice(990)->setType('limited')->setVisitsCount(1);
        $before = new \DateTimeImmutable('2026-12-31 12:00:00', ClubTimezone::zone());

        self::assertNull($policy->denialReason(null, $plan, $before));
    }

    public function testAfterCutoffAnonymousCatalogHidesSingleVisit(): void
    {
        $policy = new SingleVisitPurchasePolicy($this->createMock(EntityManagerInterface::class));
        $plan = (new SubscriptionPlan())->setName('Разовое')->setPrice(990)->setType('limited')->setVisitsCount(1);
        $after = new \DateTimeImmutable('2027-01-01 00:00:00', ClubTimezone::zone());

        self::assertSame(SingleVisitPurchasePolicy::DENIAL_MESSAGE, $policy->denialReason(null, $plan, $after));
    }
}
