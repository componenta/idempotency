<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Request
{
    public function __construct(public string $scope, public string $key, public string $fingerprint)
    {
        if (strlen($scope) < 1 || strlen($scope) > 255 || strlen($key) < 1 || strlen($key) > 255) {
            throw new \InvalidArgumentException('Scope and key must contain 1 to 255 bytes.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1) {
            throw new \InvalidArgumentException('Fingerprint must be a lowercase SHA-256 digest.');
        }
    }

    public static function fromPayload(string $scope, string $key, #[\SensitiveParameter] string $payload): self
    {
        return new self($scope, $key, hash('sha256', $payload));
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        if (count($data) !== 3 || !is_string($data['scope'] ?? null) || !is_string($data['key'] ?? null)
            || !is_string($data['fingerprint'] ?? null)) {
            throw new \InvalidArgumentException('Invalid serialized request.');
        }
        $this->__construct($data['scope'], $data['key'], $data['fingerprint']);
    }
}
