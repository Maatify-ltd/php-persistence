# DEC-037 — Safe matched mutation on a qualified Host connection

- **Decision ID:** DEC-037
- **Status:** ACTIVE
- **Date:** 2026-11-28
- **Decision Authority:** Project Owner. [Contract approval and execution authorization](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7242807397).
- **Scope / Concern:** Optional single-identity UPDATE on an eligible MySQL or MariaDB PDO, with explicit Owned and JoinHost modes and one settlement per attempt.
- **Canonical Contract / Current Owner:** [Package Reference §3.2](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#32-transaction-capability--maatifyphppersistencetransaction) and [§5.2.3](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#523-safe-matched-mutation).
- **Supersedes:** —
- **Superseded By:** —

## Context

An UPDATE that matched no row followed by a locking existence read can report success for a row inserted in between. The race is possible under autocommit or READ COMMITTED even with found-row counting. A zero affected-row count alone cannot distinguish an unmatched target from an unchanged matching row. LanguageCore identified seven uses of the same mechanism. Its current Host connection factory and outer transaction and fallback lock policies require separate qualification before adoption. [Architecture review](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7237776489) · [R3 review](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7242788670).

## Decision

1. Expose one opt-in Transaction operation that locks and validates a unique positive integer identity, then writes at most one row through an UPDATE generated from the same qualified target. Approved writable columns and values belong to the Host. A matched, accepted unchanged write returns true. False requires a successful empty locking read and confirmed settlement. This decision does not authorize a general query builder, CAS, or ownership of the Host schema.
2. The caller selects Owned on a confirmed idle autocommit-enabled connection, or JoinHost on a confirmed active transaction explicitly begun by the Host. JoinHost uses an operation-local savepoint and leaves outer completion to the Host. The supported connection profile and the per-attempt proof of operation, transaction and resource state follow [R3](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7242726875) and its binding [review](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7242788670).
3. Reserve the PDO for the duration of the attempt, publish the settlement before release, and retain the claim on retirement. Preserve the first throwable and capture driver diagnostics on a false return before cleanup. The Host must consume the disposition before any subsequent SQL, including outer transaction or named-lock cleanup. No automatic fallback, replay, takeover or driver reconfiguration is authorized.
4. Share existing internal control, claim and savepoint primitives without changing the published Transaction runners or the Protected and C2 contracts. The package topology and SQL placement follow [DEC-010](DEC-010-package-topology-multi-capability.md) and [DEC-011](DEC-011-responsibility-placement-and-savepoint-helper.md).

## Consequences

Eligible callers incur a locking read and, on match, one UPDATE, plus the required probes and transaction control. JoinHost can retain locks until the caller ends its transaction. Resource retirement reports the need to isolate the connection, not proof of rollback or authority to replay work. Test the capability on the approved engine matrix and an installed-production consumer fixture, including failure and isolation of the outer owner. The first consumer's migration, release qualification, and publication require their own decisions.
