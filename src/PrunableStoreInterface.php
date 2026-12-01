<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

interface PrunableStoreInterface
{
    /**
     * Remove at most $limit expired completed/retryable records; never unresolved attempts.
     * @throws \InvalidArgumentException If $limit is non-positive or exceeds a documented adapter maximum.
     * @throws StoreException If cleanup cannot be performed.
     */
    public function pruneExpired(int $limit = 100): int;
}
