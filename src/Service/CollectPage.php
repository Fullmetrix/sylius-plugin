<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

final class CollectPage
{
    /**
     * @param iterable<int|null, list<string>> $groups
     * @param callable(): int                  $elapsedMs
     *
     * @return array{body: string, count: int, cursor: int, more: bool}
     */
    public static function cut(iterable $groups, int $fromId, int $maxBytes, int $budgetMs, callable $elapsedMs): array
    {
        $body = '';
        $count = 0;
        $cursor = $fromId;
        foreach ($groups as $key => $lines) {
            foreach ($lines as $line) {
                $body .= $line;
                ++$count;
            }
            if (null !== $key) {
                $cursor = (int) $key;
            }
            if (\strlen($body) >= $maxBytes || $elapsedMs() >= $budgetMs) {
                return ['body' => $body, 'count' => $count, 'cursor' => $cursor, 'more' => true];
            }
        }

        return ['body' => $body, 'count' => $count, 'cursor' => $cursor, 'more' => false];
    }
}
