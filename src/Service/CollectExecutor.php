<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Symfony\Component\HttpFoundation\JsonResponse;

final class CollectExecutor
{
    private const STREAM_PREFIX = 'stream/';

    public function __construct(
        private readonly StreamExporter $exporter,
        private readonly EntityPaginator $paginator,
    ) {
    }

    /**
     * @param array{op: string, query: array<string, string>, max_bytes: int, batch: int, budget_ms: int} $request
     *
     * @return array{status: int, body: string, count: int, more: bool, cursor: string}
     */
    public function execute(array $request, int $budgetMs): array
    {
        $op = $request['op'];
        $query = $request['query'];
        $entity = str_starts_with($op, self::STREAM_PREFIX) ? substr($op, \strlen(self::STREAM_PREFIX)) : null;
        if ('counts' !== $op && 'updated' !== $op && (null === $entity || !StreamExporter::supports($entity))) {
            return self::failure(400, 'unknown_op', $query);
        }

        try {
            if ('counts' === $op) {
                return self::json(['success' => true, 'counts' => $this->paginator->counts()], 0);
            }
            if ('updated' === $op) {
                $payload = $this->paginator->updatedPayload(
                    (string) ($query['type'] ?? 'orders'),
                    (int) ($query['days'] ?? 30),
                    (int) ($query['hours'] ?? 0),
                    (int) ($query['limit'] ?? 200000),
                    (int) ($query['offset'] ?? 0),
                );

                return self::json($payload, $payload['count']);
            }
            $page = $this->exporter->page((string) $entity, $query, $request['batch'], $request['max_bytes'], max(1, min($request['budget_ms'], $budgetMs)));

            return [
                'status' => 200,
                'body' => $page['body'],
                'count' => $page['count'],
                'more' => $page['more'],
                'cursor' => (string) $page['cursor'],
            ];
        } catch (\Throwable $e) {
            return self::failure(500, (new \ReflectionClass($e))->getShortName(), $query);
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return array{status: int, body: string, count: int, more: bool, cursor: string}
     */
    private static function failure(int $status, string $error, array $query): array
    {
        return [
            'status' => $status,
            'body' => json_encode(['success' => false, 'error' => $error]) ?: '{"success":false}',
            'count' => 0,
            'more' => true,
            'cursor' => (string) StreamExporter::fromId($query['from_id'] ?? null),
        ];
    }

    /** @return array{status: int, body: string, count: int, more: bool, cursor: string} */
    private static function json(array $payload, int $count): array
    {
        return [
            'status' => 200,
            'body' => json_encode($payload, JsonResponse::DEFAULT_ENCODING_OPTIONS) ?: '{}',
            'count' => $count,
            'more' => false,
            'cursor' => '',
        ];
    }
}
