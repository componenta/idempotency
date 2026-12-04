<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

use Componenta\Idempotency\Internal\{Record, State};
use Psr\Clock\ClockInterface;

final class MemoryStore implements StoreInterface, RecoveryStoreInterface, PrunableStoreInterface, UnknownAttemptProviderInterface
{
    /** @var array<string, Record> */
    private array $records = [];
    private ?int $lastTime = null;
    private bool $transitionActive = false;
    // Null means that an interrupted mutation invalidated the byte counter.
    private ?int $storedPayloadBytes = 0;
    /** @var list<string>|null */
    private ?array $orderedKeys = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $capacity = 10000,
        private readonly int $maxStoredPayloadBytes = 67108864,
    ) {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('Capacity must be positive.');
        }
        if ($maxStoredPayloadBytes < 0) {
            throw new \InvalidArgumentException('Payload byte capacity must be non-negative.');
        }
    }

    #[\Override]
    public function acquire(Request $request, Policy $policy): Claim|InProgress|Unknown|Completed|Conflict
    {
        try {
            return $this->transition(function (int $now) use ($request, $policy): Claim|InProgress|Unknown|Completed|Conflict {
                $key = self::key($request);
                $record = $this->recordAt($key, $now);
                if ($record !== null) {
                    $status = self::status($record, $request);
                    if (!$status instanceof Retryable) {
                        return $status;
                    }
                }
                if ($record === null && count($this->records) >= $this->capacity) {
                    throw new StoreException('Memory store capacity reached; prune expired records.');
                }
                $until = self::deadline($now, $policy->leaseSeconds);
                // Reject policies that cannot settle even at the acquisition time.
                self::deadline($now, $policy->retentionSeconds);
                try {
                    $claim = new Claim(new Attempt($request, bin2hex(random_bytes(16))), bin2hex(random_bytes(32)));
                } catch (\Random\RandomException $e) {
                    throw new StoreException('Cannot generate ownership credentials.', 0, $e);
                }
                $replacement = new Record($claim, $policy, $until);
                if ($record === null) {
                    $this->orderedKeys = null;
                }
                $this->records[$key] = $replacement;
                return $claim;
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function inspect(Request $request): InProgress|Unknown|Completed|Conflict|Retryable|null
    {
        try {
            return $this->transition(function (int $now) use ($request): InProgress|Unknown|Completed|Conflict|Retryable|null {
                $record = $this->recordAt(self::key($request), $now);
                return $record === null ? null : self::status($record, $request);
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function findUnknown(int $limit = 100, ?Request $after = null): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Discovery limit must be positive.');
        }
        try {
            return $this->transition(function (int $now) use ($limit, $after): array {
                $keys = $this->orderedKeys();
                $attempts = [];
                $count = count($keys);
                for ($i = $this->firstAfter($keys, $after); $i < $count; ++$i) {
                    $record = $this->records[$keys[$i]];
                    if ($record->state === State::Unknown
                        || ($record->state === State::Active && $record->until <= $now)) {
                        $attempts[] = $record->attempt;
                        if (count($attempts) === $limit) {
                            break;
                        }
                    }
                }
                return $attempts;
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function complete(#[\SensitiveParameter] Claim $claim, #[\SensitiveParameter] string $payload): bool
    {
        try {
            return $this->transition(function (int $now) use ($claim, $payload): bool {
                $record = $this->owned($claim, $now);
                return $record !== null && $this->settle($record, State::Completed, $now, $payload);
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function renew(#[\SensitiveParameter] Claim $claim): bool
    {
        try {
            return $this->transition(function (int $now) use ($claim): bool {
                $record = $this->owned($claim, $now);
                if ($record === null || $record->state !== State::Active) {
                    return false;
                }
                $record->until = max($record->until, self::deadline($now, $record->policy->leaseSeconds));
                return true;
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function markUnknown(#[\SensitiveParameter] Claim $claim): bool
    {
        try {
            return $this->transition(function (int $now) use ($claim): bool {
                $record = $this->owned($claim, $now);
                if ($record === null) {
                    return false;
                }
                $record->state = State::Unknown;
                return true;
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function abandon(#[\SensitiveParameter] Claim $claim): bool
    {
        try {
            return $this->transition(function (int $now) use ($claim): bool {
                $record = $this->owned($claim, $now);
                return $record !== null && $this->settle($record, State::Retryable, $now);
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function resolveCompleted(Attempt $attempt, #[\SensitiveParameter] string $payload): bool
    {
        try {
            return $this->transition(function (int $now) use ($attempt, $payload): bool {
                $record = $this->matching($attempt, $now);
                return $record !== null && $record->state === State::Unknown
                    && $this->settle($record, State::Completed, $now, $payload);
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function resolveRetryable(Attempt $attempt): bool
    {
        try {
            return $this->transition(function (int $now) use ($attempt): bool {
                $record = $this->matching($attempt, $now);
                return $record !== null && $record->state === State::Unknown
                    && $this->settle($record, State::Retryable, $now);
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    #[\Override]
    public function pruneExpired(int $limit = 100): int
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Cleanup limit must be positive.');
        }
        try {
            return $this->transition(function (int $now) use ($limit): int {
                $removed = 0;
                foreach ($this->records as $key => $record) {
                    if (RetentionDeadline::isExpired($record->until, $now) && ($record->state === State::Completed || $record->state === State::Retryable)) {
                        $this->remove($key, $record);
                        if (++$removed === $limit) {
                            break;
                        }
                    }
                }
                return $removed;
            });
        } catch (\Throwable $failure) {
            throw self::transitionFailure($failure);
        }
    }

    private function __clone() {}

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Memory stores must not be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Memory stores must not be unserialized.');
    }

    /** @return array{size: int, capacity: int} */
    public function __debugInfo(): array
    {
        return ['size' => count($this->records), 'capacity' => $this->capacity];
    }

    private static function key(Request $request): string
    {
        return strlen($request->scope) . ':' . $request->scope . $request->key;
    }

    /** @return list<string> */
    private function orderedKeys(): array
    {
        if ($this->orderedKeys === null) {
            $keys = array_keys($this->records);
            usort($keys, fn (string $left, string $right): int => self::compareIdentity(
                $this->records[$left]->attempt->request,
                $this->records[$right]->attempt->request,
            ));
            $this->orderedKeys = $keys;
        }
        return $this->orderedKeys;
    }

    /** @param list<string> $keys */
    private function firstAfter(array $keys, ?Request $after): int
    {
        if ($after === null) {
            return 0;
        }
        $low = 0;
        $high = count($keys);
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            if (self::compareIdentity($this->records[$keys[$middle]]->attempt->request, $after) <= 0) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        return $low;
    }

    private static function compareIdentity(Request $left, Request $right): int
    {
        return strcmp($left->scope, $right->scope) ?: strcmp($left->key, $right->key);
    }

    /**
     * @template T
     * @param \Closure(int): T $operation
     * @return T
     */
    private function transition(#[\SensitiveParameter] \Closure $operation): mixed
    {
        // PHP may invoke cyclic garbage destructors during otherwise pure
        // allocations or reference-count changes. Reject reentry before
        // sampling time, and recheck after the potentially suspending clock.
        $this->assertIdle();
        try {
            $sample = $this->clock->now()->getTimestamp();
        } catch (\Throwable $e) {
            throw new StoreException('Cannot read store time.', 0, $e);
        }
        if ($this->transitionActive) {
            throw new StoreException('Reentrant memory store transition is not supported.');
        }
        $this->transitionActive = true;
        try {
            $now = $this->lastTime = max($sample, $this->lastTime ?? $sample);
            return $operation($now);
        } finally {
            $this->transitionActive = false;
        }
    }

    private static function transitionFailure(#[\SensitiveParameter] \Throwable $failure): StoreException
    {
        // Catch failures even during closure allocation, before transition()
        // is entered. An exception after publication is not proof of rollback.
        return $failure instanceof StoreException ? $failure
            : new StoreException('Memory store transition failed; inspect authoritative state.', 0, $failure);
    }

    private function assertIdle(): void
    {
        if ($this->transitionActive) {
            throw new StoreException('Reentrant memory store transition is not supported.');
        }
    }

    private static function deadline(int $now, int $seconds): int
    {
        if ($now > PHP_INT_MAX - $seconds) {
            throw new StoreException('Timestamp overflow.');
        }
        return $now + $seconds;
    }

    private function recordAt(string $key, int $now): ?Record
    {
        $record = $this->records[$key] ?? null;
        if ($record === null || $now < $record->until) {
            return $record;
        }
        if ($record->state === State::Active) {
            $record->state = State::Unknown;
        } elseif (($record->state === State::Completed || $record->state === State::Retryable)
            && RetentionDeadline::isExpired($record->until, $now)) {
            $this->remove($key, $record);
            return null;
        }
        return $record;
    }

    private function remove(string $key, #[\SensitiveParameter] Record $record): void
    {
        $remaining = $this->payloadBytes() - strlen($record->payload ?? '');
        // Invalidate derived state before a potentially interruptible map write.
        $this->orderedKeys = null;
        $this->storedPayloadBytes = null;
        unset($this->records[$key]);
        $this->storedPayloadBytes = $remaining;
    }

    private function payloadBytes(): int
    {
        if ($this->storedPayloadBytes !== null) {
            return $this->storedPayloadBytes;
        }
        $bytes = 0;
        foreach ($this->records as $record) {
            $bytes += strlen($record->payload ?? '');
        }
        return $this->storedPayloadBytes = $bytes;
    }

    private static function status(#[\SensitiveParameter] Record $record, Request $request): InProgress|Unknown|Completed|Conflict|Retryable
    {
        if (!hash_equals($record->attempt->request->fingerprint, $request->fingerprint)) {
            return Conflict::FingerprintMismatch;
        }
        return match ($record->state) {
            State::Active => new InProgress($record->until),
            State::Unknown => new Unknown($record->attempt),
            State::Completed => new Completed($record->payload ?? throw new \LogicException('Missing result.'), $record->until),
            State::Retryable => new Retryable($record->until),
        };
    }

    private function matching(Attempt $attempt, int $now): ?Record
    {
        $record = $this->recordAt(self::key($attempt->request), $now);
        if ($record === null || $record->attempt->id !== $attempt->id
            || !hash_equals($record->attempt->request->fingerprint, $attempt->request->fingerprint)) {
            return null;
        }
        return $record;
    }

    private function owned(#[\SensitiveParameter] Claim $claim, int $now): ?Record
    {
        $record = $this->matching($claim->attempt, $now);
        if ($record === null || $record->claim === null || !hash_equals($record->claim->token(), $claim->token())) {
            return null;
        }
        return $record;
    }

    private function settle(#[\SensitiveParameter] Record $record, State $state, int $now, #[\SensitiveParameter] ?string $payload = null): bool
    {
        $until = RetentionDeadline::calculate($now, $record->policy->retentionSeconds);
        $bytes = strlen($payload ?? '');
        $current = $this->payloadBytes();
        if ($bytes > $this->maxStoredPayloadBytes - $current) {
            throw new StoreException('Memory store payload byte capacity reached; prune expired records.');
        }
        // Build a complete replacement before publishing it. A destructor
        // exception can interrupt object assignments even with reentry fenced.
        $replacement = clone $record;
        $replacement->state = $state;
        $replacement->until = $until;
        $replacement->claim = null;
        $replacement->payload = $payload;
        $key = self::key($record->attempt->request);
        $this->storedPayloadBytes = null;
        $this->records[$key] = $replacement;
        $this->storedPayloadBytes = $current + $bytes;
        return true;
    }
}
