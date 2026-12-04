<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/** A retained record whose next matching acquisition is allowed. */
final readonly class Retryable
{
    /** $expiresAt is RetentionDeadline::NEVER for indefinite retention. */
    public function __construct(public int $expiresAt) {}
}
