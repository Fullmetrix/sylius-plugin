<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

final class CollectSchedule
{
    public const KEY = 'collect';

    public const BOOST_SECONDS = 900;

    public const BOOST_INTERVAL_SECONDS = 60;

    public const MIN_POLL_SECONDS = 30;

    public const MAX_POLL_SECONDS = 3600;

    public const FAILURES_BEFORE_PAUSE = 3;

    public const PAUSE_SECONDS = 300;

    public const RETRY_AFTER_FAILURE_SECONDS = 60;

    public function __construct(
        private readonly ConfigStore $config,
        private readonly string $pluginVersion,
    ) {
    }

    /** @return array{due_at: int, failures: int, paused_until: int, boost_until: int, version: string, pending: bool} */
    public function state(): array
    {
        $raw = $this->config->get(self::KEY);
        $raw = \is_array($raw) ? $raw : [];

        return [
            'due_at' => (int) ($raw['due_at'] ?? 0),
            'failures' => (int) ($raw['failures'] ?? 0),
            'paused_until' => (int) ($raw['paused_until'] ?? 0),
            'boost_until' => (int) ($raw['boost_until'] ?? 0),
            'version' => \is_string($raw['version'] ?? null) ? $raw['version'] : '',
            'pending' => true === ($raw['pending'] ?? false),
        ];
    }

    public function wake(int $now): bool
    {
        return $this->save(['due_at' => $now, 'failures' => 0, 'paused_until' => 0, 'boost_until' => $now + self::BOOST_SECONDS, 'version' => $this->pluginVersion, 'pending' => true]);
    }

    public function clear(): void
    {
        $this->config->delete(self::KEY);
        $this->config->delete(CollectLease::PASS);
        $this->config->delete(CollectLease::BROWSER);
    }

    public function isDue(int $now): bool
    {
        $state = $this->state();
        if ($state['version'] !== $this->pluginVersion) {
            $this->wake($now);

            return true;
        }

        return $state['paused_until'] <= $now && $state['due_at'] <= $now;
    }

    public function isPaused(int $now): bool
    {
        return $this->state()['paused_until'] > $now;
    }

    public function pending(int $now): bool
    {
        $state = $this->state();

        return $state['pending'] || $state['boost_until'] > $now;
    }

    public function recordSuccess(int $now, int $pollAfterSeconds, bool $workLeft): void
    {
        $state = $this->state();
        $poll = max(self::MIN_POLL_SECONDS, min(self::MAX_POLL_SECONDS, $pollAfterSeconds));
        $due = $workLeft ? $now : $now + $poll;
        if ($state['boost_until'] > $now) {
            $due = min($due, $now + self::BOOST_INTERVAL_SECONDS);
        }
        $this->save([
            'due_at' => $due,
            'failures' => 0,
            'paused_until' => 0,
            'pending' => $workLeft || $poll <= self::BOOST_INTERVAL_SECONDS,
        ] + $state);
    }

    public function recordFailure(int $now): void
    {
        $state = $this->state();
        $failures = $state['failures'] + 1;
        $paused = $failures >= self::FAILURES_BEFORE_PAUSE;
        $this->save([
            'due_at' => $now + ($paused ? self::PAUSE_SECONDS : self::RETRY_AFTER_FAILURE_SECONDS),
            'failures' => $paused ? 0 : $failures,
            'paused_until' => $paused ? $now + self::PAUSE_SECONDS : 0,
        ] + $state);
    }

    public function delay(int $now, int $seconds): void
    {
        $this->save(['due_at' => $now + $seconds] + $this->state());
    }

    private function save(array $state): bool
    {
        return $this->config->set(self::KEY, $state);
    }
}
