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

    public function __construct(public ?Claim $claim, public readonly Policy $policy, public int $until)
    {
        if ($claim === null) {
            throw new \LogicException('A new record must have an owner.');
        }
        $this->attempt = $claim->attempt;
    }
}
