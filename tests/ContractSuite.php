<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Attempt, Claim, Completed, Conflict, ExecutionBlockedException, Executor, InProgress, MemoryStore, Policy, Request, StoreException, StoreInterface, UncertainExecutionException, Unknown};
use PHPUnit\Framework\Assert;
use RuntimeException;

final class ContractSuite
{
    public static function same(mixed $expected, mixed $actual): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
            return;
        }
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
            if (class_exists(Assert::class)) {
                Assert::assertInstanceOf($type, $e);
                return $e;
            }
            if ($e instanceof $type) {
                return $e;
            }
            throw $e;
        }
        if (class_exists(Assert::class)) {
            Assert::fail('Expected ' . $type);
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
            foreach ([new Policy(11, 1), new Policy(1, 11)] as $invalidPolicy) {
                $failure = self::throws(StoreException::class, fn () => $store->acquire($r, $invalidPolicy));
                self::same('Timestamp overflow.', $failure->getMessage());
                self::same(null, $failure->getPrevious());
            }
            self::same(null, $store->inspect($r));
            $claim = $store->acquire($r, new Policy(10, 10));
            self::same(Claim::class, get_class($claim));
            ++$clock->time;
            $failure = self::throws(StoreException::class, fn () => $store->renew($claim));
            self::same('Timestamp overflow.', $failure->getMessage());
            self::same(null, $failure->getPrevious());
            self::same(InProgress::class, get_class($store->acquire($r, new Policy(1, 1))));
            self::same(true, $store->complete($claim, 'result'));
            self::same(PHP_INT_MAX, $store->inspect($r)->expiresAt);
            self::same(false, $store->abandon($claim));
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
            $invalid = self::throws(UncertainExecutionException::class, fn () => $executor->execute($bad, static fn () => 123));
            self::same(\UnexpectedValueException::class, get_class($invalid->getPrevious()));
            self::same(null, $invalid->recordingFailure);
            self::same(Unknown::class, get_class($store->acquire($bad, $p)));
        };
        yield 'lost completion response does not trigger a second execution' => static function (): void {
            $inner = new MemoryStore(new TestClock());
            $store = new FaultStore($inner);
            $store->failAfterCompletion = true;
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => 'persisted'));
            self::same('Completion acknowledgement lost.', $error->getPrevious()->getMessage());
            self::same(null, $error->recordingFailure);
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
        yield 'inspection distinguishes states without acquiring ownership' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock, 1);
            $r = Request::fromPayload('s', 'k', 'a');
            $other = Request::fromPayload('s', 'k', 'b');
            $p = new Policy(10, 30);
            self::same(null, $store->inspect($r));
            $claim = $store->acquire($r, $p);
            self::same(110, $store->inspect($r)->leaseUntil);
            self::same(Conflict::FingerprintMismatch, $store->inspect($other));
            $clock->time = 110;
            $unknown = $store->inspect($r);
            self::same(Unknown::class, get_class($unknown));
            self::same($claim->attempt->id, $unknown->attempt->id);
            self::same(true, $store->resolveRetryable($unknown->attempt));
            self::same(\Componenta\Idempotency\Retryable::class, get_class($store->inspect($r)));
            self::same(140, $store->inspect($r)->expiresAt);
            self::same(Conflict::FingerprintMismatch, $store->inspect($other));
            self::same(Claim::class, get_class($new = $store->acquire($r, $p)));
            self::same(true, $store->complete($new, 'done'));
            self::same('done', $store->inspect($r)->payload);
            $clock->time = 140;
            self::same(null, $store->inspect($other));
            self::same(Claim::class, get_class($store->acquire($other, $p)));
        };
        yield 'result capacity rejects without losing ownership and frees bytes on expiry or pruning' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock, maxStoredPayloadBytes: 4);
            $p = new Policy(10, 30);
            $a = $store->acquire(Request::fromPayload('s', 'a', 'a'), $p);
            $b = $store->acquire(Request::fromPayload('s', 'b', 'b'), $p);
            self::same(true, $store->complete($a, "\0\xffab"));
            self::throws(StoreException::class, fn () => $store->complete($b, 'x'));
            self::same(InProgress::class, get_class($store->inspect($b->attempt->request)));
            self::same(true, $store->markUnknown($b));
            self::throws(StoreException::class, fn () => $store->resolveCompleted($b->attempt, 'x'));
            $clock->time = 130;
            self::same(null, $store->inspect($a->attempt->request));
            self::same(true, $store->resolveCompleted($b->attempt, '1234'));
            $c = $store->acquire(Request::fromPayload('s', 'c', 'c'), $p);
            self::throws(StoreException::class, fn () => $store->complete($c, 'x'));
            $clock->time = 160;
            self::same(1, $store->pruneExpired());
            self::same(true, $store->complete($c, '1234'));
            self::same('1234', $store->inspect($c->attempt->request)->payload);
        };
        yield 'zero byte capacity permits empty results and rejects invalid capacity' => static function (): void {
            $clock = new TestClock();
            self::throws(\InvalidArgumentException::class, fn () => new MemoryStore($clock, maxStoredPayloadBytes: -1));
            $store = new MemoryStore($clock, maxStoredPayloadBytes: 0);
            $p = new Policy(10, 30);
            $claim = $store->acquire(Request::fromPayload('s', 'k', 'a'), $p);
            self::throws(StoreException::class, fn () => $store->complete($claim, 'x'));
            self::same(true, $store->complete($claim, ''));
            self::same('', $store->inspect($claim->attempt->request)->payload);
        };
        yield 'completion failure before commit immediately permits reconciliation but never automatic retry' => static function (): void {
            $inner = new MemoryStore(new TestClock());
            $store = new FaultStore($inner);
            $store->rejectCompletion = true;
            $p = new Policy(3600, 30);
            $executor = new Executor($store, $p);
            $r = Request::fromPayload('s', 'k', 'a');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => 'effect'));
            self::same(null, $error->recordingFailure);
            $unknown = $inner->acquire($r, $p);
            self::same(Unknown::class, get_class($unknown));
            self::same(true, $inner->resolveCompleted($unknown->attempt, 'effect'));
            self::same('effect', $executor->execute($r, static fn () => throw new RuntimeException('Executed twice')));
        };
        yield 'completion and uncertainty write failures both survive in the exception' => static function (): void {
            $inner = new MemoryStore(new TestClock());
            $store = new FaultStore($inner);
            $store->rejectCompletion = true;
            $store->failMarkUnknown = true;
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($r, static fn () => 'effect'));
            self::same('Completion transition rejected.', $error->getPrevious()->getMessage());
            self::same('Unable to record uncertainty.', $error->recordingFailure?->getMessage());
        };
        yield 'value objects preserve constructor invariants when restored' => static function (): void {
            $p = new Policy(10, 30);
            $r = Request::fromPayload('s', 'k', 'a');
            $a = new Attempt($r, str_repeat('a', 32));
            self::same(10, unserialize(serialize($p))->leaseSeconds);
            self::same($r->fingerprint, unserialize(serialize($r))->fingerprint);
            self::same($a->id, unserialize(serialize($a))->id);
            self::throws(\InvalidArgumentException::class, fn () => unserialize(str_replace('i:10;', 'i:0;', serialize($p))));
            self::throws(\InvalidArgumentException::class, fn () => unserialize(str_replace('s:1:"s";', 's:0:"";', serialize($r))));
            self::throws(\InvalidArgumentException::class, fn () => unserialize(str_replace(str_repeat('a', 32), str_repeat('g', 32), serialize($a))));
        };
        yield 'lost acquisition acknowledgement never invokes the callback' => static function (): void {
            $clock = new TestClock();
            $inner = new MemoryStore($clock);
            $store = new FaultStore($inner);
            $store->failAfterAcquisition = true;
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $calls = 0;
            $operation = static function () use (&$calls): string { ++$calls; return 'effect'; };
            self::throws(StoreException::class, fn () => $executor->execute($r, $operation));
            self::same(0, $calls);
            $store->failAfterAcquisition = false;
            self::same(InProgress::class, get_class($inner->inspect($r)));
            $clock->time = 110;
            self::throws(ExecutionBlockedException::class, fn () => $executor->execute($r, $operation));
            self::same(0, $calls);
            self::same(Unknown::class, get_class($inner->inspect($r)));
        };
        yield 'overlapping fibers and expiry cannot start a second callback' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $executor = new Executor($store, new Policy(10, 30));
            $r = Request::fromPayload('s', 'k', 'a');
            $fiber = new \Fiber(static fn () => $executor->execute($r, static function (): string {
                \Fiber::suspend();
                return 'done';
            }));
            $fiber->start();
            $duplicate = static fn () => $executor->execute($r, static fn () => throw new RuntimeException('Executed twice'));
            $error = self::throws(ExecutionBlockedException::class, $duplicate);
            self::same(InProgress::class, get_class($error->reason));
            $clock->time = 110;
            $error = self::throws(ExecutionBlockedException::class, $duplicate);
            self::same(Unknown::class, get_class($error->reason));
            $fiber->resume();
            self::same('done', $fiber->getReturn());
            self::same('done', $duplicate());
        };
        yield 'clock failure before acquisition is fail closed and recovery preserves the owner' => static function (): void {
            $clock = new class implements \Psr\Clock\ClockInterface {
                public bool $fail = false;
                public function now(): \DateTimeImmutable
                {
                    if ($this->fail) { throw new RuntimeException('clock unavailable'); }
                    return new \DateTimeImmutable('@100');
                }
            };
            $store = new MemoryStore($clock);
            $p = new Policy(10, 30);
            $r = Request::fromPayload('s', 'k', 'a');
            $clock->fail = true;
            $executor = new Executor($store, $p);
            self::throws(StoreException::class, fn () => $executor->execute($r, static fn () => throw new RuntimeException('Executed')));
            $clock->fail = false;
            $claim = $store->acquire($r, $p);
            $clock->fail = true;
            self::throws(StoreException::class, fn () => $store->complete($claim, 'result'));
            $clock->fail = false;
            self::same(true, $store->complete($claim, 'result'));
            self::same('result', $store->inspect($r)->payload);
        };
        yield 'claim and memory store cannot be serialized or expose the token through debug output' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $claim = $store->acquire(Request::fromPayload('s', 'k', 'a'), new Policy(10, 30));
            self::throws(\LogicException::class, fn () => serialize($claim));
            self::throws(\LogicException::class, fn () => serialize($store));
            self::throws(\Error::class, fn () => clone $store);
            ob_start();
            try {
                var_dump($claim, $store);
                self::same(false, str_contains((string) ob_get_contents(), $claim->token()));
            } finally {
                ob_end_clean();
            }
        };
        yield 'attempt identity is required independently of the ownership token' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $request = Request::fromPayload('s', 'k', 'a');
            $policy = new Policy(10, 30);
            $old = $store->acquire($request, $policy);
            self::same(true, $store->abandon($old));
            $new = $store->acquire($request, $policy);
            $wrongAttempt = new Claim($old->attempt, $new->token());
            self::same(false, $store->renew($wrongAttempt));
            self::same(false, $store->complete($wrongAttempt, 'stale'));
            self::same(true, $store->markUnknown($new));
            self::same(false, $store->resolveRetryable($old->attempt));
            self::same(false, $store->resolveCompleted($old->attempt, 'stale'));
            self::same($new->attempt->id, $store->inspect($request)->attempt->id);
            self::same(true, $store->resolveCompleted($new->attempt, 'correct'));
            self::same('correct', $store->inspect($request)->payload);
        };
        yield 'observed store time never retreats even across different identities' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $policy = new Policy(10, 30);
            $request = Request::fromPayload('s', 'k', 'a');
            $other = Request::fromPayload('s', 'other', 'a');
            $claim = $store->acquire($request, $policy);
            $clock->time = 109;
            self::same(null, $store->inspect($other));
            $clock->time = 101;
            self::same(true, $store->renew($claim));
            self::same(119, $store->inspect($request)->leaseUntil);
            self::same(true, $store->complete($claim, 'result'));
            self::same(139, $store->inspect($request)->expiresAt);
            $clock->time = 139;
            self::same(null, $store->inspect($other));
            $clock->time = 105;
            self::same(null, $store->inspect($request));
        };
        yield 'valid identity boundaries and malformed credentials are distinguished' => static function (): void {
            $scope = str_repeat('s', 255);
            $key = str_repeat('k', 255);
            $r = Request::fromPayload($scope, $key, 'abc');
            self::same($scope, $r->scope);
            self::same($key, $r->key);
            self::same('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', $r->fingerprint);
            self::throws(\InvalidArgumentException::class, fn () => Request::fromPayload($scope . 's', $key, 'a'));
            self::throws(\InvalidArgumentException::class, fn () => Request::fromPayload($scope, '', 'a'));
            self::throws(\InvalidArgumentException::class, fn () => new Request($scope, $key, strtoupper($r->fingerprint)));
            self::throws(\InvalidArgumentException::class, fn () => new Attempt($r, str_repeat('g', 32)));
            $attempt = new Attempt($r, str_repeat('a', 32));
            self::throws(\InvalidArgumentException::class, fn () => new Claim($attempt, str_repeat('g', 64)));
        };
        yield 'restoration rejects missing fields and forbidden object restoration' => static function (): void {
            foreach ([Request::class, Policy::class, Attempt::class] as $class) {
                $bytes = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
                self::throws(\InvalidArgumentException::class, fn () => unserialize($bytes));
            }
            foreach ([Claim::class, MemoryStore::class] as $class) {
                $bytes = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
                self::throws(\LogicException::class, fn () => unserialize($bytes));
            }
        };
        yield 'invalid record capacity and invalid prune limit fail before state changes' => static function (): void {
            $clock = new TestClock();
            self::throws(\InvalidArgumentException::class, fn () => new MemoryStore($clock, 0));
            $store = new MemoryStore($clock, 1);
            $request = Request::fromPayload('s', 'k', 'a');
            $claim = $store->acquire($request, new Policy(10, 30));
            self::same(true, $store->complete($claim, 'result'));
            self::throws(\InvalidArgumentException::class, fn () => $store->pruneExpired(0));
            self::same('result', $store->inspect($request)->payload);
        };
        yield 'rejected uncertainty transition is reported after handler failure' => static function (): void {
            $clock = new TestClock();
            $inner = new MemoryStore($clock);
            $store = new FaultStore($inner);
            $store->rejectMarkUnknown = true;
            $executor = new Executor($store, new Policy(10, 30));
            $request = Request::fromPayload('s', 'k', 'a');
            $cause = new RuntimeException('external operation failed');
            $error = self::throws(UncertainExecutionException::class, fn () => $executor->execute($request, static fn () => throw $cause));
            self::same($cause, $error->getPrevious());
            self::same('Uncertainty transition rejected.', $error->recordingFailure?->getMessage());
            self::same(InProgress::class, get_class($inner->inspect($request)));
            $clock->time = 110;
            self::same(Unknown::class, get_class($inner->inspect($request)));
        };
        yield 'orphan discovery finds expired active and explicitly unknown attempts without granting ownership' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $short = new Policy(10, 30);
            $long = new Policy(100, 30);
            $make = static fn (string $scope, string $key): Request => Request::fromPayload($scope, $key, 'input');
            $a = $store->acquire($make('a', '2'), $short);
            $b = $store->acquire($make('a', '10'), $long);
            $c = $store->acquire($make("a\0", '1'), $short);
            $d = $store->acquire($make('aa', '1'), $short);
            $live = $store->acquire($make('a', 'live'), $long);
            $done = $store->acquire($make('a', 'done'), $short);
            $retry = $store->acquire($make('a', 'retry'), $short);
            self::same(true, $store->markUnknown($b));
            self::same(true, $store->complete($done, 'done'));
            self::same(true, $store->abandon($retry));
            self::same([$b->attempt->id], self::attemptIds($store->findUnknown()));
            $clock->time = 110;
            $page = $store->findUnknown(2);
            self::same([$b->attempt->id, $a->attempt->id], self::attemptIds($page));
            self::same(Unknown::class, get_class($store->acquire($a->attempt->request, $short)));
            self::same(true, $store->resolveCompleted($a->attempt, 'late'));
            self::same([$c->attempt->id, $d->attempt->id], self::attemptIds($store->findUnknown(2, $page[1]->request)));
            self::same([], $store->findUnknown(2, $d->attempt->request));
            self::same([$b->attempt->id, $c->attempt->id, $d->attempt->id], self::attemptIds($store->findUnknown()));
            self::same(InProgress::class, get_class($store->inspect($live->attempt->request)));
            self::same('done', $store->inspect($done->attempt->request)->payload);
            self::same(\Componenta\Idempotency\Retryable::class, get_class($store->inspect($retry->attempt->request)));
            $clock->time = 100;
            self::same([$b->attempt->id, $c->attempt->id, $d->attempt->id], self::attemptIds($store->findUnknown()));
        };
        yield 'orphan discovery is byte-exact and exclusive after an absent cursor' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $claims = [];
            foreach ([['z', 'a'], ['A', '1'], ['a', "a\0"], ['a', 'a'], ['a', 'B'], ['a', "\xff"]] as [$scope, $key]) {
                $claim = $store->acquire(Request::fromPayload($scope, $key, 'input'), $p);
                self::same(true, $store->markUnknown($claim));
                $claims[] = $claim->attempt->id;
            }
            self::throws(\InvalidArgumentException::class, fn () => $store->findUnknown(0));
            self::throws(\InvalidArgumentException::class, fn () => $store->findUnknown(-1));
            self::same([$claims[1], $claims[4], $claims[3], $claims[2], $claims[5], $claims[0]], self::attemptIds($store->findUnknown()));
            $cursor = Request::fromPayload('a', 'C', 'irrelevant');
            self::same([$claims[3], $claims[2]], self::attemptIds($store->findUnknown(2, $cursor)));
            $cursor = Request::fromPayload('a', 'a', 'different fingerprint');
            self::same([$claims[2]], self::attemptIds($store->findUnknown(1, $cursor)));
        };
        yield 'clock suspension cannot let two acquisitions win or rewind a newer observation' => static function (): void {
            $clock = new class implements \Psr\Clock\ClockInterface {
                public int $time = 100;
                public bool $suspend = true;
                public function now(): \DateTimeImmutable
                {
                    $sample = $this->time;
                    if ($this->suspend) {
                        $this->suspend = false;
                        \Fiber::suspend();
                    }
                    return new \DateTimeImmutable('@' . $sample);
                }
            };
            $store = new MemoryStore($clock);
            $request = Request::fromPayload('s', 'k', 'a');
            $p = new Policy(10, 30);
            $fiber = new \Fiber(static fn () => $store->acquire($request, $p));
            $fiber->start();
            $clock->time = 200;
            $winner = $store->acquire($request, $p);
            self::same(Claim::class, get_class($winner));
            $fiber->resume();
            $loser = $fiber->getReturn();
            self::same(InProgress::class, get_class($loser));
            self::same(210, $loser->leaseUntil);
            self::same(true, $store->complete($winner, 'winner'));
            self::same('winner', $store->inspect($request)->payload);
            self::same(230, $store->inspect($request)->expiresAt);
        };
        yield from StateMatrixSuite::cases();
        yield from BoundarySuite::cases();
        yield from SecuritySuite::cases();
        yield from ReentrancySuite::cases();
    }

    /** @param list<Attempt> $attempts @return list<string> */
    private static function attemptIds(array $attempts): array
    {
        return array_map(static fn (Attempt $attempt): string => $attempt->id, $attempts);
    }
}
