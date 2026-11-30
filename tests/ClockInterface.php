<?php
declare(strict_types=1);

namespace Psr\Clock;

// Standalone test fallback only; production and PHPUnit use the Composer package.
if (!interface_exists(ClockInterface::class)) {
    interface ClockInterface
    {
        public function now(): \DateTimeImmutable;
    }
}
