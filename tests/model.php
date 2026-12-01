<?php
declare(strict_types=1);

use Componenta\Idempotency\{Claim, Completed, Conflict, InProgress, MemoryStore, Policy, Request, Retryable, StoreException, Unknown};
use Componenta\Idempotency\Tests\TestClock;
use Random\Engine\Mt19937;
use Random\Randomizer;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/TestClock.php';

// Independent, deliberately simple state oracle. It uses integer identity slots,
// no composite-key encoding, index, expiry helper or record classes from src/.
// Keep this workload outside Infection's per-mutant test run.
function assertModel(mixed $expected, mixed $actual, string $context): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($context . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function observed(mixed $value): array
{
    return match (true) {
        $value === null => ['absent'],
        $value === Conflict::FingerprintMismatch => ['conflict'],
        $value instanceof InProgress => ['active', $value->leaseUntil],
        $value instanceof Unknown => ['unknown', $value->attempt->id],
        $value instanceof Completed => ['completed', $value->payload, $value->expiresAt],
        $value instanceof Retryable => ['retryable', $value->expiresAt],
        default => throw new RuntimeException('Unexpected result type.'),
    };
}

function expectedState(?array $row, Request $request, int $now): array
{
    if ($row === null || (in_array($row['state'], ['completed', 'retryable'], true) && $row['until'] <= $now)) {
        return ['absent'];
    }
    if ($row['claim']->attempt->request->fingerprint !== $request->fingerprint) {
        return ['conflict'];
    }
    return match ($row['state']) {
        'active' => $row['until'] > $now ? ['active', $row['until']] : ['unknown', $row['claim']->attempt->id],
        'unknown' => ['unknown', $row['claim']->attempt->id],
        'completed' => ['completed', $row['payload'], $row['until']],
        'retryable' => ['retryable', $row['until']],
    };
}

function runModel(int $seed, int $steps): int
{
    $random = new Randomizer(new Mt19937($seed));
    $clock = new TestClock();
    $capacity = 6;
    $budget = 10;
    $store = new MemoryStore($clock, $capacity, $budget);
    // Already sorted in raw-byte (scope, key) order, independently of the store.
    $identities = [['A', '1'], ['a', "\0"], ['a', '10'], ['a', '2'], ["a\0", 'a'], ['a:', '1'], ['ab', 'c'], ['z', 'a']];
    $requests = array_map(static fn (array $id): array => [
        Request::fromPayload($id[0], $id[1], 'x'),
        Request::fromPayload($id[0], $id[1], 'y'),
    ], $identities);
    $rows = $history = $seen = [];
    $now = $clock->time;
    assertModel(null, $store->inspect($requests[0][0]), "initial empty store");
    $checks = 0;
    $check = static function (mixed $want, mixed $got, string $where) use (&$checks): void {
        assertModel($want, $got, $where);
        ++$checks;
    };
    $bytes = static function () use (&$rows): int {
        return array_sum(array_map(static fn (array $row): int => $row['state'] === 'completed' ? strlen($row['payload']) : 0, $rows));
    };
    $touch = static function (int $slot) use (&$rows, &$now): void {
        if (!isset($rows[$slot]) || $rows[$slot]['until'] > $now) {
            return;
        }
        if ($rows[$slot]['state'] === 'active') {
            $rows[$slot]['state'] = 'unknown';
        } elseif (in_array($rows[$slot]['state'], ['completed', 'retryable'], true)) {
            unset($rows[$slot]);
        }
    };
    for ($step = 0; $step < $steps; ++$step) {
        $clock->time += $random->getInt(-5, 7);
        $slot = $random->getInt(0, count($requests) - 1);
        $request = $requests[$slot][$random->getInt(0, 1)];
        $op = $random->getInt(0, 11);
        $where = "seed=$seed step=$step operation=$op identity=$slot";
        $now = max($now, $clock->time);
        if ($op <= 2) {
            $touch($slot);
            $row = $rows[$slot] ?? null;
            $expected = expectedState($row, $request, $now);
            $policy = new Policy($random->getInt(1, 12), $random->getInt(1, 15));
            $claimable = in_array($expected[0], ['absent', 'retryable'], true);
            $full = $row === null && count($rows) >= $capacity;
            try {
                $actual = $store->acquire($request, $policy);
                $check(false, $claimable && $full, "$where capacity");
                if ($claimable) {
                    $check(true, $actual instanceof Claim, "$where claim");
                    $check($request->fingerprint, $actual->attempt->request->fingerprint, "$where fingerprint");
                    $check(false, isset($seen[$actual->attempt->id]), "$where fresh attempt");
                    $seen[$actual->attempt->id] = true;
                    $history[$slot][] = $actual;
                    $rows[$slot] = ['claim' => $actual, 'state' => 'active', 'until' => $now + $policy->leaseSeconds, 'lease' => $policy->leaseSeconds, 'retention' => $policy->retentionSeconds, 'payload' => ''];
                } else {
                    $check($expected, observed($actual), "$where acquire");
                }
            } catch (StoreException $e) {
                $check(true, $claimable && $full, "$where rejected capacity");
            }
        } elseif ($op <= 8) {
            $pool = $history[$slot] ?? [];
            // Every step observes time, even if there is no historical claim for this slot.
            if ($pool === []) {
                $touch($slot);
                $check(expectedState($rows[$slot] ?? null, $request, $now), observed($store->inspect($request)), "$where no claim");
                continue;
            }
            $claim = $pool[$random->getInt(0, 2) === 0 ? $random->getInt(0, count($pool) - 1) : count($pool) - 1];
            $touch($slot);
            $row = $rows[$slot] ?? null;
            $current = $row !== null && $row['claim']->attempt->id === $claim->attempt->id;
            $state = $row['state'] ?? 'absent';
            $allowed = $current && match ($op) {
                3 => $state === 'active',
                4, 5, 6 => in_array($state, ['active', 'unknown'], true),
                7, 8 => $state === 'unknown',
            };
            $payload = str_repeat("\0\xff", $random->getInt(0, 4));
            $overflow = $allowed && in_array($op, [4, 7], true) && $bytes() + strlen($payload) > $budget;
            try {
                $result = match ($op) {
                    3 => $store->renew($claim),
                    4 => $store->complete($claim, $payload),
                    5 => $store->markUnknown($claim),
                    6 => $store->abandon($claim),
                    7 => $store->resolveCompleted($claim->attempt, $payload),
                    8 => $store->resolveRetryable($claim->attempt),
                };
                $check(false, $overflow, "$where budget");
                $check($allowed, $result, "$where transition");
                if ($allowed) {
                    if ($op === 3) {
                        $rows[$slot]['until'] = max($row['until'], $now + $row['lease']);
                    } elseif ($op === 5) {
                        $rows[$slot]['state'] = 'unknown';
                    } else {
                        $rows[$slot]['state'] = in_array($op, [4, 7], true) ? 'completed' : 'retryable';
                        $rows[$slot]['payload'] = $payload;
                        $rows[$slot]['until'] = $now + $row['retention'];
                    }
                }
            } catch (StoreException $e) {
                $check(true, $overflow, "$where rejected budget");
            }
        } elseif ($op === 9) {
            $count = 0;
            foreach ($rows as $id => $row) {
                if (in_array($row['state'], ['completed', 'retryable'], true) && $row['until'] <= $now) {
                    unset($rows[$id]);
                    ++$count;
                }
            }
            $check($count, $store->pruneExpired($capacity), "$where prune all expired");
        } elseif ($op === 10) {
            $touch($slot);
            $check(expectedState($rows[$slot] ?? null, $request, $now), observed($store->inspect($request)), "$where inspect");
        } else {
            $want = [];
            foreach ($requests as $id => $variants) {
                $state = expectedState($rows[$id] ?? null, $rows[$id]['claim']->attempt->request ?? $variants[0], $now);
                if ($state[0] === 'unknown') {
                    $want[] = $state[1];
                }
            }
            $got = [];
            $after = null;
            $limit = $random->getInt(1, 4);
            for ($pageNumber = 0; ; ++$pageNumber) {
                $page = $store->findUnknown($limit, $after);
                if ($pageNumber > count($requests)) {
                    throw new RuntimeException("$where nonterminating pagination");
                }
                foreach ($page as $attempt) {
                    $got[] = $attempt->id;
                    $after = $attempt->request;
                }
                if (count($page) < $limit) {
                    break;
                }
            }
            $check($want, $got, "$where discovery");
        }
        // Observe one other key only occasionally: avoid masking lazy-expiry bugs
        // by inspecting all records before every transition.
        if ($step % 17 === 0) {
            $touch($slot);
            foreach ($requests[$slot] as $variant) {
                $check(expectedState($rows[$slot] ?? null, $variant, $now), observed($store->inspect($variant)), "$where postcondition");
            }
        }
    }
    foreach ($requests as $slot => $variants) {
        $touch($slot);
        foreach ($variants as $variant) {
            $check(expectedState($rows[$slot] ?? null, $variant, $now), observed($store->inspect($variant)), "seed=$seed final identity=$slot");
        }
    }
    return $checks;
}

$steps = 10000;
$seeds = [9, 77, 2026, 1234567, 314159];
$checks = 0;
foreach ($seeds as $seed) {
    $checks += runModel($seed, $steps);
}
printf("Model: %d seeds, %d transitions, %d comparisons; no divergence.\n", count($seeds), count($seeds) * $steps, $checks);
