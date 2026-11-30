<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Attempt, Claim, Completed, Conflict, ExecutionBlockedException, Executor, InProgress, MemoryStore, Policy, Request, StoreException, StoreInterface, UncertainExecutionException, Unknown};
use RuntimeException;

final class ContractSuite
{
    public static function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('Expected ' . var_export($expected, true) . '; got ' . var_export($actual, true));
        }
    }

    /** @param class-string<\Throwable> $type */
    public static function throws(string $type, callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            if ($e instanceof $type) {
                return $e;
            }
            throw $e;
        }
        throw new RuntimeException('Expected ' . $type);
    }

    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        yield 'claim, contention and replay' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $request = Request::fromPayload('orders', 'key', 'input');
            $policy = new Policy(10, 30);
            $claim = $store->acquire($request, $policy);
            self::same(Claim::class, get_class($claim));
            self::same(InProgress::class, get_class($store->acquire($request, $policy)));
            self::same(true, $store->complete($claim, "\0result\xff"));
            $replay = $store->acquire($request, $policy);
            self::same(Completed::class, get_class($replay));
            self::same("\0result\xff", $replay->payload);
        };
        yield 'expiry never authorizes a second execution, and late completion is allowed' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $r = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $claim = $store->acquire($r, $p);
            $clock->time = 109;
            self::same(InProgress::class, get_class($store->acquire($r, $p)));
            $clock->time = 110;
            $unknown = $store->acquire($r, $p);
            self::same(Unknown::class, get_class($unknown));
            self::same($claim->attempt->id, $unknown->attempt->id);
            $clock->time = 100000;
            self::same(0, $store->pruneExpired());
            self::same(Unknown::class, get_class($store->acquire($r, $p)));
            $clock->time = 100;
            self::same(Unknown::class, get_class($store->acquire($r, $p)));
            self::same(false, $store->renew($claim));
            self::same(true, $store->complete($claim, 'late'));
            self::same('late', $store->acquire($r, $p)->payload);
        };
        yield 'renewal uses the original policy and exact expiry boundary' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $r = Request::fromPayload('s', 'k', 'a');
            $claim = $store->acquire($r, new Policy(10, 30));
            $clock->time = 108;
            self::same(true, $store->renew($claim));
            self::same(118, $store->acquire($r, new Policy(99, 99))->leaseUntil);
            $clock->time = 117;
            self::same(InProgress::class, get_class($store->acquire($r, new Policy(10, 30))));
            $clock->time = 118;
            self::same(false, $store->renew($claim));
            self::same(Unknown::class, get_class($store->acquire($r, new Policy(10, 30))));
        };
        yield 'recovery requires uncertainty and invalidates the old owner' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $r = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $old = $store->acquire($r, $p);
            self::same(false, $store->resolveRetryable($old->attempt));
            self::same(true, $store->markUnknown($old));
            self::same(Unknown::class, get_class($store->acquire($r, $p)));
            self::same(true, $store->resolveRetryable($old->attempt));
            $new = $store->acquire($r, $p);
            self::same(Claim::class, get_class($new));
            self::same(false, $old->attempt->id === $new->attempt->id);
            self::same(false, $store->complete($old, 'stale'));
            self::same(false, $store->abandon($old));
            self::same(false, $store->markUnknown($old));
            self::same(false, $store->renew($old));
            self::same(false, $store->resolveCompleted($old->attempt, 'stale'));
            self::same(true, $store->complete($new, 'fresh'));
            self::same('fresh', $store->acquire($r, $p)->payload);
        };
        yield 'reconciliation records a known result without rerunning' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $r = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $claim = $store->acquire($r, $p);
            $clock->time = 110;
            $unknown = $store->acquire($r, $p);
            self::same(true, $store->resolveCompleted($unknown->attempt, 'provider-result'));
            self::same(false, $store->resolveRetryable($unknown->attempt));
            self::same(false, $store->complete($claim, 'overwrite'));
            $result = $store->acquire($r, $p);
            self::same('provider-result', $result->payload);
            self::same(140, $result->expiresAt);
        };
        yield 'fingerprint mismatch blocks every retained state' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $r = Request::fromPayload('s', 'k', 'a');
            $other = Request::fromPayload('s', 'k', 'b');
            $p = new Policy(10, 30);
            $claim = $store->acquire($r, $p);
            self::same(Conflict::FingerprintMismatch, $store->acquire($other, $p));
            self::same(true, $store->markUnknown($claim));
            self::same(Conflict::FingerprintMismatch, $store->acquire($other, $p));
            self::same(true, $store->abandon($claim));
            self::same(Conflict::FingerprintMismatch, $store->acquire($other, $p));
            $claim = $store->acquire($r, $p);
            self::same(true, $store->complete($claim, ''));
            self::same(Conflict::FingerprintMismatch, $store->acquire($other, $p));
            self::same('', $store->acquire($r, $p)->payload);
        };
        yield 'retention begins at settlement and permits reuse at its boundary' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $r = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $claim = $store->acquire($r, $p);
            $clock->time = 107;
            self::same(true, $store->complete($claim, 'done'));
            $clock->time = 136;
            self::same(137, $store->acquire($r, new Policy(1, 1))->expiresAt);
            $clock->time = 137;
            $new = $store->acquire(Request::fromPayload('s', 'k', 'b'), $p);
            self::same(Claim::class, get_class($new));
            self::same(false, $store->complete($claim, 'stale'));
        };
        yield 'scope and key boundaries and binary identity never alias' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            foreach ([['a', 'bc'], ['ab', 'c'], ['a', 'BC'], ['a', "bc\0"], ['a ', 'bc'], ['a', 'bc ']] as [$scope, $key]) {
                self::same(Claim::class, get_class($store->acquire(Request::fromPayload($scope, $key, 'a'), $p)));
            }
        };
        yield 'forged credentials and altered fingerprint cannot settle a record' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $r = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $claim = $store->acquire($r, $p);
            $forged = new Claim($claim->attempt, str_repeat($claim->token()[0] === 'a' ? 'b' : 'a', 64));
            self::same(false, $store->complete($forged, 'bad'));
            self::same(false, $store->renew($forged));
            self::same(false, $store->abandon($forged));
            self::same(false, $store->markUnknown($forged));
            $other = new Attempt(Request::fromPayload('s', 'k', 'b'), $claim->attempt->id);
            self::same(false, $store->complete(new Claim($other, $claim->token()), 'bad'));
            self::same(true, $store->complete($claim, 'good'));
        };
        yield 'bounded cleanup never evicts unknown or active records' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock, 3);
            $p = new Policy(10, 30);
            $a = $store->acquire(Request::fromPayload('s', 'a', 'x'), $p);
            $b = $store->acquire(Request::fromPayload('s', 'b', 'x'), $p);
            $c = $store->acquire(Request::fromPayload('s', 'c', 'x'), $p);
            self::same(true, $store->complete($a, 'a'));
            self::same(true, $store->abandon($b));
            self::throws(StoreException::class, fn () => $store->acquire(Request::fromPayload('s', 'd', 'x'), $p));
            $clock->time = 130;
            self::same(1, $store->pruneExpired(1));
            self::same(1, $store->pruneExpired(1));
            self::same(0, $store->pruneExpired(1));
            self::same(Unknown::class, get_class($store->acquire($c->attempt->request, $p)));
            self::same(Claim::class, get_class($store->acquire(Request::fromPayload('s', 'd', 'x'), $p)));
        };
        yield 'invalid inputs and timestamp overflow fail closed' => static function (): void {
            self::throws(\InvalidArgumentException::class, fn () => new Policy(0, 30));
            self::throws(\InvalidArgumentException::class, fn () => new Policy(10, -1));
            self::throws(\InvalidArgumentException::class, fn () => Request::fromPayload('', 'k', 'a'));
            self::throws(\InvalidArgumentException::class, fn () => Request::fromPayload('s', str_repeat('k', 256), 'a'));
            self::throws(\InvalidArgumentException::class, fn () => new Request('s', 'k', 'invalid'));
            $clock = new TestClock();
            $clock->time = PHP_INT_MAX - 10;
            $store = new MemoryStore($clock);
            $r = Request::fromPayload('s', 'k', 'a');
            self::throws(StoreException::class, fn () => $store->acquire($r, new Policy(11, 1)));
            $claim = $store->acquire($r, new Policy(1, 11));
            self::same(Claim::class, get_class($claim));
            self::throws(StoreException::class, fn () => $store->complete($claim, 'result'));
            self::same(InProgress::class, get_class($store->acquire($r, new Policy(1, 1))));
        };
        yield 'executor runs once and replays a binary result' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $calls = 0;
            $callback = static function () use (&$calls): string {
                ++$calls;
                return "\0\xff";
            };
            self::same("\0\xff", $executor->execute($r, $callback));
            self::same("\0\xff", $executor->execute($r, $callback));
            self::same(1, $calls);
            self::throws(ExecutionBlockedException::class, fn () => $executor->execute(Request::fromPayload('s', 'k', 'b'), $callback));
            self::same(1, $calls);
        };
        yield 'reentrant execution is rejected without disturbing the owner' => static function (): void {
            $executor = new Executor(new MemoryStore(new TestClock()), new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $result = $executor->execute($r, static function () use ($executor, $r): string {
                $error = self::throws(ExecutionBlockedException::class, fn () => $executor->execute($r, static fn () => throw new RuntimeException('Executed twice')));
                self::same(InProgress::class, get_class($error->reason));
                return 'done';
            });
            self::same('done', $result);
        };
        yield 'handler exceptions and invalid return values are not automatically retryable' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $executor = new Executor($store, $p);
            $r = Request::fromPayload('s', 'k', 'a');
            $cause = new RuntimeException('external side effect may have happened');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => throw $cause));
            self::same($cause, $error->getPrevious());
            self::same(null, $error->recordingFailure);
            $blocked = self::throws(ExecutionBlockedException::class, fn () => $executor->execute($r, static fn () => throw new RuntimeException('Executed twice')));
            self::same(Unknown::class, get_class($blocked->reason));
            $bad = Request::fromPayload('s', 'bad', 'a');
            self::throws(UncertainExecutionException::class, fn () => $executor->execute($bad, static fn () => 123));
            self::same(Unknown::class, get_class($store->acquire($bad, $p)));
        };
        yield 'lost completion response does not trigger a second execution' => static function (): void {
            $inner = new MemoryStore(new TestClock());
            $store = new FaultStore($inner);
            $store->failAfterCompletion = true;
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => 'persisted'));
            self::same('persisted', $executor->execute($r, static fn () => throw new RuntimeException('Executed twice')));
        };
        yield 'acquisition failure is fail closed and uncertainty preserves both failures' => static function (): void {
            $clock = new TestClock();
            $inner = new MemoryStore($clock);
            $store = new FaultStore($inner);
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $store->failAcquire = true;
            self::throws(StoreException::class, fn () => $executor->execute($r, static fn () => throw new RuntimeException('Must not execute')));
            $store->failAcquire = false;
            $store->failMarkUnknown = true;
            $cause = new RuntimeException('handler failed');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => throw $cause));
            self::same($cause, $error->getPrevious());
            self::same(StoreException::class, get_class($error->recordingFailure));
            $clock->time = 110;
            self::same(Unknown::class, get_class($inner->acquire($r, new Policy(10, 30))));
        };
        yield 'completion rejected before write stays protected after lease expiry' => static function (): void {
            $clock = new TestClock();
            $inner = new MemoryStore($clock);
            $store = new FaultStore($inner);
            $store->rejectCompletion = true;
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => 'effect'));
            $clock->time = 110;
            $error = self::throws(ExecutionBlockedException::class, fn () => $executor->execute($r, static fn () => throw new RuntimeException('Executed twice')));
            self::same(Unknown::class, get_class($error->reason));
        };
    }
}
