<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

interface PrunableStoreInterface
{
    /** Remove at most $limit expired completed/retryable records; never unresolved attempts. */
    public function pruneExpired(int $limit = 100): int;
}
