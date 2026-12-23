<?php

namespace Nikba\Nine;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use LogicException;

/** Sliding window shared by all requests for a logical 999.md account. */
final class RequestBudget
{
    public function __construct(private Repository $cache, private string $key, private int $limit, private int $window) {}

    public function acquire(): void
    {
        $this->synchronized(function () {
            $now = Carbon::now()->getTimestampMs();
            $remaining = (int) $this->cache->get($this->key.':pause', 0) - $now;
            if ($remaining > 0) {
                throw new ApiException(429, 'cooldown', '999.md requested a pause', [], (int) ceil($remaining / 1000));
            }

            if ($this->limit <= 0) {
                return;
            }

            $cutoff = $now - 1000 * $this->window;
            $times = array_values(array_filter($this->cache->get($this->key, []), fn ($time) => $time > $cutoff));
            if (count($times) >= $this->limit) {
                $retry = (int) ceil(($times[count($times) - $this->limit] - $cutoff) / 1000);
                throw new ApiException(429, 'local_rate_limit', 'Local 999.md request limit reached', [], $retry);
            }
            $times[] = $now;
            $this->save($this->key, $times, $this->window + 1);
        });
    }

    public function pause(string $header): int
    {
        return $this->synchronized(function () use ($header) {
            $now = Carbon::now()->getTimestampMs();
            $date = strtotime($header);
            $delay = ctype_digit($header) ? (int) $header : ($date === false ? $this->window : (int) ceil($date - $now / 1000));
            $key = $this->key.':pause';
            $until = max((int) $this->cache->get($key, 0), $now + 1000 * max(1, $delay));
            $seconds = (int) ceil(($until - $now) / 1000);
            $this->save($key, $until, $seconds + 1);

            return $seconds;
        });
    }

    private function save(string $key, mixed $value, int $ttl): void
    {
        if (! $this->cache->put($key, $value, $ttl)) {
            throw new LogicException('Cannot persist 999.md rate limit state');
        }
    }

    private function synchronized(\Closure $callback): mixed
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('Use a Laravel cache store supporting atomic locks for 999.md');
        }

        return $store->lock($this->key.':lock', 10)->block(3, $callback);
    }
}
