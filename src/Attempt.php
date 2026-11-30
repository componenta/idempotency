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

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 2 || !(($data['request'] ?? null) instanceof Request) || !is_string($data['id'] ?? null)) {
            throw new \InvalidArgumentException('Invalid serialized attempt.');
        }
        $this->__construct($data['request'], $data['id']);
    }
}
