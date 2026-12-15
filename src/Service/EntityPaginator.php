<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Sylius\Component\Promotion\Model\PromotionInterface;

final class EntityPaginator
{
    private const MAX_PER_PAGE = 500;
    private const MAX_CREDIT_MEMO_ORDERS = 5000;
    private const CREDIT_MEMO_INTERFACE = 'Sylius\\RefundPlugin\\Entity\\CreditMemoInterface';
    private const CREDIT_MEMO_CLASS = 'Sylius\\RefundPlugin\\Entity\\CreditMemo';

    /** @var list<string> */
    private array $creditMemoClasses = [self::CREDIT_MEMO_INTERFACE, self::CREDIT_MEMO_CLASS];

    /** @var array<string, array{field: string, values: list<int|string>}|null> */
    private array $creditMemoOrders = [];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{items: array<int, object>, total: int}
     */
    public function paginate(string $entity, int $page, int $perPage, ?string $since = null): array
    {
        $class = $this->resolveClass($entity);
        if (null === $class) {
            return ['items' => [], 'total' => 0];
        }

        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        $qb = $this->em->getRepository($class)->createQueryBuilder('e');
        $this->applyEntityFilters($qb, $entity, $class, $since);
        $qb->orderBy('e.id', 'ASC');
        $qb->setFirstResult(($page - 1) * $perPage);
        $qb->setMaxResults($perPage);

        $paginator = new Paginator($qb->getQuery(), false);

        return [
            'items' => iterator_to_array($paginator->getIterator()),
            'total' => $paginator->count(),
        ];
    }

