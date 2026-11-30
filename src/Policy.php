<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Policy
{
    public function __construct(public int $leaseSeconds, public int $retentionSeconds)
    {
        if ($leaseSeconds < 1 || $retentionSeconds < 1) {
            throw new \InvalidArgumentException('Lease and retention must be positive seconds.');
        }
    }
}
