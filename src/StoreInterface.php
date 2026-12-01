<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/**
 * Atomic per-key transitions. See docs/contract.md for mandatory adapter semantics.
 * Infrastructure failures throw StoreException, never a successful acquisition.
 */
interface StoreInterface
{
    public function acquire(Request $request, Policy $policy): Claim|InProgress|Unknown|Completed|Conflict;

    /** Extend an active lease using its original policy; false if expired or not owned. */
    public function renew(#[\SensitiveParameter] Claim $claim): bool;

    /** Record a definitive result, even after lease expiry, if still owned. */
    public function complete(#[\SensitiveParameter] Claim $claim, #[\SensitiveParameter] string $payload): bool;

    /** Record uncertainty without permitting another execution. */
    public function markUnknown(#[\SensitiveParameter] Claim $claim): bool;

    /** Permit retry ONLY when the caller can prove no effects occurred and none can still occur. */
    public function abandon(#[\SensitiveParameter] Claim $claim): bool;
}
