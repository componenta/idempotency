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

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 2 || !is_int($data['leaseSeconds'] ?? null) || !is_int($data['retentionSeconds'] ?? null)) {
            throw new \InvalidArgumentException('Invalid serialized policy.');
        }
        $this->__construct($data['leaseSeconds'], $data['retentionSeconds']);
    }
}
