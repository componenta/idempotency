# Componenta Idempotency

Independent PHP 8.4+ core for duplicate suppression, result replay and conservative
recovery. No HTTP, CQRS, queue, database or container dependencies. PSR-20 is the
only runtime package dependency. The bundled MemoryStore is a reference/test
implementation, not a durable or multi-process production store.

## Usage

```php
use Componenta\Idempotency\{Executor, MemoryStore, Policy, Request};

// $clock implements Psr\Clock\ClockInterface.
$executor = new Executor(new MemoryStore($clock), new Policy(30, 86400));
$request = Request::fromPayload('tenant:42:orders:create', 'client-key', $canonicalBytes);
$result = $executor->execute($request, fn (): string => $service->createEncodedOrder());
```

The first successful call records the exact result bytes. Subsequent calls with
identical scope, key and fingerprint replay them until retention expires. A
conflicting fingerprint, active execution or unknown outcome throws
`ExecutionBlockedException`, whose `reason` distinguishes these cases.
`UncertainExecutionException` means execution began but its result or recording
could not be confirmed. It preserves the cause and any failure recording uncertainty.
No automatic retry follows an arbitrary exception or an expired lease.

Low-level clients use `StoreInterface` to acquire, renew, complete, mark uncertain,
or abandon a claim. Abandon only after proving no side effects happened or can
still happen. The optional `RecoveryStoreInterface` is an operator-facing port,
not an HTTP-facing service. Its `inspect()` observes a retained operation without
acquiring ownership; it can report a retryable record or absence.
`UnknownAttemptProviderInterface` is an optional paginated discovery port for
operator reconciliation after crashes, including expired active leases. Pass
the last returned attempt's request as the cursor for the next page. Discovery
never grants ownership or authorizes retry. `PrunableStoreInterface` deletes
expired terminal records, never unresolved ones. See the [normative contract](docs/contract.md).

The caller authenticates and authorizes before acquisition and replay, scopes
keys by tenant/principal and operation, and supplies a stable fingerprint over
all semantically relevant input. Use a canonical encoding or an application-owned
HMAC for sensitive low-entropy inputs. The core treats results as opaque byte
strings; encoding and confidentiality are application responsibilities. MemoryStore
limits retained result bytes to 64 MiB by default, configurable via
`maxStoredPayloadBytes`. It fails closed rather than evicting live records.

## Guarantees and limits

A lease is an observation deadline, not permission to steal execution. Expired
active records become unknown and are retained until authoritative resolution.
Stale owners cannot settle a later attempt. A definitive late owner can complete
its own still-unresolved attempt. An administrator may resolve an unknown record
only after confirming the outcome; retryable resolution also requires quiescence
or effective fencing of the original execution.

This is not exactly-once execution. A crash between an external side effect and
recording its outcome cannot be resolved by this library alone. Use a provider's
own idempotency key, a transaction with the domain write, unique constraints or
an outbox as appropriate. Do not use volatile or evicting storage for critical
operations. MemoryStore loses all history when its instance/process ends.

## Development

```sh
composer install
composer test
composer analyse
# With Infection 0.35.14 and PCOV or Xdebug installed:
infection --no-interaction
# Same behavioral scenarios without installing development dependencies:
php tests/run.php
```

CI runs the independent state-transition matrix, PHPStan, line coverage,
mutation testing (all default Infection mutators across `src/`), and Xdebug
branch/path coverage in separate jobs. The mutation job first verifies a known
killed and a known surviving mutant; it fails if the runner misclassifies
those controls. Full MSI and covered MSI must each be at least 90%. The four
independently reproduced nonterminating binary-search mutants may time out;
timeouts remain escaped, not killed. No source exclusions are configured.

[Research and design rationale](docs/research.md).
