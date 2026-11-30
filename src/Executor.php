<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final readonly class Executor
{
    public function __construct(private StoreInterface $store, private Policy $policy) {}

    /**
     * @param callable(): string $operation Return the exact bytes to replay.
     * @throws StoreException Acquisition failed; operation was not invoked.
     * @throws ExecutionBlockedException Operation was not invoked.
     * @throws UncertainExecutionException Operation was invoked; outcome may be committed.
     */
    public function execute(Request $request, callable $operation): string
    {
        $acquisition = $this->store->acquire($request, $this->policy);
        if ($acquisition instanceof Completed) {
            return $acquisition->payload;
        }
        if (!$acquisition instanceof Claim) {
            throw new ExecutionBlockedException($acquisition);
        }
        try {
            $payload = $operation();
            if (!is_string($payload)) {
                throw new \UnexpectedValueException('Operation must return a byte string.');
            }
        } catch (\Throwable $cause) {
            $recordingFailure = null;
            try {
                if (!$this->store->markUnknown($acquisition)) {
                    throw new StoreException('Uncertainty transition rejected.');
                }
            } catch (\Throwable $failure) {
                $recordingFailure = $failure;
            }
            throw new UncertainExecutionException($acquisition->attempt, $cause, $recordingFailure);
        }
        try {
            if (!$this->store->complete($acquisition, $payload)) {
                throw new StoreException('Completion transition rejected.');
            }
        } catch (\Throwable $cause) {
            // A write may have committed; never erase or replace the record here.
            throw new UncertainExecutionException($acquisition->attempt, $cause);
        }
        return $payload;
    }
}
