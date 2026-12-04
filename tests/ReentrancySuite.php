<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Claim, Completed, ExecutionBlockedException, Executor, InProgress, MemoryStore, Policy, Request, StoreException};

final class ReentrancySuite
{
    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        yield 'automatic cyclic GC cannot execute the same operation twice' => static function (): void {
            $rejections = 0;
            // The GC root threshold is runtime-dependent. Sweep the roots near
            // that threshold instead of relying on one allocation offset.
            foreach (range(0, 20) as $offset) {
                $store = new MemoryStore(new TestClock());
                $request = Request::fromPayload('gc', 'acquire', 'input');
                $policy = new Policy(10, 30);
                $executor = new Executor($store, $policy);
                $calls = 0;
                $operation = static function () use (&$calls): string {
                    ++$calls;
                    return 'result-' . $calls;
                };
                $rejections += self::collectDuring(
                    static fn () => $executor->execute($request, $operation),
                    static function () use ($executor, $request, $operation): void {
                        try {
                            $executor->execute($request, $operation);
                        } catch (ExecutionBlockedException $error) {
                            ContractSuite::same(true, $error->reason instanceof InProgress);
                        }
                    },
                    $offset,
                );
                ContractSuite::same(1, $calls);
                ContractSuite::same('result-1', $executor->execute($request, $operation));
            }
            ContractSuite::same(true, $rejections > 0);
        };
        yield 'automatic cyclic GC cannot read or mutate a partial settlement' => static function (): void {
            $rejections = 0;
            foreach (range(0, 20) as $offset) {
                $store = new MemoryStore(new TestClock());
                $request = Request::fromPayload('gc', 'complete', 'input');
                $claim = $store->acquire($request, new Policy(10, 30));
                ContractSuite::same(true, $claim instanceof Claim);
                $rejections += self::collectDuring(
                    static fn () => ContractSuite::same(true, $store->complete($claim, 'result')),
                    static function () use ($store, $request): void {
                        $result = $store->inspect($request);
                        ContractSuite::same(true, $result instanceof InProgress || $result instanceof Completed);
                        if ($result instanceof Completed) {
                            ContractSuite::same('result', $result->payload);
                        }
                    },
                    $offset,
                );
                ContractSuite::same('result', $store->inspect($request)->payload);
            }
            ContractSuite::same(true, $rejections > 0);
        };
        yield 'uncaught destructor errors cannot publish partial records or corrupt payload accounting' => static function (): void {
            $rejections = 0;
            foreach (range(0, 24) as $offset) {
                $clock = new TestClock();
                $store = new MemoryStore($clock, maxStoredPayloadBytes: 6);
                $request = Request::fromPayload('gc', 'interrupted', 'input');
                $other = Request::fromPayload('gc', 'other', 'input');
                $claim = $store->acquire($request, new Policy(10, 30));
                ContractSuite::same(true, $claim instanceof Claim);
                $rejections += self::collectDuring(
                    static function () use ($store, $claim): void {
                        try {
                            ContractSuite::same(true, $store->complete($claim, 'result'));
                        } catch (StoreException $error) {
                            ContractSuite::same('Reentrant memory store transition is not supported.', $error->getMessage());
                        }
                    },
                    static function () use ($store, $request): void {
                        $store->inspect($request);
                    },
                    $offset,
                    true,
                );
                $observed = $store->inspect($request);
                if ($observed instanceof InProgress) {
                    ContractSuite::same(true, $store->complete($claim, 'result'));
                } else {
                    ContractSuite::same(true, $observed instanceof Completed);
                    ContractSuite::same('result', $observed->payload);
                    ContractSuite::same(false, $store->complete($claim, 'stale'));
                }
                $second = $store->acquire($other, new Policy(10, 30));
                ContractSuite::throws(StoreException::class, static fn () => $store->complete($second, 'x'));
                $clock->time += 30;
                ContractSuite::same(1, $store->pruneExpired());
                ContractSuite::same(true, $store->complete($second, 'second'));
                ContractSuite::same('second', $store->inspect($other)->payload);
            }
            ContractSuite::same(true, $rejections > 0);
        };
        yield 'arbitrary destructor exceptions during acquisition and settlement become store failures' => static function (): void {
            foreach (['acquire', 'complete'] as $operation) {
                $rejections = 0;
                $failures = 0;
                foreach (range(0, 24) as $offset) {
                    $store = new MemoryStore(new TestClock(), maxStoredPayloadBytes: 6);
                    $request = Request::fromPayload('gc', 'runtime-failure', 'input');
                    $policy = new Policy(10, 30);
                    $claim = $operation === 'complete' ? $store->acquire($request, $policy) : null;
                    $original = new \RuntimeException('Injected application destructor failure.');
                    $rejections += self::collectDuring(
                        static function () use ($store, $request, $policy, $operation, $claim, $original, &$failures): void {
                            try {
                                if ($operation === 'acquire') {
                                    ContractSuite::same(true, $store->acquire($request, $policy) instanceof Claim);
                                } else {
                                    ContractSuite::same(true, $store->complete($claim, 'result'));
                                }
                            } catch (StoreException $failure) {
                                ContractSuite::same($original, $failure->getPrevious());
                                ContractSuite::same('Memory store transition failed; inspect authoritative state.', $failure->getMessage());
                                ++$failures;
                            }
                        },
                        static fn () => $store->inspect($request),
                        $offset,
                        true,
                        $original,
                    );
                    $state = $store->inspect($request);
                    if ($operation === 'acquire') {
                        // A thrown error does not promise that acquisition was rolled back.
                        ContractSuite::same(true, $state === null || $state instanceof InProgress);
                        $next = $store->acquire($request, $policy);
                        ContractSuite::same($state === null ? Claim::class : InProgress::class, get_class($next));
                    } else {
                        if ($state instanceof InProgress) {
                            ContractSuite::same(true, $store->complete($claim, 'result'));
                        } else {
                            ContractSuite::same(true, $state instanceof Completed);
                        }
                        ContractSuite::same('result', $store->inspect($request)->payload);
                        ContractSuite::same(false, $store->complete($claim, 'stale'));
                    }
                }
                ContractSuite::same(true, $rejections > 0);
                ContractSuite::same($rejections, $failures);
            }
        };
        yield 'destructor failures during closure construction are normalized at the public API boundary' => static function (): void {
            foreach (['acquire', 'complete'] as $method) {
                $injected = $early = $failures = 0;
                foreach (range(0, 40) as $offset) {
                    $store = new MemoryStore(new TestClock(), maxStoredPayloadBytes: 6);
                    $request = Request::fromPayload('gc', 'entry-failure', 'input');
                    $policy = new Policy(10, 30);
                    $claim = $method === 'complete' ? $store->acquire($request, $policy) : null;
                    $original = new \RuntimeException('GC exception at public method entry.');
                    self::collectDuring(
                        static function () use ($store, $request, $policy, $method, $claim, $original, &$failures): void {
                            try {
                                if ($method === 'acquire') {
                                    ContractSuite::same(true, $store->acquire($request, $policy) instanceof Claim);
                                } else {
                                    ContractSuite::same(true, $store->complete($claim, 'result'));
                                }
                            } catch (StoreException $failure) {
                                ContractSuite::same($original, $failure->getPrevious());
                                ++$failures;
                            }
                        },
                        static function () use ($method, $original, &$injected, &$early): void {
                            $inside = $transition = false;
                            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                                if (($frame['class'] ?? null) === MemoryStore::class) {
                                    $inside = $inside || $frame['function'] === $method;
                                    $transition = $transition || $frame['function'] === 'transition';
                                }
                            }
                            if ($inside) {
                                ++$injected;
                                if (!$transition) {
                                    ++$early;
                                }
                                throw $original;
                            }
                        },
                        $offset,
                        direct: true,
                    );
                    $state = $store->inspect($request);
                    if ($method === 'acquire') {
                        ContractSuite::same(true, $state === null || $state instanceof InProgress);
                        ContractSuite::same($state === null ? Claim::class : InProgress::class,
                            get_class($store->acquire($request, $policy)));
                    } else {
                        if ($state instanceof InProgress) {
                            ContractSuite::same(true, $store->complete($claim, 'result'));
                        } else {
                            ContractSuite::same(true, $state instanceof Completed);
                        }
                        ContractSuite::same('result', $store->inspect($request)->payload);
                    }
                }
                ContractSuite::same(true, $early > 0);
                ContractSuite::same($injected, $failures);
            }
        };
        yield 'all store transitions reject reentry and release the guard after exceptions' => static function (): void {
            $clock = new class implements \Psr\Clock\ClockInterface {
                public int $reads = 0;
                public function now(): \DateTimeImmutable
                {
                    ++$this->reads;
                    return new \DateTimeImmutable('@100');
                }
            };
            $store = new MemoryStore($clock, maxStoredPayloadBytes: 0);
            $request = Request::fromPayload('gc', 'all-methods', 'input');
            $policy = new Policy(10, 30);
            $claim = $store->acquire($request, $policy);
            ContractSuite::same(true, $claim instanceof Claim);
            // Exercise the guard deterministically independent of GC timing.
            // The actual GC tests above establish that this state is reachable.
            $active = new \ReflectionProperty(MemoryStore::class, 'transitionActive');
            $reads = $clock->reads;
            $active->setValue($store, true);
            try {
                foreach ([
                    static fn () => $store->acquire($request, $policy),
                    static fn () => $store->inspect($request),
                    static fn () => $store->findUnknown(),
                    static fn () => $store->renew($claim),
                    static fn () => $store->complete($claim, ''),
                    static fn () => $store->markUnknown($claim),
                    static fn () => $store->abandon($claim),
                    static fn () => $store->resolveCompleted($claim->attempt, ''),
                    static fn () => $store->resolveRetryable($claim->attempt),
                    static fn () => $store->pruneExpired(),
                ] as $call) {
                    $error = ContractSuite::throws(StoreException::class, $call);
                    ContractSuite::same('Reentrant memory store transition is not supported.', $error->getMessage());
                    ContractSuite::same($reads, $clock->reads);
                }
            } finally {
                $active->setValue($store, false);
            }
            ContractSuite::throws(StoreException::class, static fn () => $store->complete($claim, 'too large'));
            ContractSuite::same(true, $store->complete($claim, ''));
            ContractSuite::same('', $store->inspect($request)->payload);
        };
        yield 'settlement publishes a replacement without mutating the previously published record' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $request = Request::fromPayload('gc', 'snapshot', 'input');
            $claim = $store->acquire($request, new Policy(10, 30));
            // An interrupted replacement must not leave the old visible record
            // half-settled. Retain the old snapshot to verify this invariant.
            $map = new \ReflectionProperty(MemoryStore::class, 'records');
            $before = array_values($map->getValue($store))[0];
            ContractSuite::same(true, $store->complete($claim, 'result'));
            $after = array_values($map->getValue($store))[0];
            ContractSuite::same(false, $before === $after);
            ContractSuite::same(\Componenta\Idempotency\Internal\State::Active, $before->state);
            ContractSuite::same($claim, $before->claim);
            ContractSuite::same(null, $before->payload);
            ContractSuite::same(\Componenta\Idempotency\Internal\State::Completed, $after->state);
            ContractSuite::same(null, $after->claim);
            ContractSuite::same('result', $after->payload);
        };
        yield 'invalidated payload accounting rebuilds exactly after interrupted publication or deletion' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock, maxStoredPayloadBytes: 3);
            $first = $store->acquire(Request::fromPayload('gc', 'first', 'input'), new Policy(10, 30));
            $second = $store->acquire(Request::fromPayload('gc', 'second', 'input'), new Policy(10, 30));
            ContractSuite::same(true, $store->complete($first, 'abc'));
            $counter = new \ReflectionProperty(MemoryStore::class, 'storedPayloadBytes');
            // Null is a supported recovery state, not an arbitrary corrupt count.
            $counter->setValue($store, null);
            ContractSuite::throws(StoreException::class, static fn () => $store->complete($second, 'x'));
            ContractSuite::same(3, $counter->getValue($store));
            $clock->time += 30;
            $counter->setValue($store, null);
            ContractSuite::same(1, $store->pruneExpired());
            ContractSuite::same(0, $counter->getValue($store));
            ContractSuite::same(true, $store->complete($second, 'xyz'));
            ContractSuite::same(3, $counter->getValue($store));
        };
    }

    /** @param \Closure(): mixed $outer @param \Closure(): void $inner */
    private static function collectDuring(\Closure $outer, \Closure $inner, int $offset, bool $propagate = false, ?\Throwable $replacementFailure = null, bool $direct = false): int
    {
        $enabled = gc_enabled();
        $failure = null;
        $rejected = 0;
        $invoked = false;
        gc_collect_cycles();
        gc_disable();
        try {
            $garbage = new class (static function () use ($inner, &$failure, &$rejected, &$invoked, $propagate, $replacementFailure, $direct): void {
                $invoked = true;
                if ($direct) {
                    // The callback itself selects the library stack frame in
                    // which to throw. Let the original exception propagate.
                    $inner();
                    return;
                }
                try {
                    $inner();
                } catch (StoreException $error) {
                    if ($error->getMessage() === 'Reentrant memory store transition is not supported.') {
                        ++$rejected;
                        if ($propagate) {
                            throw $replacementFailure ?? $error;
                        }
                    } else {
                        $failure = $error;
                    }
                } catch (\Throwable $error) {
                    $failure = $error;
                }
            }) {
                public object $cycle;
                public function __construct(private readonly \Closure $callback) { $this->cycle = $this; }
                public function __destruct() { ($this->callback)(); }
            };
            unset($garbage);
            $target = gc_status()['threshold'] - $offset;
            while (gc_status()['roots'] < $target) {
                $cycle = new \stdClass();
                $cycle->self = $cycle;
                unset($cycle);
            }
            gc_enable();
            $outer();
        } finally {
            gc_collect_cycles();
            if (!$enabled) {
                gc_disable();
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        ContractSuite::same(true, $invoked);
        return $rejected;
    }
}
