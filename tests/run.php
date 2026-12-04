<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/ContractSuite.php';
require __DIR__ . '/FaultStore.php';
require __DIR__ . '/TestClock.php';
require __DIR__ . '/StateMatrixSuite.php';
require __DIR__ . '/BoundarySuite.php';
require __DIR__ . '/SecuritySuite.php';
require __DIR__ . '/ReentrancySuite.php';

use Componenta\Idempotency\Tests\ContractSuite;

$passed = $failed = 0;
foreach (ContractSuite::cases() as $name => $case) {
    try {
        $case();
        ++$passed;
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: {$e->getMessage()}\n");
    }
}
printf("%d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
