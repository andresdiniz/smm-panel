<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Limitador simples por janela fixa, baseado no cache da aplicacao.
 * Nao e atomico (duas requisicoes simultaneas podem passar), o que basta para frear abuso.
 */
final class McpRateLimiter
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function allow(string $bucket, string $subject, int $max, int $seconds): bool
    {
        $key = $this->key($bucket, $subject);
        $state = $this->cache->get($key, static function (ItemInterface $item) use ($seconds): array {
            $item->expiresAfter($seconds);

            return ['n' => 0, 'until' => time() + $seconds];
        });

        if ($state['n'] >= $max) {
            return false;
        }

        ++$state['n'];
        $remaining = max(1, $state['until'] - time());
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($state, $remaining): array {
            $item->expiresAfter($remaining);

            return $state;
        });

        return true;
    }

    public function forget(string $bucket, string $subject): void
    {
        $this->cache->delete($this->key($bucket, $subject));
    }

    private function key(string $bucket, string $subject): string
    {
        return 'mcp_rl_' . hash('sha256', $bucket . '|' . $subject);
    }
}
