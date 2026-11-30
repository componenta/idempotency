# Normative adapter contract

## Identity and time

- `(scope, key)` is byte-exact and case-sensitive, each 1..255 bytes. It is not a
  concatenation without framing. The fingerprint is a 64-character lowercase
  hex SHA-256 (or application-owned HMAC-SHA-256) digest. Mismatch on any retained
  record returns Conflict without revealing the previous result or owner.
- `Policy` has positive integer lease and retention seconds. Each new claim
  captures its policy. Duplicates cannot shorten or extend it by passing another
  policy. A new retryable attempt captures a new policy.
- One authoritative time sample in integer Unix seconds per atomic operation;
  deadlines are exclusive (`now >= until` means expired). Second quantization may
  shorten the wall-clock interval by less than one second. Backends must not
  revive previously observed expiry on clock rollback. MemoryStore clamps time
  to the maximum observed value; a trustworthy clock is required. Large forward
  jumps can shorten retention. Checked integer addition; overflow fails closed.
- The 128-bit attempt ID and separate 256-bit ownership token are generated from
  a CSPRNG for each acquisition. Ownership is the matching request, attempt ID
  and token. Never expose tokens to request clients. Attempt references alone
  are not credentials; administrative authorization is mandatory. Store data and
  capabilities are trusted; no PHP serialization of claims or MemoryStore.

Request, Policy and Attempt validate their invariants on PHP deserialization.
This does not make PHP unserialize safe for untrusted data. Debug redaction is
not a security boundary: do not log credentials or sensitive result bytes.

## State machine

| Current | Operation | Result |
| --- | --- | --- |
| Absent or expired terminal | acquire | New Claim and Active record |
| Active, matching input | acquire | InProgress before deadline; otherwise Unknown |
| Unknown, matching input | acquire | Unknown, no acquisition |
| Completed, matching input | acquire | Completed with exact bytes and expiry |
| Retryable, matching input | acquire | New Claim with fresh credentials |
| Any retained, conflicting fingerprint | acquire | Conflict |
| Active owner before deadline | renew | Active; max(old deadline, now + original lease) |
| Active or Unknown owner | complete | Completed, retention begins now |
| Active or Unknown owner | markUnknown | Unknown, owner retained |
| Active or Unknown owner | abandon | Retryable, retention begins now |
| Unknown matching attempt | resolveCompleted | Completed, retention begins now |
| Unknown matching attempt | resolveRetryable | Retryable, retention begins now |

`RecoveryStoreInterface::inspect(request)` returns null for absence or an expired
terminal record, otherwise InProgress, Unknown, Completed, Conflict or Retryable.
It must not create a claim, consume a retry, extend a deadline or expose ownership
credentials. It may observe expiry just as acquisition does. A Retryable result
is advisory; a subsequent acquire still has to win atomically.

All owner mutations reject absent, terminal, stale or incorrect ownership with
false. Recovery requires the exact current Unknown attempt; a new attempt or a
terminal transition rejects the old reference. Expiry observation may materialize
Unknown or remove expired terminal records even on rejected operations. A
successful `markUnknown` is repeatable by its current owner. Unknown never has a
physical eviction TTL. Completion and abandonment remain possible after expiry
until another authorized terminal transition wins. The token must be invalidated
on every terminal transition. Retention for Completed and Retryable is measured
from that transition, not acquisition. After expiry, reuse (even with different
fingerprint) may execute again; callers must choose adequate retention.

## Atomicity and failure

All transitions must be linearizable per identity, including comparison, state
change and creation. No read/check/write sequence without transactional locking
or an atomic conditional operation. A rejected mutation has no effect except
expiry observation. `StoreException` denotes infrastructure failures; a thrown
write error does not prove rollback. A successful claim must be durable before
an external operation starts. A production backend must not silently lose live
records (including via eviction, TTL, asynchronous replication failover or
restore). If that cannot be guaranteed, its guarantee must be narrowed explicitly.

The store cannot prevent an already-running worker from causing external side
effects. Abandon or resolveRetryable requires authoritative proof of absence of
side effects and that the previous execution cannot cause any later. Completion
and resolveCompleted require a definitive result; they are not proof of external
execution by themselves. A reconciliation service must authorize callers, inspect
the authoritative external/domain state, and fence or stop old workers if needed.
No automatic takeover, even on timeout. No generic retry on handler error.

`Executor` never invokes the callback unless acquire returned Claim. It only
returns the result after acknowledged completion or replay. Exceptions/invalid
return from the handler trigger a best-effort markUnknown; failures are preserved.
An ambiguous completion also attempts markUnknown conditionally on the original
owner. A false result can mean that completion already committed or ownership was
otherwise lost; it cannot overwrite a terminal record. A thrown recording failure
is preserved. If the store remains unavailable, lease expiry still protects the
operation. No deletion, abandon or blind retry follows ambiguous completion.
The low-level API is available for heartbeat, verified no-effect failure, and
transaction-aware integration; Executor does not manage transactions.

`pruneExpired(limit)` removes at most limit Completed/Retryable expired records,
not Active or Unknown. MemoryStore can scan the whole bounded map, has a fixed
record capacity (default 10,000) and a total retained payload byte capacity
(default 64 MiB; zero allows only empty results). Both fail closed rather than
evict records. A byte-limit rejection does not settle a claim; expired payload
bytes are reclaimed by observation or pruning. This is a logical byte budget,
not a PHP process memory limit; record overhead and caller-held copies are extra.
MemoryStore does not support sharing across processes or threads. All its state is
owned by the instance. Its clock callback is evaluated before reading mutable
records; no suspension or application callbacks occur during transitions.

Future adapters must run equivalent contract scenarios plus real concurrent
process, crash, lost acknowledgement, transaction and persistence tests. Do not
claim production durability or exactly-once behavior from MemoryStore tests.