    /**
     * @return iterable<object>
     */
    public function streamKeyset(string $entity, int $batchSize = 1000, ?string $since = null, int $fromId = 0): iterable
    {
        $class = $this->resolveClass($entity);
        if (null === $class) {
            return;
        }

        $lastId = $fromId;
        while (true) {
            $qb = $this->em->getRepository($class)->createQueryBuilder('e')
                ->andWhere('e.id > :lastId')
                ->setParameter('lastId', $lastId)
                ->orderBy('e.id', 'ASC')
                ->setMaxResults($batchSize);

            $this->applyEntityFilters($qb, $entity, $class, $since);

            $rows = $qb->getQuery()->getResult();
            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                yield $row;
                if (method_exists($row, 'getId')) {
                    $lastId = (int) $row->getId();
                }
            }

            $this->em->clear();

            if (\count($rows) < $batchSize) {
                break;
            }
        }
    }

    public function countByEntity(string $entity, ?string $since = null): int
    {
        $class = $this->resolveClass($entity);
        if (null === $class) {
            return 0;
        }

        $qb = $this->em->getRepository($class)->createQueryBuilder('e')->select('COUNT(e.id)');
        $this->applyEntityFilters($qb, $entity, $class, $since);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return [
            'orders' => $this->countByEntity('orders'),
            'customers' => $this->countByEntity('customers'),
            'products' => $this->countByEntity('products'),
            'categories' => $this->countByEntity('categories'),
            'coupons' => $this->countByEntity('coupons'),
            'refunds' => $this->countByEntity('refunds'),
        ];
    }

    /** @return array{success: true, type: string, from: string, count: int, items: array<int, array{id: int, last_updated: int}>} */
    public function updatedPayload(string $type, int $days, int $hours, int $limit, int $offset): array
    {
        $items = $this->recentlyUpdated($type, $days, $hours, $limit, $offset);

        return [
            'success' => true,
            'type' => $type,
            'from' => (new \DateTimeImmutable())->modify('-' . $days . ' days -' . $hours . ' hours')->format('Y-m-d H:i:s'),
            'count' => \count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array<int, array{id: int, last_updated: int}>
     */
    public function recentlyUpdated(string $entity, int $days, int $hours, int $limit, int $offset): array
    {
        $class = $this->resolveClass($entity);
        if (null === $class || !$this->hasField($class, 'updatedAt')) {
            return [];
        }

        $cutoff = (new \DateTimeImmutable())->modify('-' . $days . ' days -' . $hours . ' hours');
        $qb = $this->em->getRepository($class)->createQueryBuilder('e')
            ->select('e.id', 'e.updatedAt')
            ->where('e.updatedAt >= :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('e.id', 'ASC')
            ->setMaxResults(min(500_000, $limit))
            ->setFirstResult($offset);

        $this->applyEntityFilters($qb, $entity, $class, null);

        $result = [];
        foreach ($qb->getQuery()->getResult() as $row) {
            $result[] = [
                'id' => (int) $row['id'],
                'last_updated' => $row['updatedAt'] instanceof \DateTimeInterface ? $row['updatedAt']->getTimestamp() : 0,
            ];
        }

        return $result;
    }

    private function applyEntityFilters(QueryBuilder $qb, string $entity, string $class, ?string $since): void
    {
        if ('orders' === $entity || 'refunds' === $entity) {
            $qb->andWhere('e.state != :cartState')->setParameter('cartState', OrderInterface::STATE_CART);
        }
        if ('coupons' === $entity) {
            $qb->andWhere('e.couponBased = :cb')->setParameter('cb', true);
        }
        if ('refunds' === $entity) {
            $qb->andWhere('e.paymentState IN (:ps)')->setParameter('ps', ['refunded', 'partially_refunded']);
        }
        if (null !== $since && $this->hasField($class, 'updatedAt')) {
            $changed = $this->hasField($class, 'createdAt')
                ? '(e.updatedAt >= :since OR (e.updatedAt IS NULL AND e.createdAt >= :since))'
                : 'e.updatedAt >= :since';
            $memos = 'refunds' === $entity ? $this->creditMemoOrdersSince($this->sinceWallClock($since)) : null;
            if (null !== $memos && [] !== $memos['values']) {
                $changed = '(' . $changed . ' OR e.' . $memos['field'] . ' IN (:creditMemoOrders))';
                $qb->setParameter('creditMemoOrders', $memos['values']);
            }
            $qb->andWhere($changed);
            $qb->setParameter('since', $this->sinceWallClock($since));
        }
    }

    /**
     * Commandes ayant recu un avoir de sylius/refund-plugin depuis $since. Un
     * deuxieme remboursement partiel ne change pas la commande (son updatedAt
     * reste celui du premier) : sans cette liste, il n'est jamais rattrape si
     * son envoi immediat s'est perdu. null quand le plugin est absent ou que
     * sa table n'est pas lisible.
     *
     * @return array{field: string, values: list<int|string>}|null
     */
    private function creditMemoOrdersSince(\DateTimeImmutable $since): ?array
    {
        $key = $since->format('Y-m-d H:i:s');
        if (\array_key_exists($key, $this->creditMemoOrders)) {
            return $this->creditMemoOrders[$key];
        }
        $this->creditMemoOrders = [$key => null];
        $candidates = array_values(array_filter(
            $this->creditMemoClasses,
            static fn (string $name): bool => interface_exists($name) || class_exists($name),
        ));
        if ([] === $candidates) {
            return null;
        }

        try {
            $metadata = null;
            foreach ($candidates as $candidate) {
                try {
                    $metadata = $this->em->getClassMetadata($candidate);

                    break;
                } catch (\Throwable) {
                    continue;
                }
            }
            if (null === $metadata || !$metadata->hasField('issuedAt')) {
                return null;
            }
            [$select, $field] = match (true) {
                $metadata->hasAssociation('order') => ['IDENTITY(cm.order)', 'id'],
                $metadata->hasField('orderNumber') => ['cm.orderNumber', 'number'],
                default => [null, null],
            };
            if (null === $select) {
                return null;
            }
            $rows = $this->em->createQueryBuilder()
                ->select($select . ' AS ref')
                ->from($metadata->getName(), 'cm')
                ->andWhere('cm.issuedAt >= :since')
                ->setParameter('since', $since)
                ->setMaxResults(self::MAX_CREDIT_MEMO_ORDERS)
                ->getQuery()
                ->getScalarResult();
            $values = [];
            foreach ($rows as $row) {
                if (null !== $row['ref'] && '' !== $row['ref']) {
                    $values[] = 'id' === $field ? (int) $row['ref'] : (string) $row['ref'];
                }
            }

            return $this->creditMemoOrders[$key] = ['field' => $field, 'values' => array_values(array_unique($values))];
        } catch (\Throwable) {
            return null;
        }
    }

    public function resolveClass(string $entity): ?string
    {
        return match ($entity) {
            'orders', 'refunds' => OrderInterface::class,
            'customers' => CustomerInterface::class,
            'products' => ProductInterface::class,
            'categories' => TaxonInterface::class,
            'coupons' => PromotionInterface::class,
            default => null,
        };
    }

    private function hasField(string $class, string $field): bool
    {
        try {
            $metadata = $this->em->getClassMetadata($class);

            return $metadata->hasField($field);
        } catch (\Throwable) {
            return false;
        }
    }

    private function sinceWallClock(string $since): \DateTimeImmutable
    {
        $received = new \DateTimeImmutable($since);
        $local = $received->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        return $local->format('Y-m-d H:i:s') < $received->format('Y-m-d H:i:s') ? $local : $received;
    }
}
