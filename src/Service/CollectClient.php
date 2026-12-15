<?php

declare(strict_types=1);

namespace Fullmetrix\SyliusPlugin\Service;

use Fullmetrix\SyliusPlugin\Security\Signature;

final class CollectClient
{
    public const CONNECT_TIMEOUT_MS = 5000;

    public const CLAIM_TIMEOUT_MS = 15000;

    public const PUSH_TIMEOUT_MS = 30000;

    public const OVERRUN_MS = 10000;

    public const RETRY_DELAY_MS = 2000;

    private const MAX_REPLY_BYTES = 1000000;

    /** @var \Closure(int): void */
    private \Closure $sleeper;

    public function __construct(
        private readonly HttpClient $http,
        private readonly Signature $signature,
        private readonly string $apiBase,
        private readonly string $pluginVersion,
        ?\Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{ok: bool, status: int, reply: ?array<string, mixed>, retryable: bool}
     */
    public function claim(string $code, string $secret, array $body, int $leftMs): array
    {
        $raw = json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '{}';

        return $this->send('claim', $code, $secret, [], $raw, 'application/json', self::timeout(self::CLAIM_TIMEOUT_MS, $leftMs));
    }

    /**
     * @param array{rid: string, pass: string, src: string, status: int, count: int, more: bool, cursor: string} $page
     * @param callable(): int                                                                                     $leftMs
     *
     * @return array{ok: bool, status: int, reply: ?array<string, mixed>, retryable: bool, attempts: int}
     */
    public function push(string $code, string $secret, array $page, string $body, callable $leftMs): array
    {
        $gzip = \function_exists('gzencode') ? gzencode($body, 5) : false;
        $wire = false === $gzip ? $body : $gzip;
        $attempts = 0;
        while (true) {
            ++$attempts;
            $left = max(0, $leftMs());
            $params = [
                'rid' => $page['rid'],
                'pass' => $page['pass'],
                'src' => $page['src'],
                'left_ms' => (string) $left,
                'status' => (string) $page['status'],
                'enc' => false === $gzip ? 'none' : 'gzip',
                'count' => (string) $page['count'],
                'more' => $page['more'] ? '1' : '0',
                'cursor' => $page['cursor'],
            ];
            $result = $this->send('push', $code, $secret, $params, $wire, 'application/octet-stream', self::timeout(self::PUSH_TIMEOUT_MS, $left));
            if ($result['ok'] || !$result['retryable'] || $attempts >= 2 || $leftMs() < self::RETRY_DELAY_MS) {
                return $result + ['attempts' => $attempts];
            }
            ($this->sleeper)(self::RETRY_DELAY_MS);
        }
    }

    public static function timeout(int $cap, int $leftMs): int
    {
        return max(1000, min($cap, $leftMs + self::OVERRUN_MS));
    }

    /**
     * @param array<string, string> $params
     *
     * @return array{ok: bool, status: int, reply: ?array<string, mixed>, retryable: bool}
     */
    private function send(string $kind, string $code, string $secret, array $params, string $body, string $contentType, int $totalMs): array
    {
        $query = http_build_query(['fm_op' => 'collect.' . $kind] + $params, '', '&', \PHP_QUERY_RFC3986);
        $timestamp = $this->signature->nowMs();
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            Signature::HEADER_VERSION . ': 2',
            Signature::HEADER_CODE . ': ' . $code,
            Signature::HEADER_TIMESTAMP . ': ' . $timestamp,
            Signature::HEADER_NONCE . ': ' . $nonce,
            Signature::HEADER_SIGNATURE . ': ' . $this->signature->signRequest($secret, 'POST', $query, $timestamp, $nonce, $body),
            HmacSigner::HEADER_PLUGIN_VERSION . ': ' . $this->pluginVersion,
            'Content-Type: ' . $contentType,
            'Content-Length: ' . \strlen($body),
            'Expect:',
        ];
        $response = $this->http->exchange(rtrim($this->apiBase, '/') . '/collect/' . $kind . '?' . $query, $body, $headers, self::CONNECT_TIMEOUT_MS, $totalMs);
        $status = $response['status'];
        $retryable = 0 === $status || 429 === $status || $status >= 500;
        if (200 !== $status) {
            return ['ok' => false, 'status' => $status, 'reply' => null, 'retryable' => $retryable];
        }
        $verified = \strlen($response['body']) <= self::MAX_REPLY_BYTES && $this->signature->verifyResponse(
            $secret,
            $nonce,
            (string) ($response['headers'][strtolower(Signature::HEADER_TIMESTAMP)] ?? ''),
            (string) ($response['headers'][strtolower(Signature::HEADER_BODY_SIGNATURE)] ?? ''),
            $response['body'],
        );
        $reply = $verified ? self::reply($response['body'], $kind) : null;

        return null === $reply
            ? ['ok' => false, 'status' => $status, 'reply' => null, 'retryable' => true]
            : ['ok' => true, 'status' => $status, 'reply' => $reply, 'retryable' => false];
    }

    /** @return array{v: int, kind: string, accepted: ?bool, request: ?array<string, mixed>, poll_after_s: int}|null */
    public static function reply(string $body, string $kind): ?array
    {
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || 1 !== ($decoded['v'] ?? null) || $kind !== ($decoded['kind'] ?? null)) {
            return null;
        }
        $poll = $decoded['poll_after_s'] ?? null;
        if (!\is_int($poll)) {
            return null;
        }
        $request = $decoded['request'] ?? null;
        if (null !== $request) {
            $request = self::request($request);
            if (null === $request) {
                return null;
            }
        }
        $accepted = $decoded['accepted'] ?? null;

        return [
            'v' => 1,
            'kind' => $kind,
            'accepted' => \is_bool($accepted) ? $accepted : null,
            'request' => $request,
            'poll_after_s' => $poll,
        ];
    }

    /** @return array{id: string, op: string, query: array<string, string>, body: ?string, max_bytes: int, batch: int, budget_ms: int}|null */
    private static function request(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $id = $value['id'] ?? null;
        $op = $value['op'] ?? null;
        $query = $value['query'] ?? [];
        $body = $value['body'] ?? null;
        foreach (['max_bytes', 'batch', 'budget_ms'] as $field) {
            if (!\is_int($value[$field] ?? null) || $value[$field] < 0) {
                return null;
            }
        }
        if (!\is_string($id) || '' === $id || \strlen($id) > 120 || !\is_string($op) || !\is_array($query) || (null !== $body && !\is_string($body))) {
            return null;
        }
        $clean = [];
        foreach ($query as $name => $item) {
            if (!\is_string($name) || !\is_scalar($item)) {
                return null;
            }
            $clean[$name] = (string) $item;
        }

        return [
            'id' => $id,
            'op' => $op,
            'query' => $clean,
            'body' => $body,
            'max_bytes' => $value['max_bytes'],
            'batch' => $value['batch'],
            'budget_ms' => $value['budget_ms'],
        ];
    }
}
