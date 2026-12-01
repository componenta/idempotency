<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Internal;

use Componenta\Idempotency\{Attempt, Claim, Policy};

/** @internal Owned exclusively by one MemoryStore. */
final class Record
{
    public State $state = State::Active;
    public readonly Attempt $attempt;
    public ?string $payload = null;
    public ?Claim $claim;

    public function __construct(#[\SensitiveParameter] Claim $claim, public readonly Policy $policy, public int $until)
    {
        $this->claim = $claim;
        $this->attempt = $claim->attempt;
    }
}
