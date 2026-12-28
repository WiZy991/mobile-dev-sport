<?php

namespace App\Service\Payment;

use App\Entity\Club;
use App\Entity\Payment;
use App\Entity\SubscriptionPlan;
use App\Entity\User;
use App\Service\Api\SberMobileAuthService;
use Doctrine\ORM\EntityManagerInterface;

class SubscriptionPaymentInitService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriptionPurchaseQuoteService $quoteService,
        private readonly AlfaAcquiringClient $alfaClient,
        private readonly SberMobileAuthService $sberMobileAuth,
        private readonly bool $requireSberVerificationBeforePurchase,
        private readonly string $returnUrlBase,
        private readonly string $failUrlBase,
        private readonly string $callbackUrl,
        private readonly int $sessionTimeoutSecs,
        private readonly bool $fiscalizationEnabled,
        private readonly int $taxType,
        private readonly YooKassaClient $yooKassaClient,
        private readonly SingleVisitPurchasePolicy $singleVisitPurchasePolicy,
    ) {}

    /**
     * @return array{payment: Payment}|array{error: array<string, mixed>, status: int}
     */
    public function init(
        User $user,
        SubscriptionPlan $plan,
        string $promoCodeRaw,
        string $deepLinkScheme = 'dobrozal',
        mixed $clubIdRaw = null,
    ): array {
        $singleVisitDenial = $this->singleVisitPurchasePolicy->denialReason($user, $plan);
        if ($singleVisitDenial !== null) {
            return [
                'error' => [
                    'error' => $singleVisitDenial,
                    'message' => $singleVisitDenial,
                    'code' => 'single_visit_not_allowed',
                ],
                'status' => 403,
            ];
        }

        $yooKassa = $this->usesYooKassa($deepLinkScheme);
        if (!$yooKassa) {
            $sberGate = $this->checkSberGate($user);
            if ($sberGate !== null) {
                return $sberGate;
            }
        }

        if (!$user->hasRequiredDataForSubscription()) {
            return [
                'error' => [
                    'error' => 'Для покупки абонемента заполните паспортные данные в приложении',
                    'code' => 'passport_required',
                    'message' => 'Для покупки абонемента заполните паспортные данные. Разлогиниваться не нужно — укажите их на шаге перед оплатой.',
                ],
                'status' => 400,
            ];
        }

        $issueClub = $this->resolveIssueClub($user, $clubIdRaw);
        if ($issueClub === null) {
            return [
                'error' => [
                    'error' => 'Не выбран зал для абонемента. Выберите клуб в профиле и повторите покупку.',
                    'message' => 'Не выбран зал для абонемента. Выберите клуб в профиле и повторите покупку.',
                    'code' => 'club_required',
                ],
                'status' => 400,
            ];
        }

        // Предпочтительный зал в профиле = зал этой покупки (главная/QR/заполненность).
        $user->setClub($issueClub);
        $this->em->flush();

        $quote = $this->quoteService->quote($plan, $promoCodeRaw, false, $user);

        if ($quote->amountKopecks <= 0) {
            return [
                'error' => ['error' => 'Сумма заказа должна быть больше нуля'],
                'status' => 400,
            ];
        }

        if ($yooKassa && !$this->yooKassaClient->isConfigured()) {
            return [
                'error' => [
                    'error' => 'ЮKassa не настроена на сервере',
                    'message' => 'Онлайн-оплата временно недоступна. Обратитесь к администратору клуба.',
                    'code' => 'yookassa_not_configured',
                ],
                'status' => 503,
            ];
        }

        $reusable = $yooKassa
            ? $this->findReusableYooKassaPayment($user, $plan, $quote->amountKopecks, $issueClub)
            : $this->findReusablePendingPayment($user, $plan, $quote->amountKopecks, $issueClub);
        if ($reusable !== null) {
            return ['payment' => $reusable];
        }

        $payment = (new Payment())
            ->setUser($user)
            ->setType(Payment::TYPE_SUBSCRIPTION)
            ->setSubscriptionPlan($plan)
            ->setClub($issueClub)
            ->setPromoCode($quote->promo)
            ->setAmountKopecks($quote->amountKopecks)
            ->setDiscountAmount($quote->discountAmount)
            ->setStatus(Payment::STATUS_PENDING)
            ->setExpiresAt((new \DateTimeImmutable())->modify('+' . $this->sessionTimeoutSecs . ' seconds'));

        $this->em->persist($payment);
        $this->em->flush();

        $orderNumber = sprintf('sub-%d-%s', $payment->getId(), bin2hex(random_bytes(4)));
        $payment->setOrderNumber($orderNumber);
        if ($yooKassa) {
            $payment->setGateway(Payment::GATEWAY_YOOKASSA);
            $this->em->flush();

            return ['payment' => $payment];
        }

        $payment->setGateway(Payment::GATEWAY_ALFA);
        $this->em->flush();

        $returnUrl = $this->appendPaymentId($this->returnUrlBase, $payment->getId(), 'success', $deepLinkScheme);
        $failUrl = $this->appendPaymentId($this->failUrlBase, $payment->getId(), 'fail', $deepLinkScheme);

        $orderBundle = null;
        if ($this->fiscalizationEnabled) {
            $orderBundle = $this->buildOrderBundle($plan, $quote);
        }

        $registerResponse = $this->alfaClient->registerOrder(new AlfaRegisterOrderRequest(
            orderNumber: $orderNumber,
            amountKopecks: $quote->amountKopecks,
            returnUrl: $returnUrl,
            failUrl: $failUrl,
            description: 'Абонемент: ' . $plan->getName(),
            dynamicCallbackUrl: $this->callbackUrl !== '' ? $this->callbackUrl : null,
            email: $user->getEmail(),
            phone: $this->normalizePhone($user->getPhone()),
            orderBundle: $orderBundle,
            sessionTimeoutSecs: $this->sessionTimeoutSecs,
        ));

        if (!$registerResponse->isSuccess()) {
            $payment->setStatus(Payment::STATUS_FAILED)
                ->setFailureReason($registerResponse->errorMessage ?? 'register.do failed');
            $this->em->flush();

            return [
                'error' => [
                    'error' => $registerResponse->errorMessage ?? 'Не удалось зарегистрировать платёж',
                    'code' => 'alfa_register_failed',
                    'alfa_error_code' => $registerResponse->errorCode,
                ],
                'status' => 502,
            ];
        }

        $payment->setAlfaOrderId($registerResponse->orderId)
            ->setPaymentUrl($registerResponse->formUrl);
        $this->em->flush();

        return ['payment' => $payment];
    }

    private function resolveIssueClub(User $user, mixed $clubIdRaw): ?Club
    {
        $cid = 0;
        if ($clubIdRaw !== null && $clubIdRaw !== '') {
            $cid = (int) $clubIdRaw;
        }
        if ($cid > 0) {
            $club = $this->em->getRepository(Club::class)->find($cid);
            if ($club instanceof Club) {
                return $club;
            }
        }

        $preferred = $user->getClub();
        if ($preferred instanceof Club) {
            return $preferred;
        }

        $repo = $this->em->getRepository(Club::class);
        $visible = array_values(array_filter(
            $repo->findBy(['showInApp' => true]),
            static fn ($club): bool => $club instanceof Club,
        ));
        if (\count($visible) === 1) {
            return $visible[0];
        }

        $all = array_values(array_filter(
            $repo->findAll(),
            static fn ($club): bool => $club instanceof Club,
        ));
        if (\count($all) === 1) {
            return $all[0];
        }

        return null;
    }

    /**
     * Повторный «Купить» без оплаты — вернуть тот же pending, не плодить заказы в Альфе.
     */
    private function findReusablePendingPayment(
        User $user,
        SubscriptionPlan $plan,
        int $amountKopecks,
        Club $club,
    ): ?Payment {
        /** @var Payment|null $existing */
        $existing = $this->em->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->where('p.user = :user')
            ->andWhere('p.subscriptionPlan = :plan')
            ->andWhere('p.club = :club')
            ->andWhere('p.type = :type')
            ->andWhere('p.status = :pending')
            ->andWhere('p.amountKopecks = :amount')
            ->andWhere('p.gateway = :gateway')
            ->andWhere('p.paymentUrl IS NOT NULL')
            ->andWhere('p.expiresAt IS NULL OR p.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('plan', $plan)
            ->setParameter('club', $club)
            ->setParameter('type', Payment::TYPE_SUBSCRIPTION)
            ->setParameter('pending', Payment::STATUS_PENDING)
            ->setParameter('amount', $amountKopecks)
            ->setParameter('gateway', Payment::GATEWAY_ALFA)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $existing;
    }

    private function findReusableYooKassaPayment(
        User $user,
        SubscriptionPlan $plan,
        int $amountKopecks,
        Club $club,
    ): ?Payment {
        /** @var Payment|null $existing */
        $existing = $this->em->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->where('p.user = :user')
            ->andWhere('p.subscriptionPlan = :plan')
            ->andWhere('p.club = :club')
            ->andWhere('p.type = :type')
            ->andWhere('p.status = :pending')
            ->andWhere('p.amountKopecks = :amount')
            ->andWhere('p.gateway = :gateway')
            ->andWhere('p.expiresAt IS NULL OR p.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('plan', $plan)
            ->setParameter('club', $club)
            ->setParameter('type', Payment::TYPE_SUBSCRIPTION)
            ->setParameter('pending', Payment::STATUS_PENDING)
            ->setParameter('amount', $amountKopecks)
            ->setParameter('gateway', Payment::GATEWAY_YOOKASSA)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $existing;
    }

    private function usesYooKassa(string $deepLinkScheme): bool
    {
        return $deepLinkScheme === 'academywrestling';
    }

    /**
     * @return array{error: array<string, mixed>, status: int}|null
     */
    private function checkSberGate(User $user): ?array
    {
        if (!$this->requireSberVerificationBeforePurchase) {
            return null;
        }

        if (!$this->sberMobileAuth->isReady()) {
            return [
                'error' => [
                    'code' => 'sber_not_configured',
                    'error' => 'Включена обязательная верификация, но Сбер ID для приложения не настроен (SBER_ID_*, SBER_ID_MOBILE_REDIRECT_URI).',
                ],
                'status' => 503,
            ];
        }

        if ($user->getPassportVerificationStatus() !== 'verified') {
            try {
                $authorizeUrl = $this->sberMobileAuth->buildAuthorizeUrlForUser($user);
            } catch (\Throwable $e) {
                return [
                    'error' => [
                        'code' => 'sber_url_failed',
                        'error' => $e->getMessage(),
                    ],
                    'status' => 500,
                ];
            }

            return [
                'error' => [
                    'code' => 'verification_required',
                    'message' => 'Требуется верификация через Сбер ID. После успеха вернитесь в приложение и нажмите «Купить» снова.',
                    'authorize_url' => $authorizeUrl,
                ],
                'status' => 403,
            ];
        }

        return null;
    }

    private function appendPaymentId(string $baseUrl, int $paymentId, string $result = 'success', string $deepLinkScheme = 'dobrozal'): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl . $separator . http_build_query([
            'payment_id' => $paymentId,
            'result' => $result,
            'scheme' => $deepLinkScheme,
        ]);
    }

    private function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === null || $digits === '') {
            return null;
        }
        if (str_starts_with($digits, '8') && strlen($digits) === 11) {
            return '+7' . substr($digits, 1);
        }
        if (str_starts_with($digits, '7') && strlen($digits) === 11) {
            return '+' . $digits;
        }

        return $phone;
    }

    private function buildOrderBundle(SubscriptionPlan $plan, SubscriptionPurchaseQuote $quote): array
    {
        return [
            'cartItems' => [
                'items' => [[
                    'positionId' => 1,
                    'name' => 'Абонемент: ' . $plan->getName(),
                    'quantity' => ['value' => '1', 'measure' => 'шт'],
                    'itemAmount' => $quote->amountKopecks,
                    'itemPrice' => $quote->amountKopecks,
                    'tax' => ['taxType' => $this->taxType],
                    'itemAttributes' => [
                        'attributes' => [
                            ['name' => 'paymentMethod', 'value' => '1'],
                            ['name' => 'paymentObject', 'value' => '4'],
                        ],
                    ],
                ]],
            ],
        ];
    }
}
