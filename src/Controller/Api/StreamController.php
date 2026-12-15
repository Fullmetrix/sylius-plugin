<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Controller\Api;

use Fullmetrix\SyliusPlugin\Security\HmacRequestVerifier;
use Fullmetrix\SyliusPlugin\Service\ConfigStore;
use Fullmetrix\SyliusPlugin\Service\EntityPaginator;
use Fullmetrix\SyliusPlugin\Service\StreamExporter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StreamController
{
    public function __construct(
        private readonly HmacRequestVerifier $verifier,
        private readonly ConfigStore $config,
        private readonly EntityPaginator $paginator,
        private readonly StreamExporter $exporter,
        private readonly string $pluginVersion,
    ) {
    }

    public function streamAll(Request $request): Response
    {
        $denied = $this->verifier->authorize($request, 'stream');
        if (null !== $denied) {
            return $denied;
        }

        $since = $this->parseSince($request);
        $fromId = max(0, (int) $request->query->get('from_id', 0));
        $this->markSyncStarted(null === $since ? 'bulk' : 'incremental');

        $response = $this->ndjsonResponse(function () use ($since, $fromId): \Generator {
            yield $this->encode([
                'type' => 'meta',
                'started_at' => $this->iso(),
                'mode' => 'fast_stream',
                'version' => $this->pluginVersion,
                'supports_from_id' => true,
            ]);

            $totalCount = 0;
            $counts = [];
            foreach (StreamExporter::ENTITIES as $entity) {
                $count = 0;
                $lastId = $fromId;
                try {
                    foreach ($this->exporter->groups($entity, 1000, $since, $fromId) as $rowId => $lines) {
                        foreach ($lines as $line) {
                            yield $line;
                            ++$count;
                        }
                        $lastId = $rowId ?? $lastId;
                    }
                } catch (\Throwable $e) {
                    yield $this->fatal($entity, $lastId, $count, $e);

                    return;
                }
                yield $this->encode(['type' => 'entity_complete', 'entity' => $entity, 'count' => $count]);
                $counts[$entity] = $count;
                $totalCount += $count;
            }

            $this->markSyncCompleted($counts);

            yield $this->encode(['type' => 'done', 'completed_at' => $this->iso(), 'count' => $totalCount]);
        });

        $this->config->set(ConfigStore::KEY_EXPORT_COUNT, ((int) $this->config->get(ConfigStore::KEY_EXPORT_COUNT, 0)) + 1);

        return $response;
    }

    public function streamEntity(Request $request, string $entity): Response
    {
        $denied = $this->verifier->authorize($request, 'stream/' . $entity);
        if (null !== $denied) {
            return $denied;
        }
        if (null === $this->paginator->resolveClass($entity)) {
            return new JsonResponse(['success' => false, 'error' => 'unknown_entity'], Response::HTTP_BAD_REQUEST);
        }

        $since = $this->parseSince($request);
        $fromId = max(0, (int) $request->query->get('from_id', 0));
        $this->markSyncStarted(null === $since ? 'bulk' : 'incremental');

        $response = $this->ndjsonResponse(function () use ($entity, $since, $fromId): \Generator {
            yield $this->encode([
                'type' => 'meta',
                'entity' => $entity,
                'started_at' => $this->iso(),
                'mode' => 'fast_stream',
                'version' => $this->pluginVersion,
                'supports_from_id' => true,
            ]);

            $count = 0;
            $lastId = $fromId;
            try {
                foreach ($this->exporter->groups($entity, 1000, $since, $fromId) as $rowId => $lines) {
                    foreach ($lines as $line) {
                        yield $line;
                        ++$count;
                    }
                    $lastId = $rowId ?? $lastId;
                }
            } catch (\Throwable $e) {
                yield $this->fatal($entity, $lastId, $count, $e);

                return;
            }

            $this->markSyncCompleted([$entity => $count]);

            yield $this->encode(['type' => 'entity_complete', 'entity' => $entity, 'count' => $count]);
            yield $this->encode(['type' => 'done', 'completed_at' => $this->iso(), 'count' => $count]);
        });

        $this->config->set(ConfigStore::KEY_EXPORT_COUNT, ((int) $this->config->get(ConfigStore::KEY_EXPORT_COUNT, 0)) + 1);

        return $response;
    }

    private function markSyncStarted(string $syncType): void
    {
        $this->config->set(ConfigStore::KEY_SYNC_IN_PROGRESS, [
            'started_at' => time(),
            'type' => $syncType,
        ]);
    }

    /**
     * @param array<string, int> $counts
     */
    private function markSyncCompleted(array $counts): void
    {
        $previous = $this->config->get(ConfigStore::KEY_LAST_SYNC);
        $entities = \is_array($previous) && \is_array($previous['entities'] ?? null)
            ? $previous['entities']
            : [];

        foreach ($counts as $entity => $count) {
            $entities[$entity] = (int) $count;
        }

        $this->config->set(ConfigStore::KEY_LAST_SYNC, [
            'completed_at' => time(),
            'entities' => $entities,
        ]);
        $this->config->set(ConfigStore::KEY_SYNC_IN_PROGRESS, null);
    }

    private function ndjsonResponse(callable $generator): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($generator) {
            foreach ($generator() as $line) {
                echo $line;
                flush();
            }
        });
        $response->headers->set('Content-Type', 'application/x-ndjson');
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Cache-Control', 'no-cache');

        return $response;
    }

    private function parseSince(Request $request): ?string
    {
        return StreamExporter::since($request->query->get('sync_type', 'full'), $request->query->get('since'));
    }

    private function fatal(string $entity, int $lastId, int $sent, \Throwable $e): string
    {
        return $this->encode([
            'type' => 'fatal',
            'entity' => $entity,
            'reason' => 'exception',
            'error' => (new \ReflectionClass($e))->getShortName(),
            'last_id' => $lastId,
            'sent' => $sent,
        ]);
    }

    private function encode(array $row): string
    {
        return $this->exporter->encode($row);
    }

    private function iso(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}
