<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Fullmetrix\SyliusPlugin\Entity\FullmetrixConfig;

final class CollectLease
{
    public const PASS = 'collect_lease';

    public const BROWSER = 'collect_browser';

    public function __construct(private readonly PluginTable $tables)
    {
    }

    public function acquire(string $key, string $token, int $ttlSeconds): bool
    {
        if (!$this->tables->canWrite()) {
            return false;
        }

        try {
            $connection = $this->tables->connection();
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $value = json_encode($token);
            $taken = $connection->executeStatement(
                sprintf(
                    'UPDATE %s SET %s = ?, %s = ? WHERE %s = ? AND (%s IS NULL OR %s < ?)',
                    $this->table(),
                    $this->column('value'),
                    $this->column('updatedAt'),
                    $this->column('configKey'),
                    $this->column('value'),
                    $this->column('updatedAt'),
                ),
                [$value, $now, $key, $now->modify('-' . max(1, $ttlSeconds) . ' seconds')],
                [Types::TEXT, Types::DATETIME_IMMUTABLE, Types::STRING, Types::DATETIME_IMMUTABLE],
            );
            if (1 === $taken) {
                return true;
            }
            if (false !== $connection->fetchOne(sprintf('SELECT 1 FROM %s WHERE %s = ?', $this->table(), $this->column('configKey')), [$key])) {
                return false;
            }
            $connection->executeStatement(
                sprintf('INSERT INTO %s (%s, %s, %s) VALUES (?, ?, ?)', $this->table(), $this->column('configKey'), $this->column('value'), $this->column('updatedAt')),
                [$key, $value, $now],
                [Types::STRING, Types::TEXT, Types::DATETIME_IMMUTABLE],
            );

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    public function release(string $key, string $token): void
    {
        if (!$this->tables->canWrite()) {
            return;
        }

        try {
            $this->tables->connection()->executeStatement(
                sprintf('UPDATE %s SET %s = NULL WHERE %s = ? AND %s = ?', $this->table(), $this->column('value'), $this->column('configKey'), $this->column('value')),
                [$key, json_encode($token)],
                [Types::STRING, Types::TEXT],
            );
        } catch (\Throwable) {
        }
    }

    private function table(): string
    {
        return $this->tables->table(FullmetrixConfig::class);
    }

    private function column(string $field): string
    {
        return $this->tables->column(FullmetrixConfig::class, $field);
    }
}
