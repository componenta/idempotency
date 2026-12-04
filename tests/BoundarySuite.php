<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Attempt, Claim, Completed, Conflict, ExecutionBlockedException, Executor, InProgress, MemoryStore, Policy, Request, StoreException, Unknown};

final class BoundarySuite
{
    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        yield 'serialized value objects reject extra fields and each malformed field independently' => static function (): void {
            $request = Request::fromPayload('scope', 'key', 'input');
            $schemas = [
                Request::class => [
                    ['scope' => 'scope', 'key' => 'key', 'fingerprint' => $request->fingerprint],
                    ['scope' => 123, 'key' => null, 'fingerprint' => []],
                ],
                Policy::class => [
                    ['leaseSeconds' => 10, 'retentionSeconds' => 30],
                    ['leaseSeconds' => '10', 'retentionSeconds' => 30.0],
                ],
                Attempt::class => [
                    ['request' => $request, 'id' => str_repeat('a', 32)],
                    ['request' => new \stdClass(), 'id' => 123],
                ],
            ];
            foreach ($schemas as $class => [$valid, $invalid]) {
                ContractSuite::throws(\InvalidArgumentException::class, fn () => unserialize(self::serialized($class, $valid + ['extra' => 1])));
                foreach ($invalid as $field => $value) {
                    $malformed = array_replace($valid, [$field => $value]);
                    ContractSuite::throws(\InvalidArgumentException::class, fn () => unserialize(self::serialized($class, $malformed)));
                    $missing = $valid;
                    unset($missing[$field]);
                    ContractSuite::throws(\InvalidArgumentException::class, fn () => unserialize(self::serialized($class, $missing)));
                }
            }
        };
        yield 'the largest representable deadline is valid and expires exactly at the boundary' => static function (): void {
            $clock = new TestClock();
            $clock->time = PHP_INT_MAX - 10;
            $store = new MemoryStore($clock);
            $request = Request::fromPayload('scope', 'key', 'input');
            $claim = $store->acquire($request, new Policy(10, 10));
            ContractSuite::same(PHP_INT_MAX, $store->inspect($request)->leaseUntil);
            ContractSuite::same(true, $store->complete($claim, 'result'));
            ContractSuite::same(PHP_INT_MAX, $store->inspect($request)->expiresAt);
            $clock->time = PHP_INT_MAX - 1;
            ContractSuite::same('result', $store->inspect($request)->payload);
            $clock->time = PHP_INT_MAX;
            ContractSuite::same(null, $store->inspect($request));
            ContractSuite::throws(StoreException::class, fn () => $store->acquire($request, new Policy(1, 1)));
        };
        yield 'unrepresentable retention rejects new attempts but does not affect retained results' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $request = Request::fromPayload('scope', 'retention', 'input');
            $conflict = Request::fromPayload('scope', 'retention', 'different');
            $bad = new Policy(10, PHP_INT_MAX);
            $good = new Policy(10, 10);
            $calls = 0;
            $executor = new Executor($store, $bad);
            ContractSuite::throws(StoreException::class, static function () use ($executor, $request, &$calls): void {
                $executor->execute($request, static function () use (&$calls): string {
                    ++$calls;
                    return 'effect';
                });
            });
            ContractSuite::same(0, $calls);
            ContractSuite::same(null, $store->inspect($request));
            $claim = $store->acquire($request, $good);
            ContractSuite::same(InProgress::class, get_class($store->acquire($request, $bad)));
            ContractSuite::same(Conflict::FingerprintMismatch, $store->acquire($conflict, $bad));
            ContractSuite::same(true, $store->markUnknown($claim));
            ContractSuite::same($claim->attempt, $store->acquire($request, $bad)->attempt);
            ContractSuite::same(true, $store->resolveRetryable($claim->attempt));
            $retryable = $store->inspect($request);
            ContractSuite::throws(StoreException::class, fn () => $store->acquire($request, $bad));
            ContractSuite::same($retryable->expiresAt, $store->inspect($request)->expiresAt);
            $next = $store->acquire($request, $good);
            ContractSuite::same(Claim::class, get_class($next));
            ContractSuite::same(false, $store->complete($claim, 'stale'));
            ContractSuite::same(true, $store->complete($next, 'saved'));
            ContractSuite::same('saved', $store->acquire($request, $bad)->payload);
            $clock->time += 10;
            ContractSuite::throws(StoreException::class, fn () => $store->acquire($conflict, $bad));
            ContractSuite::same(null, $store->inspect($request));
            ContractSuite::same(Claim::class, get_class($store->acquire($conflict, $good)));
        };
        yield 'result budget accumulates across distinct records and empty settlements' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock, maxStoredPayloadBytes: 4);
            $p = new Policy(10, 30);
            $a = $store->acquire(Request::fromPayload('s', 'a', 'input'), $p);
            ContractSuite::same(true, $store->complete($a, 'ab'));
            $clock->time = 101;
            $b = $store->acquire(Request::fromPayload('s', 'b', 'input'), $p);
            ContractSuite::same(true, $store->complete($b, 'cd'));
            $empty = $store->acquire(Request::fromPayload('s', 'empty', 'input'), $p);
            ContractSuite::same(true, $store->complete($empty, ''));
            $c = $store->acquire(Request::fromPayload('s', 'c', 'input'), $p);
            ContractSuite::throws(StoreException::class, fn () => $store->complete($c, 'x'));
            $clock->time = 130;
            ContractSuite::same(1, $store->pruneExpired());
            ContractSuite::throws(StoreException::class, fn () => $store->complete($c, 'xyz'));
            ContractSuite::same(true, $store->complete($c, 'xy'));
            ContractSuite::same('cd', $store->inspect($b->attempt->request)->payload);
            ContractSuite::same('xy', $store->inspect($c->attempt->request)->payload);
        };
        yield 'numeric prefixes and embedded separators cannot alias compound identities' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $identities = [
                ['1', 'abcdefghijkx'], ['abcdefghijk', 'x'],
                ['1', 'abcdefghij:x'], [':abcdefghij', 'x'],
            ];
            foreach ($identities as $i => [$scope, $key]) {
                $request = Request::fromPayload($scope, $key, 'input');
                $claim = $store->acquire($request, $p);
                ContractSuite::same(Claim::class, get_class($claim));
                ContractSuite::same(true, $store->complete($claim, (string) $i));
            }
            foreach ($identities as $i => [$scope, $key]) {
                $result = $store->acquire(Request::fromPayload($scope, $key, 'input'), $p);
                ContractSuite::same(Completed::class, get_class($result));
                ContractSuite::same((string) $i, $result->payload);
            }
        };
        yield 'default discovery and cleanup limits apply to an actual multi-page sweep' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $p = new Policy(10, 30);
            for ($i = 102; $i >= 0; --$i) {
                $claim = $store->acquire(Request::fromPayload('s', sprintf('%03d', $i), 'input'), $p);
                ContractSuite::same(true, $store->markUnknown($claim));
            }
            $page = $store->findUnknown();
            ContractSuite::same(100, count($page));
            ContractSuite::same('000', $page[0]->request->key);
            ContractSuite::same('099', $page[99]->request->key);
            $last = $store->findUnknown(after: $page[99]->request);
            ContractSuite::same(['100', '101', '102'], array_map(static fn (Attempt $a): string => $a->request->key, $last));
            foreach ([...$page, ...$last] as $attempt) {
                ContractSuite::same(true, $store->resolveCompleted($attempt, 'done'));
            }
            $clock->time = 130;
            ContractSuite::same(100, $store->pruneExpired());
            ContractSuite::same(3, $store->pruneExpired());
            ContractSuite::same(0, $store->pruneExpired());
        };
        yield 'discovery across pages observes insertions, pruning and replacement without stale attempts' => static function (): void {
            $clock = new TestClock();
            $store = new MemoryStore($clock);
            $p = new Policy(10, 30);
            $request = static fn (string $key, string $input = 'input'): Request => Request::fromPayload('s', $key, $input);
            $a = $store->acquire($request('a'), $p);
            $c = $store->acquire($request('c'), $p);
            $e = $store->acquire($request('e'), $p);
            ContractSuite::same(true, $store->markUnknown($a));
            ContractSuite::same(true, $store->markUnknown($c));
            ContractSuite::same(true, $store->markUnknown($e));
            $first = $store->findUnknown(1);
            ContractSuite::same($a->attempt->id, $first[0]->id);
            $b = $store->acquire($request('b'), $p);
            ContractSuite::same(true, $store->markUnknown($b));
            $page = $store->findUnknown(after: $first[0]->request);
            ContractSuite::same([$b->attempt->id, $c->attempt->id, $e->attempt->id], array_map(static fn (Attempt $attempt): string => $attempt->id, $page));
            ContractSuite::same(true, $store->resolveCompleted($c->attempt, 'done'));
            $clock->time = 130;
            ContractSuite::same(1, $store->pruneExpired());
            $page = $store->findUnknown(after: $first[0]->request);
            ContractSuite::same([$b->attempt->id, $e->attempt->id], array_map(static fn (Attempt $attempt): string => $attempt->id, $page));
            $newC = $store->acquire($request('c', 'changed'), $p);
            ContractSuite::same(true, $store->markUnknown($newC));
            ContractSuite::same(false, $store->resolveCompleted($c->attempt, 'old'));
            $page = $store->findUnknown(after: $b->attempt->request);
            ContractSuite::same([$newC->attempt->id, $e->attempt->id], array_map(static fn (Attempt $attempt): string => $attempt->id, $page));
            ContractSuite::same(true, $store->resolveRetryable($newC->attempt));
            $retry = $store->acquire($newC->attempt->request, $p);
            ContractSuite::same(true, $store->markUnknown($retry));
            $page = $store->findUnknown(after: $b->attempt->request);
            ContractSuite::same([$retry->attempt->id, $e->attempt->id], array_map(static fn (Attempt $attempt): string => $attempt->id, $page));
            ContractSuite::same([], $store->findUnknown(after: $e->attempt->request));
        };
        yield 'discovery cursors before the first identity and on an empty index are valid' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $before = Request::fromPayload('a', 'first', 'cursor');
            ContractSuite::same([], $store->findUnknown(after: $before));
            $only = $store->acquire(Request::fromPayload('z', 'key', 'input'), $p);
            ContractSuite::same(true, $store->markUnknown($only));
            $page = $store->findUnknown(after: $before);
            ContractSuite::same([$only->attempt->id], array_map(static fn (Attempt $attempt): string => $attempt->id, $page));
            ContractSuite::same([], $store->findUnknown(after: $only->attempt->request));
        };
        yield 'default record capacity is enforced without silently evicting live owners' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $first = $store->acquire(Request::fromPayload('s', '0', 'input'), $p);
            for ($i = 1; $i < 10000; ++$i) {
                $claim = $store->acquire(Request::fromPayload('s', (string) $i, 'input'), $p);
                if (!$claim instanceof Claim) { throw new \RuntimeException('A distinct key was not acquired.'); }
            }
            ContractSuite::throws(StoreException::class, fn () => $store->acquire(Request::fromPayload('s', 'overflow', 'input'), $p));
            ContractSuite::same(true, $store->complete($first, 'still owned'));
            ContractSuite::same('still owned', $store->inspect($first->attempt->request)->payload);
        };
        yield 'default payload budget admits exactly 64 MiB and rejects any additional byte' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            // The budget counts logical retained bytes, not PHP's copy-on-write allocation.
            // Reuse a 1 MiB string to reach 64 MiB without exhausting mutant subprocesses.
            $chunk = str_repeat('x', 1024 * 1024);
            for ($i = 0; $i < 64; ++$i) {
                $claim = $store->acquire(Request::fromPayload('s', 'chunk-' . $i, 'input'), $p);
                ContractSuite::same(true, $store->complete($claim, $chunk));
            }
            $second = $store->acquire(Request::fromPayload('s', 'overflow', 'input'), $p);
            ContractSuite::throws(StoreException::class, fn () => $store->complete($second, 'x'));
            ContractSuite::same(InProgress::class, get_class($store->inspect($second->attempt->request)));
            ContractSuite::same(true, $store->complete($second, ''));
        };
        yield 'safe debug summaries retain useful identity and size without credentials or result data' => static function (): void {
            $store = new MemoryStore(new TestClock(), capacity: 7);
            $claim = $store->acquire(Request::fromPayload('s', 'k', 'input'), new Policy(10, 30));
            $debug = $claim->__debugInfo();
            ContractSuite::same(['attempt'], array_keys($debug));
            ContractSuite::same($claim->attempt->id, $debug['attempt']->id);
            ContractSuite::same(true, $store->complete($claim, 'private result'));
            ContractSuite::same(['size' => 1, 'capacity' => 7], $store->__debugInfo());
        };
        yield 'executor blocking diagnostics identify the actual reason without running the callback' => static function (): void {
            $store = new MemoryStore(new TestClock());
            $p = new Policy(10, 30);
            $executor = new Executor($store, $p);
            $request = Request::fromPayload('s', 'key', 'input');
            $claim = $store->acquire($request, $p);
            $operation = static fn () => throw new \RuntimeException('Must not execute');
            $error = ContractSuite::throws(ExecutionBlockedException::class, fn () => $executor->execute($request, $operation));
            ContractSuite::same(InProgress::class, get_class($error->reason));
            ContractSuite::same(true, str_contains($error->getMessage(), 'in progress'));
            ContractSuite::same(true, $store->markUnknown($claim));
            $error = ContractSuite::throws(ExecutionBlockedException::class, fn () => $executor->execute($request, $operation));
            ContractSuite::same(Unknown::class, get_class($error->reason));
            ContractSuite::same(true, str_contains($error->getMessage(), 'unknown'));
            $error = ContractSuite::throws(ExecutionBlockedException::class, fn () => $executor->execute(Request::fromPayload('s', 'key', 'changed'), $operation));
            ContractSuite::same(Conflict::FingerprintMismatch, $error->reason);
            ContractSuite::same(true, str_contains($error->getMessage(), 'different fingerprint'));
        };
    }

    /** @param class-string $class @param array<string, mixed> $fields */
    private static function serialized(string $class, array $fields): string
    {
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= serialize($key) . serialize($value);
        }
        return sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, count($fields), $body);
    }
}
