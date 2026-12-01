<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Componenta\Idempotency\{Executor, MemoryStore, Policy, Request};
use Psr\Clock\ClockInterface;

// A single in-memory store is sufficient for this demonstration, not for payments.
$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }
};
$store = new MemoryStore($clock);
$executor = new Executor($store, new Policy(leaseSeconds: 30, retentionSeconds: 3600));
$request = Request::fromPayload('tenant:42:orders:create', 'operation-123', '{"sku":"A42","qty":1}');

$executions = 0;
$operation = static function () use (&$executions): string {
    ++$executions;
    return '{"orderId":42}';
};

$first = $executor->execute($request, $operation);
$second = $executor->execute($request, $operation);

if ($first !== '{"orderId":42}' || $second !== $first || $executions !== 1) {
    throw new RuntimeException('Unexpected execution or replay.');
}

printf("First: %s\nReplay: %s\nExecutions: %d\n", $first, $second, $executions);
