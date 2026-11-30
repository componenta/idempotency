<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Attempt
{
    public function __construct(public Request $request, public string $id)
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            throw new \InvalidArgumentException('Invalid attempt identifier.');
        }
    }
}
