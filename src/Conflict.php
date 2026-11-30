<?php
declare(strict_types=1);

namespace Componenta\Idempotency;

enum Conflict
{
    case FingerprintMismatch;
}
