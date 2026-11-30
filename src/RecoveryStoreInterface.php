<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

/** Privileged reconciliation; authorization and proof of outcome are application responsibilities. */
interface RecoveryStoreInterface
{
    /** Observe the current record without acquiring ownership. Null means no retained record. */
    public function inspect(Request $request): InProgress|Unknown|Completed|Conflict|Retryable|null;

    /** Resolve the exact unknown attempt to a definitive result; false if no longer current/unknown. */
    public function resolveCompleted(Attempt $attempt, #[\SensitiveParameter] string $payload): bool;

    /** Resolve ONLY after proving absence of effects and quiescence of the previous execution. */
    public function resolveRetryable(Attempt $attempt): bool;
}
