<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

final class CollectRunner
{
    public const OUTCOME_INACTIVE = 'inactive';

    public const OUTCOME_NOT_DUE = 'not_due';

    public const OUTCOME_PAUSED = 'paused';

    public const OUTCOME_LOCKED = 'locked';

    public const OUTCOME_NO_SITE = 'no_site';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_DISCONNECTED = 'disconnected';

    public const OUTCOME_DONE = 'done';

    public const CLI_BUDGET_MS = 50000;

    public const BROWSER_BUDGET_MS = 12000;

    public const BROWSER_SPACING_SECONDS = 20;

    private const LEASE_SECONDS = 180;

    private const MIN_EXECUTE_MS = 1500;

    private const EXECUTE_RESERVE_MS = 1000;

    private const ACTIVE_POLL_SECONDS = 60;

    private const NO_SITE_RETRY_SECONDS = 600;

    public function __construct(
        private readonly ConfigStore $config,
        private readonly CollectSchedule $schedule,
        private readonly CollectLease $lease,
        private readonly CollectClient $client,
        private readonly CollectExecutor $executor,
        private readonly CollectContext $context,
        private readonly string $pluginVersion,
    ) {
    }

    public function isDue(): bool
    {
        $this->config->reset();

        return $this->config->isActive() && $this->schedule->isDue(time());
    }

    public function pending(): bool
    {
        return $this->config->isActive() && $this->schedule->pending(time());
    }

    public function runFromBrowser(): string
    {
        if (!$this->isDue()) {
            return self::OUTCOME_NOT_DUE;
        }
        if (!$this->lease->acquire(CollectLease::BROWSER, bin2hex(random_bytes(16)), self::BROWSER_SPACING_SECONDS)) {
            return self::OUTCOME_LOCKED;
        }

        return $this->run('t', self::BROWSER_BUDGET_MS);
    }

    public function run(string $src, int $budgetMs, bool $force = false): string
    {
        $deadline = microtime(true) + $budgetMs / 1000;
        $this->config->reset();
        if (!$this->config->isActive()) {
            return self::OUTCOME_INACTIVE;
        }
        $now = time();
        $due = $this->schedule->isDue($now);
        if ($this->schedule->isPaused($now)) {
            return self::OUTCOME_PAUSED;
        }
        if (!$force && !$due) {
            return self::OUTCOME_NOT_DUE;
        }
        $token = bin2hex(random_bytes(16));
        if (!$this->lease->acquire(CollectLease::PASS, $token, self::LEASE_SECONDS)) {
            return self::OUTCOME_LOCKED;
        }

        try {
            return $this->pass($src, $deadline);
        } finally {
            $this->lease->release(CollectLease::PASS, $token);
        }
    }

    private function pass(string $src, float $deadline): string
    {
        $left = static fn (): int => max(0, (int) (($deadline - microtime(true)) * 1000));
        $siteUrl = $this->context->siteUrl();
        if (null === $siteUrl) {
            $this->schedule->delay(time(), self::NO_SITE_RETRY_SECONDS);

            return self::OUTCOME_NO_SITE;
        }
        $code = (string) $this->config->getConnectionCode();
        $secret = (string) $this->config->getConnectionSecret();
        $pass = bin2hex(random_bytes(16));
        $claim = $this->client->claim($code, $secret, [
            'v' => 1,
            'pass' => $pass,
            'src' => $src,
            'left_ms' => $left(),
            'module_version' => $this->pluginVersion,
            'platform_version' => self::platformVersion(),
            'php_version' => \PHP_VERSION,
            'site_url' => $siteUrl,
        ], $left());
        if (!$claim['ok'] || null === $claim['reply']) {
            $this->schedule->recordFailure(time());

            return self::OUTCOME_FAILED;
        }
        $reply = $claim['reply'];
        $request = $reply['request'];
        $executed = 0;

        try {
            $outcome = $this->context->within($siteUrl, function () use (&$request, &$reply, &$executed, $left, $code, $secret, $pass, $src): string {
                while (null !== $request) {
                    if ($left() < self::MIN_EXECUTE_MS) {
                        return self::OUTCOME_DONE;
                    }
                    $result = $this->executor->execute($request, $left() - self::EXECUTE_RESERVE_MS);
                    ++$executed;
                    $this->config->reset();
                    if (!$this->config->isRegistered()) {
                        return self::OUTCOME_DISCONNECTED;
                    }
                    $push = $this->client->push($code, $secret, [
                        'rid' => $request['id'],
                        'pass' => $pass,
                        'src' => $src,
                        'status' => $result['status'],
                        'count' => $result['count'],
                        'more' => $result['more'],
                        'cursor' => $result['cursor'],
                    ], $result['body'], $left);
                    if (!$push['ok'] || null === $push['reply']) {
                        return self::OUTCOME_FAILED;
                    }
                    $reply = $push['reply'];
                    $request = $reply['request'];
                }

                return self::OUTCOME_DONE;
            });
        } catch (\Throwable) {
            $outcome = self::OUTCOME_FAILED;
        }

        $now = time();
        if (self::OUTCOME_DISCONNECTED === $outcome) {
            return $outcome;
        }
        if (self::OUTCOME_FAILED === $outcome) {
            $this->schedule->recordFailure($now);

            return $outcome;
        }
        $workLeft = null !== $request || ($executed > 0 && $reply['poll_after_s'] <= self::ACTIVE_POLL_SECONDS);
        $this->schedule->recordSuccess($now, $reply['poll_after_s'], $workLeft);

        return $outcome;
    }

    private static function platformVersion(): string
    {
        $constant = 'Sylius\\Bundle\\CoreBundle\\SyliusCoreBundle::VERSION';
        $version = \defined($constant) ? \constant($constant) : '';

        return \is_string($version) ? substr($version, 0, 64) : '';
    }
}
