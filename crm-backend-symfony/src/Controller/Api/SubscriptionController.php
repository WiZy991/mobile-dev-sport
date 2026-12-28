<?php

namespace App\Controller\Api;

use App\Entity\Club;
use App\Entity\Sale;
use App\Entity\Subscription;
use App\Entity\SubscriptionPlan;
use App\Entity\User;
use App\Service\Admin\SubscriptionPlanCatalog;
use App\Service\Api\SberMobileAuthService;
use App\Service\Api\SubscriptionFreezePolicy;
use App\Service\Api\SubscriptionFreezeService;
use App\Service\Api\SubscriptionLifecycleService;
use App\Service\Api\SubscriptionQueueService;
use App\Service\CurrentUserResolver;
use App\Service\Notification\ClientNotificationScheduler;
use App\Service\Payment\SingleVisitPurchasePolicy;
use App\Service\Payment\SubscriptionPurchaseQuoteService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/api/v1/subscriptions')]
class SubscriptionController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CurrentUserResolver $userResolver,
        private readonly SberMobileAuthService $sberMobileAuth,
        private readonly SubscriptionFreezePolicy $freezePolicy,
        private readonly SubscriptionFreezeService $freezeService,
        private readonly SubscriptionLifecycleService $lifecycleService,
        private readonly SubscriptionPurchaseQuoteService $quoteService,
        private readonly SubscriptionPlanCatalog $planCatalog,
        private readonly bool $requireSberVerificationBeforePurchase = false,
        private readonly bool $alfaAcquiringEnabled = false,
        private readonly ClientNotificationScheduler $notificationScheduler,
        private readonly SubscriptionQueueService $queue,
        private readonly SingleVisitPurchasePolicy $singleVisitPurchasePolicy,
    ) {}

    #[Route('', name: 'api_subscriptions_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $auth = $this->userResolver->resolveAuthState($request);
        $user = $auth['user'];
        if (!$user instanceof User) {
            // Раньше отдавали [] при протухшем токене — приложение думало, что абонементов нет.
            return $this->json([
                'error' => $auth['message'] ?? 'Нужно войти в аккаунт ещё раз',
                'code' => $auth['code'] ?? 'unauthorized',
            ], 401);
        }

        $subs = $this->em->createQueryBuilder()
            ->select('s', 'p', 'c')
            ->from(Subscription::class, 's')
            ->leftJoin('s.plan', 'p')
            ->leftJoin('s.club', 'c')
            ->where('s.user = :user')
            ->setParameter('user', $user)
            ->orderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();

        $changed = false;
        foreach ($subs as $sub) {
            if (!$sub instanceof Subscription) {
                continue;
            }
            if ($this->lifecycleService->cancelIfVisitsExhausted($sub)) {
                $changed = true;
            }
            if ($this->lifecycleService->expireIfPastEndDate($sub)) {
                $changed = true;
            }
        }

        // Проставить club_id с оплаченного платежа, если абонемент ещё «без зала»
        // (иначе в профиле после смены клуба фильтр ведёт себя непредсказуемо).
        $orphanIds = [];
        foreach ($subs as $sub) {
            if ($sub instanceof Subscription && $sub->getId() && $sub->getClub() === null) {
                $orphanIds[] = (int) $sub->getId();
            }
        }
        if ($orphanIds !== []) {
            $payRows = $this->em->getConnection()->executeQuery(
                'SELECT p.subscription_id AS sid, p.club_id AS cid
                 FROM payments p
                 INNER JOIN (
                     SELECT subscription_id, MAX(id) AS max_id
                     FROM payments
                     WHERE subscription_id IN (' . implode(',', $orphanIds) . ')
                       AND club_id IS NOT NULL
                       AND status = \'paid\'
                     GROUP BY subscription_id
                 ) latest ON latest.max_id = p.id'
            )->fetchAllAssociative();
            $clubIdBySub = [];
            foreach ($payRows as $row) {
                $clubIdBySub[(int) $row['sid']] = (int) $row['cid'];
            }
            if ($clubIdBySub !== []) {
                $clubRepo = $this->em->getRepository(Club::class);
                foreach ($subs as $sub) {
                    if (!$sub instanceof Subscription || $sub->getClub() !== null) {
                        continue;
                    }
                    $cid = $clubIdBySub[(int) $sub->getId()] ?? 0;
                    if ($cid <= 0) {
                        continue;
                    }
                    $club = $clubRepo->find($cid);
                    if ($club instanceof Club) {
                        $sub->setClub($club);
                        $changed = true;
                    }
                }
            }
        }

        if ($changed) {
            $this->em->flush();
        }

        // Приложение показывает первым верхний абонемент — действующий важнее ожидающего.
        usort($subs, static function (Subscription $a, Subscription $b): int {
            return [SubscriptionQueueService::isWaiting($a), $b->getId()]
                <=> [SubscriptionQueueService::isWaiting($b), $a->getId()];
        });

        $saleBySubId = [];
        if ($subs !== []) {
            $ids = array_values(array_filter(array_map(
                static fn (Subscription $s): ?int => $s->getId(),
                $subs,
            )));
            if ($ids !== []) {
                $rows = $this->em->getConnection()->executeQuery(
                    'SELECT s.subscription_id AS sid, s.price AS price, s.product_name AS product_name
                     FROM sales s
                     INNER JOIN (
                         SELECT subscription_id, MIN(id) AS min_id
                         FROM sales
                         WHERE subscription_id IN (' . implode(',', array_map('intval', $ids)) . ')
                         GROUP BY subscription_id
                     ) first_sale ON first_sale.min_id = s.id'
                )->fetchAllAssociative();
                foreach ($rows as $row) {
                    $saleBySubId[(int) $row['sid']] = $row;
                }
            }
        }

        $data = array_map(function (Subscription $s) use ($saleBySubId) {
            $row = $this->serializeSubscription($s);
            $sale = $saleBySubId[$s->getId()] ?? null;
            if ($sale !== null) {
                $row['price'] = (float) $sale['price'];
                $productName = (string) $sale['product_name'];
                if (str_starts_with($productName, 'Абонемент: ')) {
                    $row['name'] = substr($productName, strlen('Абонемент: '));
                }
            }

            return $row;
        }, $subs);

        return $this->json($data);
    }

    #[Route('/purchase', name: 'api_subscriptions_purchase', methods: ['POST'])]
    public function purchase(Request $request): JsonResponse
    {
        if ($this->alfaAcquiringEnabled) {
            return $this->json([
                'error' => 'Покупка абонемента доступна через оплату. Используйте POST /api/v1/payments/subscription/init',
                'code' => 'use_payment_init',
            ], 410);
        }

        $user = $this->userResolver->resolve($request);
        if (!$user) {
            return $this->json(['error' => 'Нужно войти в аккаунт ещё раз'], 401);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $planIdRaw = $data['plan_id'] ?? $data['planId'] ?? '';
        $promoCodeRaw = trim((string) ($data['promo_code'] ?? $data['promoCode'] ?? ''));

        $plan = $this->quoteService->findPlan((string) $planIdRaw);
        if (!$plan) {
            return $this->json(['error' => 'Plan not found'], 404);
        }

        $sberGate = $this->checkSberGate($user);
        if ($sberGate !== null) {
            return $sberGate;
        }

        $singleVisitDenial = $this->singleVisitPurchasePolicy->denialReason($user, $plan);
        if ($singleVisitDenial !== null) {
            return $this->json([
                'error' => $singleVisitDenial,
                'message' => $singleVisitDenial,
                'code' => 'single_visit_not_allowed',
            ], 403);
        }

        $quote = $this->quoteService->quote($plan, $promoCodeRaw, false, $user);
        $price = $quote->finalPrice;
        $discountAmount = $quote->discountAmount;
        $promo = $quote->promo;

        $issueClub = $user->getClub();
        if ($issueClub === null) {
            $clubRepo = $this->em->getRepository(Club::class);
            if ((int) $clubRepo->count([]) === 1) {
                $issueClub = $clubRepo->findOneBy([]);
            }
        }

        $sub = new Subscription();
        $sub->setUser($user)
            ->setPlan($plan)
            ->setStatus('active')
            ->setVisitsUsed(0);

        $start = $this->queue->startDateFor($user, $issueClub, $plan);
        $sub->setStartDate($start);

        if ($plan->getDurationDays()) {
            $end = $start->modify('+' . $plan->getDurationDays() . ' days');
            $sub->setEndDate($end);
        }
        if ($plan->getVisitsCount()) {
            $sub->setVisitsTotal($plan->getVisitsCount());
        }
        $sub->setFreezeDaysTotal($this->freezePolicy->freezeDaysTotalForPlan($plan));
        $sub->setFreezeDaysUsed(0);
        if ($promo) {
            $sub->setPromoCode($promo);
        }

        $sub->setClub($issueClub);

        $this->em->persist($sub);
        $this->em->flush();

        $sale = (new Sale())
            ->setUser($user)
            ->setClientName($user->getName())
            ->setProductName('Абонемент: ' . $plan->getName())
            ->setQuantity(1)
            ->setPrice($price)
            ->setTotal($price)
            ->setPaymentMethod('app_acquiring_stub')
            ->setSubscription($sub)
            ->setClub($issueClub);
        if ($promo) {
            $sale->setPromoCode($promo);
            $sale->setDiscountAmount($discountAmount);
            $promo->incrementUsedCount();
        }
        $this->em->persist($sale);
        $this->em->flush();

        $this->notificationScheduler->scheduleSubscriptionExpiryReminders($sub);

        $result = $this->serializeSubscription($sub);
        $result['final_price'] = $price;
        if ($discountAmount > 0) {
            $result['discount_amount'] = $discountAmount;
            $result['original_price'] = $plan->getPrice();
        }
        return $this->json($result, 201);
    }

    #[Route('/plans', name: 'api_subscriptions_plans', methods: ['GET'])]
    public function plans(Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        $plans = array_values(array_filter(
            $this->planCatalog->sortForDisplay(
                $this->em->getRepository(SubscriptionPlan::class)->findAll(),
            ),
            fn (SubscriptionPlan $plan): bool => $this->singleVisitPurchasePolicy->canPurchase($user, $plan),
        ));

        $freezePolicy = $this->freezePolicy;
        $quoteService = $this->quoteService;
        // Абонемент действует только в клубе покупки — это выбранный клиентом зал.
        $clubName = $user?->getClub()?->getName();
        $queue = $this->queue;
        $data = array_map(static function (SubscriptionPlan $p) use ($freezePolicy, $quoteService, $user, $clubName, $queue) {
            $quote = $quoteService->quote($p, '', false, $user);
            $row = [
                'id' => 'plan-' . $p->getId(),
                'name' => $p->getName(),
                'description' => $p->getDescription(),
                'details' => $p->getDetails(),
                'club_name' => $clubName,
                'price' => $quote->finalPrice,
                'duration_days' => $p->getDurationDays(),
                'visits_count' => $p->getVisitsCount(),
                'type' => $p->getType(),
                'features' => [], // можно заполнить позже
                'is_popular' => $p->isPopular(),
                'freeze_days_total' => $freezePolicy->freezeDaysTotalForPlan($p),
                'starts_on' => $user !== null
                    ? $queue->startDateFor($user, $user->getClub(), $p)->format('Y-m-d')
                    : null,
            ];
            if ($quote->groupDiscountPercent !== null && $quote->discountAmount > 0) {
                $row['original_price'] = $quote->originalPrice;
                $row['group_discount_percent'] = $quote->groupDiscountPercent;
            }

            return $row;
        }, $plans);

        return $this->json($data);
    }

    #[Route('/{id}/freeze', name: 'api_subscriptions_freeze', methods: ['POST'])]
    public function freeze(string $id, Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if (!$user) {
            return $this->json(['error' => 'Нужно войти в аккаунт ещё раз'], 401);
        }

        $sub = $this->findSubscriptionByApiId($id);
        if (!$sub) {
            return $this->json(['error' => 'Subscription not found'], 404);
        }
        if ($sub->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $days = (int) $request->query->get('days', 0);
        $error = $this->freezeService->freeze($sub, $days);
        if ($error !== null) {
            return $this->json(['error' => $error], 400);
        }

        $this->em->flush();

        return $this->json($this->serializeSubscription($sub));
    }

    #[Route('/{id}/unfreeze', name: 'api_subscriptions_unfreeze', methods: ['POST'])]
    public function unfreeze(string $id, Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if (!$user) {
            return $this->json(['error' => 'Нужно войти в аккаунт ещё раз'], 401);
        }

        $sub = $this->findSubscriptionByApiId($id);
        if (!$sub) {
            return $this->json(['error' => 'Subscription not found'], 404);
        }
        if ($sub->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $error = $this->freezeService->unfreeze($sub);
        if ($error !== null) {
            return $this->json(['error' => $error], 400);
        }

        $this->em->flush();

        return $this->json($this->serializeSubscription($sub));
    }

    #[Route('/{id}/extend', name: 'api_subscriptions_extend', methods: ['POST'])]
    public function extend(string $id, Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if (!$user) {
            return $this->json(['error' => 'Нужно войти в аккаунт ещё раз'], 401);
        }

        $sub = $this->findSubscriptionByApiId($id);
        if (!$sub) {
            return $this->json(['error' => 'Subscription not found'], 404);
        }
        if ($sub->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $days = (int) ($data['days'] ?? $request->query->get('days', 0));
        $error = $this->lifecycleService->extend($sub, $days);
        if ($error !== null) {
            return $this->json(['error' => $error], 400);
        }

        $this->em->flush();

        return $this->json($this->serializeSubscription($sub));
    }

    #[Route('/{id}/cancel', name: 'api_subscriptions_cancel', methods: ['POST'])]
    public function cancel(string $id, Request $request): JsonResponse
    {
        $user = $this->userResolver->resolve($request);
        if (!$user) {
            return $this->json(['error' => 'Нужно войти в аккаунт ещё раз'], 401);
        }

        $sub = $this->findSubscriptionByApiId($id);
        if (!$sub) {
            return $this->json(['error' => 'Subscription not found'], 404);
        }
        if ($sub->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $error = $this->lifecycleService->cancel($sub);
        if ($error !== null) {
            return $this->json(['error' => $error], 400);
        }

        $this->em->flush();

        return $this->json($this->serializeSubscription($sub));
    }

    private function findSubscriptionByApiId(string $apiId): ?Subscription
    {
        // mobile присылает sub-1, вырежем префикс
        if (str_starts_with($apiId, 'sub-')) {
            $id = (int) substr($apiId, 4);
        } else {
            $id = (int) $apiId;
        }

        return $this->em->getRepository(Subscription::class)->find($id);
    }

    private function checkSberGate(User $user): ?JsonResponse
    {
        if (!$this->requireSberVerificationBeforePurchase) {
            return null;
        }

        if (!$this->sberMobileAuth->isReady()) {
            return $this->json([
                'code' => 'sber_not_configured',
                'error' => 'Включена обязательная верификация, но Сбер ID для приложения не настроен (SBER_ID_*, SBER_ID_MOBILE_REDIRECT_URI).',
            ], 503);
        }
        if ($user->getPassportVerificationStatus() !== 'verified') {
            try {
                $authorizeUrl = $this->sberMobileAuth->buildAuthorizeUrlForUser($user);
            } catch (\Throwable $e) {
                return $this->json([
                    'code' => 'sber_url_failed',
                    'error' => $e->getMessage(),
                ], 500);
            }

            return $this->json([
                'code' => 'verification_required',
                'message' => 'Требуется верификация через Сбер ID. После успеха вернитесь в приложение и нажмите «Купить» снова.',
                'authorize_url' => $authorizeUrl,
            ], 403);
        }

        return null;
    }

    private function serializeSubscription(Subscription $s): array
    {
        $plan = $s->getPlan();
        return [
            'id' => 'sub-' . $s->getId(),
            'name' => $plan->getName(),
            'description' => $plan->getDescription(),
            'type' => $plan->getType(),
            'start_date' => $s->getStartDate()->format('Y-m-d'),
            'end_date' => $s->getEndDate()?->format('Y-m-d'),
            'status' => SubscriptionQueueService::isWaiting($s) ? 'pending' : $s->getStatus(),
            'visits_total' => $s->getVisitsTotal(),
            'visits_used' => $s->getVisitsUsed() ?? 0,
            'freeze_days_total' => $this->freezeService->effectiveFreezeDaysTotal($s),
            'freeze_days_used' => $s->getFreezeDaysUsed() ?? 0,
            'is_frozen' => $s->getStatus() === 'frozen',
            'price' => $plan->getPrice(),
            'club_id' => $s->getClub()?->getId(),
            'club_name' => $s->getClub()?->getName(),
        ];
    }
}


