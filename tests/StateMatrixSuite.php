<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Attempt, Claim, Completed, Conflict, InProgress, MemoryStore, Policy, Request, Retryable, Unknown};

/** A table-driven oracle of public outcomes, independent of internal records. */
final class StateMatrixSuite
{
    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        // Expectations are the normative state table, not derived from the implementation.
        // Each row: retained state, time, fresh acquisition allowed, owner mutations allowed,
        // privileged recovery allowed, renewal allowed, removable by prune.
        $states = [
            'absent' => ['absent', 130, true, false, false, false, 0],
            'active' => ['active', 105, false, true, false, true, 0],
            'expired active' => ['unknown', 110, false, true, true, false, 0],
            'explicit unknown' => ['unknown', 105, false, true, true, false, 0],
            'completed' => ['completed', 105, false, false, false, false, 0],
            'retryable' => ['retryable', 105, true, false, false, false, 0],
            'expired completed' => ['absent', 130, true, false, false, false, 1],
            'expired retryable' => ['absent', 130, true, false, false, false, 1],
        ];
        $operations = [
            'inspect', 'acquire', 'conflicting acquire', 'renew', 'complete',
            'mark unknown', 'abandon', 'recover completed', 'recover retryable', 'prune',
            'wrong owner and attempt', 'discovery',
        ];
        foreach ($states as $state => $expected) {
            foreach ($operations as $operation) {
                yield "matrix: $state / $operation" => static function () use ($state, $expected, $operation): void {
                    self::verify($state, $expected, $operation);
                };
            }
        }
    }

    /** @param array{string, int, bool, bool, bool, bool, int} $expected */
    private static function verify(string $state, array $expected, string $operation): void
    {
        [$retained, $time, $fresh, $ownerMaySettle, $mayRecover, $mayRenew, $prunable] = $expected;
        $clock = new TestClock();
        $store = new MemoryStore($clock);
        $request = Request::fromPayload('scope', 'key', 'first');
        $other = Request::fromPayload('scope', 'key', 'changed');
        $claim = $store->acquire($request, new Policy(10, 30));
        ContractSuite::same(Claim::class, get_class($claim));
        // All setup uses public operations. In particular expired-active is not inspected
        // first, so the tested operation must handle the expiry itself.
        match ($state) {
            'absent', 'completed', 'expired completed' => ContractSuite::same(true, $store->complete($claim, 'initial')),
            'retryable', 'expired retryable' => ContractSuite::same(true, $store->abandon($claim)),
            'explicit unknown' => ContractSuite::same(true, $store->markUnknown($claim)),
            default => null,
        };
        $clock->time = $time;
        if ($state === 'absent') {
            ContractSuite::same(null, $store->inspect($request));
        }
        $before = match ($retained) {
            'absent' => ['absent'],
            'active' => ['active', 110],
            'unknown' => ['unknown', $claim->attempt->id],
            'completed' => ['completed', 'initial', 130],
            'retryable' => ['retryable', 130],
        };
        $after = $before;
        switch ($operation) {
            case 'inspect':
                ContractSuite::same($before, self::describe($store->inspect($request)));
                ContractSuite::same($retained === 'absent' ? null : Conflict::FingerprintMismatch, $store->inspect($other));
                break;
            case 'acquire':
            case 'conflicting acquire':
                $target = $operation === 'acquire' ? $request : $other;
                $canAcquire = $operation === 'acquire' ? $fresh : $retained === 'absent';
                $result = $store->acquire($target, new Policy(20, 40));
                if ($canAcquire) {
                    ContractSuite::same(Claim::class, get_class($result));
                    ContractSuite::same(false, $result->attempt->id === $claim->attempt->id);
                    ContractSuite::same($target->fingerprint, $result->attempt->request->fingerprint);
                    ContractSuite::same(false, $store->complete($claim, 'stale'));
                    ContractSuite::same(['active', $time + 20], self::describe($store->inspect($target)));
                    $after = $operation === 'acquire' ? ['active', $time + 20] : ['conflict'];
                } else {
                    ContractSuite::same($operation === 'acquire' ? $before : ['conflict'], self::describe($result));
                }
                break;
            case 'renew':
                ContractSuite::same($mayRenew, $store->renew($claim));
                if ($mayRenew) { $after = ['active', 115]; }
                break;
            case 'complete':
                ContractSuite::same($ownerMaySettle, $store->complete($claim, 'final'));
                if ($ownerMaySettle) { $after = ['completed', 'final', $time + 30]; }
                break;
            case 'mark unknown':
                ContractSuite::same($ownerMaySettle, $store->markUnknown($claim));
                if ($ownerMaySettle) { $after = ['unknown', $claim->attempt->id]; }
                break;
            case 'abandon':
                ContractSuite::same($ownerMaySettle, $store->abandon($claim));
                if ($ownerMaySettle) { $after = ['retryable', $time + 30]; }
                break;
            case 'recover completed':
                ContractSuite::same($mayRecover, $store->resolveCompleted($claim->attempt, 'recovered'));
                if ($mayRecover) { $after = ['completed', 'recovered', $time + 30]; }
                break;
            case 'recover retryable':
                ContractSuite::same($mayRecover, $store->resolveRetryable($claim->attempt));
                if ($mayRecover) { $after = ['retryable', $time + 30]; }
                break;
            case 'prune':
                ContractSuite::same($prunable, $store->pruneExpired());
                break;
            case 'wrong owner and attempt':
                $token = str_repeat($claim->token()[0] === 'a' ? 'b' : 'a', 64);
                $attemptId = str_repeat($claim->attempt->id[0] === 'a' ? 'b' : 'a', 32);
                $forged = new Claim($claim->attempt, $token);
                $wrongAttempt = new Attempt($request, $attemptId);
                $wrongInput = new Attempt($other, $claim->attempt->id);
                foreach ([$forged, new Claim($wrongAttempt, $claim->token()), new Claim($wrongInput, $claim->token())] as $wrong) {
                    ContractSuite::same(false, $store->renew($wrong));
                    ContractSuite::same(false, $store->markUnknown($wrong));
                    ContractSuite::same(false, $store->complete($wrong, 'wrong'));
                    ContractSuite::same(false, $store->abandon($wrong));
                }
                foreach ([$wrongAttempt, $wrongInput] as $wrong) {
                    ContractSuite::same(false, $store->resolveCompleted($wrong, 'wrong'));
                    ContractSuite::same(false, $store->resolveRetryable($wrong));
                }
                break;
            case 'discovery':
                $ids = array_map(static fn (Attempt $attempt): string => $attempt->id, $store->findUnknown());
                ContractSuite::same($retained === 'unknown' ? [$claim->attempt->id] : [], $ids);
                break;
        }
        ContractSuite::same($after, self::describe($store->inspect($request)));
    }

    /** @return list<int|string> */
    private static function describe(InProgress|Unknown|Completed|Conflict|Retryable|null $result): array
    {
        return match (true) {
            $result instanceof InProgress => ['active', $result->leaseUntil],
            $result instanceof Unknown => ['unknown', $result->attempt->id],
            $result instanceof Completed => ['completed', $result->payload, $result->expiresAt],
            $result instanceof Retryable => ['retryable', $result->expiresAt],
            $result instanceof Conflict => ['conflict'],
            $result === null => ['absent'],
        };
    }
}
