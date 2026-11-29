<?php

declare(strict_types=1);

namespace Nex\Resilience;

use InvalidArgumentException;
use Throwable;

/**
 * Bounded retries with exponential backoff and random jitter.
 *
 * Prevents thundering herds by adding randomized jitter to retry intervals.
 */
final class Retry
{
    /**
     * Execute an action with bounded retries, exponential backoff, and jitter.
     *
     * @template T
     * @param callable():T $action The callable to execute
     * @param int $maxAttempts Maximum number of attempts (default: 3)
     * @param int $initialDelayMs Initial sleep delay in milliseconds (default: 50ms)
     * @param float $multiplier Multiplier for exponential backoff (default: 2.0)
     * @param float $jitterFactor Random jitter percentage (0.0 - 1.0, default: 0.2)
     * @param ?callable(Throwable):bool $when Optional predicate returning true if error should be retried
     * @param int $maxDelayMs Maximum delay cap in milliseconds (default: 30000ms)
     * @return T
     * @throws Throwable The last encountered exception if all attempts fail
     */
    public static function run(
        callable $action,
        int $maxAttempts = 3,
        int $initialDelayMs = 50,
        float $multiplier = 2.0,
        float $jitterFactor = 0.2,
        ?callable $when = null,
        int $maxDelayMs = 30000,
    ): mixed {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Retry maxAttempts must be at least 1.');
        }
        if ($initialDelayMs < 0 || $maxDelayMs < 0) {
            throw new InvalidArgumentException('Retry delays cannot be negative.');
        }
        if ($multiplier < 1.0) {
            throw new InvalidArgumentException('Retry multiplier must be >= 1.0.');
        }
        if ($jitterFactor < 0.0 || $jitterFactor > 1.0) {
            throw new InvalidArgumentException('Retry jitterFactor must be between 0.0 and 1.0.');
        }

        $attempt = 1;
        $delayMs = min($initialDelayMs, $maxDelayMs);

        while (true) {
            try {
                return $action();
            } catch (Throwable $e) {
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }

                if ($when !== null && !$when($e)) {
                    throw $e;
                }

                // Add random jitter: delay +/- (jitterFactor * delay)
                $jitterRange = (int) ($delayMs * $jitterFactor);
                $actualDelayMs = $jitterRange > 0
                    ? $delayMs + random_int(-$jitterRange, $jitterRange)
                    : $delayMs;
                $actualDelayMs = min($maxDelayMs, max(0, $actualDelayMs));

                if ($actualDelayMs > 0) {
                    usleep($actualDelayMs * 1000);
                }

                $nextDelay = (int) round($delayMs * $multiplier);
                $delayMs = min($maxDelayMs, max(0, $nextDelay));
                $attempt++;
            }
        }
    }
}
