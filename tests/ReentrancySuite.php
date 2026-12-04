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
        yield 'all store transitions reject reentry and release the guard after exceptions' => static function (): void {
            $store = new MemoryStore(new TestClock(), maxStoredPayloadBytes: 0);
            $request = Request::fromPayload('gc', 'all-methods', 'input');
            $policy = new Policy(10, 30);
            $claim = $store->acquire($request, $policy);
            ContractSuite::same(true, $claim instanceof Claim);
            // Exercise the guard deterministically independent of GC timing.
            // The actual GC tests above establish that this state is reachable.
            $active = new \ReflectionProperty(MemoryStore::class, 'transitionActive');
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
                }
            } finally {
                $active->setValue($store, false);
            }
            ContractSuite::throws(StoreException::class, static fn () => $store->complete($claim, 'too large'));
            ContractSuite::same(true, $store->complete($claim, ''));
            ContractSuite::same('', $store->inspect($request)->payload);
        };
    }

    /** @param \Closure(): mixed $outer @param \Closure(): void $inner */
    private static function collectDuring(\Closure $outer, \Closure $inner, int $offset): int
    {
        $enabled = gc_enabled();
        $failure = null;
        $rejected = 0;
        $invoked = false;
        gc_collect_cycles();
        gc_disable();
        try {
            $garbage = new class (static function () use ($inner, &$failure, &$rejected, &$invoked): void {
                $invoked = true;
                try {
                    $inner();
                } catch (StoreException $error) {
                    if ($error->getMessage() === 'Reentrant memory store transition is not supported.') {
                        ++$rejected;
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
