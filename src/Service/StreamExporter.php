<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Sylius\Component\Promotion\Model\PromotionInterface;

final class StreamExporter
{
    public const ENTITIES = ['orders', 'customers', 'products', 'categories', 'coupons', 'refunds'];

    public const MAX_PAGE_BATCH = 200;

    public function __construct(
        private readonly EntityPaginator $paginator,
        private readonly EntitySerializer $serializer,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public static function supports(string $entity): bool
    {
        return \in_array($entity, self::ENTITIES, true);
    }

    /** @return \Generator<int|null, list<string>> */
    public function groups(string $entity, int $batch, ?string $since, int $fromId): \Generator
    {
        foreach ($this->paginator->streamKeyset($entity, $batch, $since, $fromId) as $row) {
            $rowId = method_exists($row, 'getId') ? (int) $row->getId() : null;
            $cursor = null === $rowId ? null : ('products' === $entity ? $rowId - 1 : $rowId);
            $lines = [];
            foreach ($this->serializeRows($entity, $row) as $payload) {
                $lines[] = $this->encode(['type' => $this->lineType($entity), '_cursor' => $cursor, 'data' => $payload]);
            }
            yield $rowId => $lines;
        }
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{body: string, count: int, cursor: int, more: bool}
     */
    public function page(string $entity, array $query, int $batch, int $maxBytes, int $budgetMs): array
    {
        $fromId = self::fromId($query['from_id'] ?? null);
        $since = self::since($query['sync_type'] ?? null, $query['since'] ?? null);
        $batch = max(1, min(self::MAX_PAGE_BATCH, $batch));
        $started = microtime(true);

        try {
            return CollectPage::cut(
                $this->groups($entity, $batch, $since, $fromId),
                $fromId,
                max(1, $maxBytes),
                max(1, $budgetMs),
                static fn (): int => (int) ((microtime(true) - $started) * 1000),
            );
        } finally {
            $this->em->clear();
        }
    }

    public static function since(mixed $syncType, mixed $since): ?string
    {
        if (!\is_string($since) || '' === $since) {
            return null;
        }

        return 'incremental' === (\is_string($syncType) ? $syncType : 'full') ? $since : null;
    }

    public static function fromId(mixed $value): int
    {
        return \is_scalar($value) ? max(0, (int) $value) : 0;
    }

    public function lineType(string $entity): string
    {
        return match ($entity) {
            'orders' => 'order',
            'refunds' => 'refund',
            'customers' => 'customer',
            'products' => 'product',
            'categories' => 'category',
            'coupons' => 'coupon',
            default => $entity,
        };
    }

    public function encode(array $row): string
    {
        return (json_encode($row, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '{}') . "\n";
    }

    /** @return array<int, array<string, mixed>> */
    private function serializeRows(string $entity, object $row): array
    {
        return match (true) {
            ('orders' === $entity) && $row instanceof OrderInterface => [$this->serializer->serializeOrder($row)],
            ('refunds' === $entity) && $row instanceof OrderInterface => [$this->serializer->serializeRefund($row)],
            ('customers' === $entity) && $row instanceof CustomerInterface => [$this->serializer->serializeCustomer($row)],
            ('products' === $entity) && $row instanceof ProductInterface => $this->serializer->serializeProductRows($row),
            ('categories' === $entity) && $row instanceof TaxonInterface => [$this->serializer->serializeCategory($row)],
            ('coupons' === $entity) && $row instanceof PromotionInterface => [$this->serializer->serializeCoupon($row)],
            default => [],
        };
    }
}
