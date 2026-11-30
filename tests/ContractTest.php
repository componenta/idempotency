<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    /** @return iterable<string, array{Closure(): void}> */
    public static function scenarios(): iterable
    {
        foreach (ContractSuite::cases() as $name => $case) {
            yield $name => [$case];
        }
    }

    #[DataProvider('scenarios')]
    public function testContract(Closure $case): void
    {
        $case();
        self::addToAssertionCount(1);
    }
}
