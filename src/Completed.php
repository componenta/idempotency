<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Completed
{
    /** $expiresAt is RetentionDeadline::NEVER for indefinite retention. */
    public function __construct(#[\SensitiveParameter] public string $payload, public int $expiresAt) {}
}
