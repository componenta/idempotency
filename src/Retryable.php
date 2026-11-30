<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/** A retained record whose next matching acquisition is allowed. */
final readonly class Retryable
{
    public function __construct(public int $expiresAt) {}
}
