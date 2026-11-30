<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Unknown
{
    public function __construct(public Attempt $attempt) {}
}
