<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class InProgress
{
    public function __construct(public int $leaseUntil) {}
}
