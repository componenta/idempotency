<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/** Shared terminal-deadline semantics for storage adapters. Never use for leases. */
final class RetentionDeadline
{
    /** No automatic expiration. Reserved in the terminal timestamp domain. */
    public const int NEVER = PHP_INT_MAX;

    public static function calculate(int $now, int $seconds): int
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Retention must be positive.');
        }
        // If a valid claim's retention cannot be represented at settlement,
        // preserve the definitive outcome forever rather than strand the claim
        // or silently shorten protection. Exact MAX is the same reserved value.
        return $now > PHP_INT_MAX - $seconds ? self::NEVER : $now + $seconds;
    }

    public static function isExpired(int $deadline, int $now): bool
    {
        return $deadline !== self::NEVER && $now >= $deadline;
    }
}
