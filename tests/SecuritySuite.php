<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Claim, Executor, MemoryStore, Policy, Request, StoreException, UncertainExecutionException};
use RuntimeException;
use Throwable;

final class SecuritySuite
{
    /** @return iterable<string, \Closure(): void> */
    public static function cases(): iterable
    {
        yield 'store exceptions redact result bytes and ownership capabilities in library stack frames' => static function (): void {
            self::withTraceArguments(static function (): void {
                $store = new MemoryStore(new TestClock(), maxStoredPayloadBytes: 0);
                $request = Request::fromPayload('s', 'key', 'input');
                $claim = $store->acquire($request, new Policy(10, 30));
                $secret = 'sensitive-result-bytes';
                $failure = ContractSuite::throws(StoreException::class, fn () => $store->complete($claim, $secret));
                self::assertRedacted($failure, $claim, $secret);
                ContractSuite::same(true, $store->markUnknown($claim));
                $failure = ContractSuite::throws(StoreException::class, fn () => $store->resolveCompleted($claim->attempt, $secret));
                self::assertRedacted($failure, $claim, $secret);
            });
        };
        yield 'executor failure traces redact the callback which may capture sensitive data' => static function (): void {
            self::withTraceArguments(static function (): void {
                $executor = new Executor(new MemoryStore(new TestClock()), new Policy(10, 30));
                $request = Request::fromPayload('s', 'key', 'input');
                $secret = 'private application data';
                $operation = static function () use ($secret): string {
                    throw new RuntimeException('Operation failed before producing ' . strlen($secret) . ' bytes.');
                };
                $failure = ContractSuite::throws(UncertainExecutionException::class, fn () => $executor->execute($request, $operation));
                self::assertRedacted($failure, $operation);
                self::assertRedacted($failure->getPrevious(), $operation);
            });
        };
    }

    /** @param callable(): void $test */
    private static function withTraceArguments(callable $test): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $test();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    private static function assertRedacted(Throwable $failure, object $capability, ?string $payload = null): void
    {
        $framesWithArguments = 0;
        foreach ($failure->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (!str_starts_with($class, 'Componenta\\Idempotency\\') || str_starts_with($class, 'Componenta\\Idempotency\\Tests\\')) {
                continue;
            }
            foreach ($frame['args'] ?? [] as $arg) {
                ++$framesWithArguments;
                ContractSuite::same(false, $arg === $capability);
                if ($payload !== null) {
                    ContractSuite::same(false, $arg === $payload);
                }
                // A raw internal record contains the ownership token and possibly result bytes.
                ContractSuite::same(false, $arg instanceof \Componenta\Idempotency\Internal\Record);
                if ($capability instanceof Claim) {
                    ContractSuite::same(false, $arg instanceof Claim);
                }
            }
        }
        ContractSuite::same(true, $framesWithArguments > 0);
    }
}
