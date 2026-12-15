<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Controller\Admin;

use Fullmetrix\SyliusPlugin\Service\CollectContext;
use Fullmetrix\SyliusPlugin\Service\CollectRunner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class CollectController
{
    public const TOKEN_ID = 'fullmetrix_collect';

    public function __construct(
        private readonly CollectRunner $runner,
        private readonly CollectContext $context,
        private readonly ?CsrfTokenManagerInterface $csrf = null,
    ) {
    }

    public function run(Request $request): Response
    {
        $token = $request->request->get('_token');
        if (null === $this->csrf || !\is_string($token) || !$this->csrf->isTokenValid(new CsrfToken(self::TOKEN_ID, $token))) {
            return new JsonResponse(['pending' => false], Response::HTTP_FORBIDDEN);
        }
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        try {
            $this->context->rememberSiteUrl($request);
            $this->runner->run('bo', CollectRunner::BROWSER_BUDGET_MS, '1' === $request->request->get('first'));
            $pending = $this->runner->pending();
        } catch (\Throwable) {
            $pending = false;
        }

        return new JsonResponse(['pending' => $pending], Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
