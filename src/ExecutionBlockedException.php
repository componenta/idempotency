<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final class ExecutionBlockedException extends \RuntimeException
{
    public function __construct(public readonly InProgress|Unknown|Conflict $reason)
    {
        parent::__construct(match (true) {
            $reason instanceof InProgress => 'Operation is in progress.',
            $reason instanceof Unknown => 'Operation outcome is unknown; reconciliation required.',
            default => 'Idempotency key was reused with a different fingerprint.',
        });
    }
}
