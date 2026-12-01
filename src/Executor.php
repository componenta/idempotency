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
    public function execute(Request $request, #[\SensitiveParameter] callable $operation): string
    {
        $acquisition = $this->store->acquire($request, $this->policy);
        if ($acquisition instanceof Completed) {
            return $acquisition->payload;
        }
        if (!$acquisition instanceof Claim) {
            throw new ExecutionBlockedException($acquisition);
        }
        try {
            $payload = self::invoke($operation);
        } catch (\Throwable $cause) {
            throw new UncertainExecutionException(
                $acquisition->attempt,
                $cause,
                $this->recordUncertainty($acquisition, true),
            );
        }
        try {
            if (!$this->store->complete($acquisition, $payload)) {
                throw new StoreException('Completion transition rejected.');
            }
        } catch (\Throwable $cause) {
            // The write may have committed. Only a still-owned unresolved attempt may change.
            throw new UncertainExecutionException(
                $acquisition->attempt,
                $cause,
                $this->recordUncertainty($acquisition, false),
            );
        }
        return $payload;
    }

    /** @param callable(): mixed $operation */
    private static function invoke(#[\SensitiveParameter] callable $operation): string
    {
        $payload = $operation();
        if (!is_string($payload)) {
            throw new \UnexpectedValueException('Operation must return a byte string.');
        }
        return $payload;
    }

    private function recordUncertainty(#[\SensitiveParameter] Claim $claim, bool $reportRejection): ?\Throwable
    {
        try {
            if (!$this->store->markUnknown($claim) && $reportRejection) {
                return new StoreException('Uncertainty transition rejected.');
            }
        } catch (\Throwable $failure) {
            return $failure;
        }
        return null;
    }
}
