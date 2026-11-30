<?php
declare(strict_types=1);

namespace Componenta\Idempotency\Internal;

/** @internal */
enum State
{
    case Active;
    case Unknown;
    case Completed;
    case Retryable;
}
