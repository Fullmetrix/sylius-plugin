<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Fullmetrix\SyliusPlugin\Entity\FullmetrixLog;
use Fullmetrix\SyliusPlugin\Service\CollectContext;
use Fullmetrix\SyliusPlugin\Service\ConfigStore;
use Fullmetrix\SyliusPlugin\Service\ConnectionManager;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final class ConnectionController
{
    public function __construct(
        private readonly ConfigStore $config,
        private readonly ConnectionManager $connection,
        private readonly EntityManagerInterface $em,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly ?CollectContext $collect = null,
        private readonly ?CsrfTokenManagerInterface $csrf = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $error = null;
        $submittedCode = null;

        if ($request->isMethod('POST') && !$this->config->isRegistered()) {
            $code = (string) $request->request->get('connection_code', '');
            $siteUrl = $request->getSchemeAndHttpHost();
            $result = $this->connection->connect($code, $siteUrl);

            if ($result['success']) {
                return new RedirectResponse(
                    $this->urls->generate('fullmetrix_admin_connection'),
                );
            }

            $error = $result['error'] ?? 'unknown_error';
            $submittedCode = $code;
        }

        $registered = $this->config->isRegistered();
        $collectToken = null;
        if ($registered) {
            try {
                $this->collect?->rememberSiteUrl($request);
                $collectToken = $this->csrf?->getToken(CollectController::TOKEN_ID)->getValue();
            } catch (\Throwable) {
                $collectToken = null;
            }
        }

        $template = $this->twig->getLoader()->exists('@SyliusAdmin/shared/layout/base.html.twig')
            ? '@FullmetrixPlugin/admin/dashboard.v2.html.twig'
            : '@FullmetrixPlugin/admin/dashboard.html.twig';

        return new Response($this->twig->render($template, [
            'registered' => $registered,
            'connection_code' => $this->config->getConnectionCode(),
            'collect_url' => null === $collectToken ? null : $this->urls->generate('fullmetrix_admin_collect'),
            'collect_token' => $collectToken,
            'error' => $error,
            'submitted_code' => $submittedCode,
            'last_sync' => $this->config->get(ConfigStore::KEY_LAST_SYNC),
            'sync_in_progress' => $this->config->isSyncInProgress(),
            'export_count' => (int) $this->config->get(ConfigStore::KEY_EXPORT_COUNT, 0),
            'webhooks_enabled' => true === $this->config->get(ConfigStore::KEY_WEBHOOKS_ENABLED, true),
            'logs' => $this->loadLogs(),
        ]));
    }

    public function disconnect(): RedirectResponse
    {
        $this->connection->disconnect();

        return new RedirectResponse(
            $this->urls->generate('fullmetrix_admin_connection'),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadLogs(): array
    {
        try {
            $rows = $this->em->getRepository(FullmetrixLog::class)
                ->createQueryBuilder('l')
                ->orderBy('l.createdAt', 'DESC')
                ->setMaxResults(30)
                ->getQuery()
                ->getResult();
        } catch (\Throwable) {
            return [];
        }

        $logs = [];
        foreach ($rows as $row) {
            if (!$row instanceof FullmetrixLog) {
                continue;
            }
            $logs[] = [
                'type' => $row->getType(),
                'message' => $row->getMessage(),
                'details' => $row->getDetails(),
                'count' => $row->getCount(),
                'created_at' => $row->getCreatedAt()->format('Y-m-d H:i:s'),
            ];
        }

        return $logs;
    }
}
