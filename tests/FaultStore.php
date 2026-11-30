<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Tests;

use Componenta\Idempotency\{Claim, Completed, Conflict, InProgress, Policy, Request, StoreException, StoreInterface, Unknown};

final class FaultStore implements StoreInterface
{
    public bool $failAcquire = false;
    public bool $failAfterAcquisition = false;
    public bool $failAfterCompletion = false;
    public bool $failMarkUnknown = false;
    public bool $rejectMarkUnknown = false;
    public bool $rejectCompletion = false;

    public function __construct(private readonly StoreInterface $inner) {}

    public function acquire(Request $request, Policy $policy): Claim|InProgress|Unknown|Completed|Conflict
    {
        if ($this->failAcquire) {
            throw new StoreException('Acquisition unavailable.');
        }
        $result = $this->inner->acquire($request, $policy);
        if ($this->failAfterAcquisition) {
            throw new StoreException('Acquisition acknowledgement lost.');
        }
        return $result;
    }

    public function renew(Claim $claim): bool
    {
        return $this->inner->renew($claim);
    }

    public function complete(Claim $claim, string $payload): bool
    {
        if ($this->rejectCompletion) {
            return false;
        }
        $result = $this->inner->complete($claim, $payload);
        if ($this->failAfterCompletion) {
            throw new StoreException('Completion acknowledgement lost.');
        }
        return $result;
    }

    public function markUnknown(Claim $claim): bool
    {
        if ($this->failMarkUnknown) {
            throw new StoreException('Unable to record uncertainty.');
        }
        return !$this->rejectMarkUnknown && $this->inner->markUnknown($claim);
    }

    public function abandon(Claim $claim): bool
    {
        return $this->inner->abandon($claim);
    }
}
