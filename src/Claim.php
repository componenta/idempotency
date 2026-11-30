<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Claim
{
    public function __construct(public Attempt $attempt, #[\SensitiveParameter] private string $token)
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            throw new \InvalidArgumentException('Invalid ownership token.');
        }
    }

    /** Adapter-facing credential; do not log or expose to request clients. */
    public function token(): string
    {
        return $this->token;
    }

    /** @return array{attempt: Attempt} */
    public function __debugInfo(): array
    {
        return ['attempt' => $this->attempt];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Claims must not be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Claims must not be unserialized.');
    }
}
