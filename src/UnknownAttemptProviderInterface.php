<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/** Optional, privileged discovery of attempts requiring reconciliation. */
interface UnknownAttemptProviderInterface
{
    /**
     * List at most $limit unresolved attempts in binary (scope, key) order.
     * An expired active lease is an unknown outcome, not a new acquisition.
     * The cursor is exclusive; its fingerprint is ignored. Pass the last
     * returned attempt's request to continue. Pages are advisory, not a snapshot.
     *
     * @return list<Attempt>
     * @throws \InvalidArgumentException If $limit is non-positive or exceeds a documented adapter maximum.
     * @throws StoreException If discovery cannot be performed.
     */
    public function findUnknown(int $limit = 100, ?Request $after = null): array;
}
