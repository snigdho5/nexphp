<?php

declare(strict_types=1);

namespace Nex\Security;

/**
 * In-memory sliding-window rate limiter.
 *
 * Tracks request timestamps per key and prunes old hits outside the decay window.
 */
final class RateLimiter
{
    /**
     * @var array<string, list<int>> [key => list of timestamp integers]
     */
    private array $hits = [];

    public function __construct(
        private readonly int $maxKeys = 10000,
    ) {}

    /**
     * Increment the counter for a given key for a decay duration.
     * Returns the new total hit count within the decay window.
     */
    public function hit(string $key, int $decaySeconds = 60): int
    {
        $now = time();
        $this->prune($key, $now - $decaySeconds);

        if (!isset($this->hits[$key]) && count($this->hits) >= $this->maxKeys) {
            $this->evict($now - $decaySeconds);
        }

        $this->hits[$key][] = $now;

        return count($this->hits[$key]);
    }

    /**
     * Determine if the key has exceeded max attempts within decay window.
     */
    public function tooManyAttempts(string $key, int $maxAttempts, int $decaySeconds = 60): bool
    {
        $now = time();
        $this->prune($key, $now - $decaySeconds);

        return ($this->attempts($key, $decaySeconds)) >= $maxAttempts;
    }

    /**
     * Get the number of attempts for a given key.
     */
    public function attempts(string $key, int $decaySeconds = 60): int
    {
        $this->prune($key, time() - $decaySeconds);
        return count($this->hits[$key] ?? []);
    }

    /**
     * Get the remaining attempts for a given key.
     */
    public function remaining(string $key, int $maxAttempts, int $decaySeconds = 60): int
    {
        return max(0, $maxAttempts - $this->attempts($key, $decaySeconds));
    }

    /**
     * Seconds until the earliest hit expires.
     */
    public function availableIn(string $key, int $decaySeconds = 60): int
    {
        $this->prune($key, time() - $decaySeconds);
        if (empty($this->hits[$key])) {
            return 0;
        }

        $oldest = min($this->hits[$key]);
        $expiresAt = $oldest + $decaySeconds;

        return max(0, $expiresAt - time());
    }

    /**
     * Reset the attempts for a given key.
     */
    public function reset(string $key): void
    {
        unset($this->hits[$key]);
    }

    /**
     * Clear all recorded rate limits.
     */
    public function clear(): void
    {
        $this->hits = [];
    }

    private function evict(int $threshold): void
    {
        foreach (array_keys($this->hits) as $k) {
            $this->prune($k, $threshold);
        }

        // If still at/over capacity, drop oldest entries (FIFO)
        while (count($this->hits) >= $this->maxKeys && !empty($this->hits)) {
            $firstKey = array_key_first($this->hits);
            if ($firstKey !== null) {
                unset($this->hits[$firstKey]);
            }
        }
    }

    private function prune(string $key, int $threshold): void
    {
        if (!isset($this->hits[$key])) {
            return;
        }

        $this->hits[$key] = array_values(array_filter(
            $this->hits[$key],
            fn (int $ts) => $ts > $threshold,
        ));

        if (empty($this->hits[$key])) {
            unset($this->hits[$key]);
        }
    }
}
