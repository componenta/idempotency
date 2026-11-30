<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class TestClock implements ClockInterface
{
    public int $time = 100;

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->time);
    }
}
