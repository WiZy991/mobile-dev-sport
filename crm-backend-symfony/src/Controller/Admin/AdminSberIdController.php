<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Service\Admin\SberIdOAuthService;
use App\Service\Api\SberIdProfileApplicator;
use App\Service\Api\SberIdTokenValidator;
use App\Service\Api\SberIdUserinfoJsonLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Route('/admin')]
final class AdminSberIdController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SberIdOAuthService $sberId,
        private readonly SberIdProfileApplicator $sberProfile,
        private readonly SberIdTokenValidator $sberTokenValidator,
        private readonly SberIdUserinfoJsonLogger $sberUserinfoLogger,
        private readonly string $sberRedirectUri,
    ) {
    }

    #[Route('/clients/{id}/verify/sber-id', name: 'admin_sber_id_start', methods: ['GET'])]
    public function start(int $id, Request $request): Response
    {
        if (!$this->sberId->isConfigured() || trim($this->sberRedirectUri) === '') {
            $this->addFlash('warning', 'Сбер ID сейчас недоступен. Обратитесь к администратору системы.');
            return $this->redirectToRoute('admin_client_show', ['id' => $id]);
        }

        $client = $this->em->getRepository(User::class)->find($id);
        if (!$client) {
            throw $this->createNotFoundException();
        }

        $session = $request->getSession();
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $session->set('sber_id_oauth', [
            'state' => $state,
            'nonce' => $nonce,
            'client_id' => $id,
        ]);

        $redirect = $this->buildCallbackAbsoluteUri($request);
        $url = $this->sberId->buildAuthorizeUrl($redirect, $state, $nonce);

        return $this->redirect($url);
    }

    #[Route('/oauth/sber-id/callback', name: 'admin_sber_id_callback', methods: ['GET'])]
    public function callback(Request $request): Response
    {
        $session = $request->getSession();
        $saved = $session->get('sber_id_oauth');
        $session->remove('sber_id_oauth');

        $state = (string) $request->query->get('state', '');
        if (!is_array($saved) || $state === '' || !hash_equals((string) ($saved['state'] ?? ''), $state)) {
            $this->addFlash('danger', 'Сессия подтверждения устарела. Попробуйте ещё раз.');
            return $this->redirectToRoute('admin_dashboard');
        }

        $error = $request->query->get('error');
        if ($error) {
            $this->addFlash('danger', 'Сбер ID отклонил вход. Попробуйте ещё раз.');
            return $this->redirectToRoute('admin_client_show', ['id' => (int) ($saved['client_id'] ?? 0)]);
        }

        $code = $request->query->get('code');
        if (!is_string($code) || $code === '') {
            $this->addFlash('danger', 'Сбер ID не завершил вход. Попробуйте ещё раз.');
            return $this->redirectToRoute('admin_client_show', ['id' => (int) ($saved['client_id'] ?? 0)]);
        }

        $clientUserId = (int) ($saved['client_id'] ?? 0);
        $client = $this->em->getRepository(User::class)->find($clientUserId);
        if (!$client) {
            throw $this->createNotFoundException();
        }

        $redirect = $this->buildCallbackAbsoluteUri($request);

        try {
            $tokens = $this->sberId->exchangeAuthorizationCode($code, $redirect);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Не удалось завершить вход через Сбер ID. Попробуйте ещё раз.');
            return $this->redirectToRoute('admin_client_show', ['id' => $clientUserId]);
        }

        $idToken = $tokens['id_token'] ?? null;
        if (!is_string($idToken) || $idToken === '') {
            $this->addFlash('danger', 'Не удалось получить данные входа Сбер ID. Попробуйте ещё раз.');
            return $this->redirectToRoute('admin_client_show', ['id' => $clientUserId]);
        }

        $expectedNonce = is_string($saved['nonce'] ?? null) ? $saved['nonce'] : null;
        try {
            $claims = $this->sberTokenValidator->validateAndDecode($idToken, $expectedNonce);
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', 'Не удалось проверить ответ Сбер ID. Попробуйте ещё раз.');

            return $this->redirectToRoute('admin_client_show', ['id' => $clientUserId]);
        }
        $sub = isset($claims['sub']) && is_string($claims['sub']) ? $claims['sub'] : null;

        $accessToken = isset($tokens['access_token']) && is_string($tokens['access_token']) ? $tokens['access_token'] : '';
        $userinfo = [];
        $userinfoError = null;
        if ($accessToken !== '') {
            try {
                $userinfo = $this->sberId->fetchUserInfo($accessToken);
            } catch (\Throwable $e) {
                $userinfoError = $e->getMessage();
            }
        }
        $merged = array_merge($claims, $userinfo);

        $this->sberProfile->apply($client, $merged);

        $grantedScope = isset($tokens['scope']) && is_string($tokens['scope']) ? $tokens['scope'] : '';

        $client
            ->setVerified(true)
            ->setSberId($sub)
            ->setPassportVerificationStatus('verified')
            ->setPassportVerifiedAt(new \DateTimeImmutable())
            ->setPassportVerificationProvider('sber_id')
            ->setPassportVerificationSubject($sub)
            ->setPassportVerificationAuditJson((string) json_encode([
                'id_token' => $claims,
                'userinfo_merge' => $merged,
                'granted_scope' => $grantedScope,
                'has_passport_in_userinfo' => $this->sberProfile->hasPassportPayload($merged),
                'userinfo_error' => $userinfoError,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        $this->em->flush();

        $this->sberUserinfoLogger->log($userinfo);

        if ($client->getPassportSeries() && $client->getPassportNumber()) {
            $this->addFlash('success', 'Клиент верифицирован через Сбер ID, паспортные данные сохранены.');
        } elseif ($userinfoError !== null) {
            $this->addFlash('warning', 'Вход через Сбер ID выполнен, но паспорт получить не удалось. Заполните паспорт вручную.');
        } elseif (!str_contains($grantedScope, 'maindoc')) {
            $this->addFlash('warning', 'Вход через Сбер ID выполнен, но паспорт не передан. Заполните паспорт вручную или повторите подтверждение.');
        } elseif (!$this->sberProfile->hasPassportPayload($merged)) {
            $this->addFlash('warning', 'Вход через Сбер ID выполнен, но паспорт не передан. Заполните паспорт вручную или повторите подтверждение.');
        } else {
            $this->addFlash('warning', 'Вход через Сбер ID выполнен, но паспорт не сохранился. Проверьте поля вручную.');
        }

        return $this->redirectToRoute('admin_client_show', ['id' => $clientUserId]);
    }

    private function buildCallbackAbsoluteUri(Request $request): string
    {
        if (trim($this->sberRedirectUri) !== '') {
            return trim($this->sberRedirectUri);
        }

        return $this->generateUrl('admin_sber_id_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
