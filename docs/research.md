# Research and design decisions

- [AWS Builders' Library: Making retries safe with idempotent APIs](https://aws.amazon.com/builders-library/making-retries-safe-with-idempotent-APIs/): caller-supplied identity, changed-intent detection, semantic replay, retention and atomic domain effects. Adopt explicit scoped identity and fingerprint; do not claim atomic external side effects.
- [AWS Lambda Powertools idempotency](https://docs.aws.amazon.com/powertools/python/latest/utilities/idempotency/): conditional persistence, replay, in-flight expiry and payload validation. Deliberately reject automatic takeover of an expired in-flight operation; execution may have committed external effects.
- [IETF Idempotency-Key draft](https://datatracker.ietf.org/doc/html/draft-ietf-httpapi-idempotency-key-header): fingerprint mismatch, conflicting concurrent requests, published retention. It is a draft and HTTP mapping is deferred to a separate integration.
- [shamanzpua/idempotency-engine](https://github.com/shamanzpua/idempotency-engine): PHP-specific atomic claim and ownership tokens. Unlike that library's reclaimable expired records, this core retains unresolved attempts.
- [PSR-20](https://www.php-fig.org/psr/psr-20/): reuse the standard clock contract rather than invent a new one.

One cohesive StoreInterface is the atomic execution port; privileged recovery and
cleanup are separate capabilities because ordinary consumers need neither. Value
objects and result variants are concrete immutable types. Executor is a concrete
orchestrator, not an extra interface; backend selection is via StoreInterface.
No serializer, retry policy, polling, HTTP middleware, DI provider or database
adapter is part of this core. Results are bytes rather than arbitrary PHP objects,
so the first response and replay cannot diverge through implicit serialization.

Initial tests were designed against public behavior and run test-first in local
PHP 8.4.24. The standalone runner is useful when Composer is unavailable;
PHPUnit consumes the same cases in CI. The CI workflow runs these cases and the state-transition matrix on PHP 8.4 and
8.5, with static analysis and separate line, branch/path and mutation reports.
These checks do not establish multi-process safety or production durability.
