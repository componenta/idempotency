<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

final class UncertainExecutionException extends \RuntimeException
{
    public function __construct(
        public readonly Attempt $attempt,
        \Throwable $cause,
        public readonly ?\Throwable $recordingFailure = null,
    ) {
        parent::__construct('Execution outcome or its recording is uncertain; do not blindly retry.', 0, $cause);
    }
}
