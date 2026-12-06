# DEC-047 — Guarded non-strict matched mutation

- **Decision ID:** `DEC-047`
- **Title:** Guarded non-strict matched mutation
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-05`
- **Decision Authority:** The Project Owner's compatibility constraint and the Technical Lead's [approved D1-R3 design](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7442877310) and [bounded implementation assignment](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7442901453).
- **Scope / Concern:** D1 only: one additive opt-in factory for identity-based matched mutation on an otherwise eligible non-strict session.
- **Supersedes:** —
- **Superseded By:** [DEC-049](./DEC-049-matched-mutation-lifecycle-refusals.md)
- **Canonical Contract / Current Owner:** [Package Reference, guarded non-strict matched identity mutation](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#guarded-non-strict-matched-identity-mutation-unreleased). [DEC-037](DEC-037-safe-matched-mutation.md) and [DEC-045](DEC-045-matched-mutation-by-complete-identity.md) remain `ACTIVE`.

## Context

The existing attempts require a strict SQL mode. Supporting an otherwise eligible non-strict Host must be deliberate and must preserve published callers, strict-session execution, error precedence, ownership and settlement. D1's approved mechanism uses original-mode execution and an immediate count of diagnostics, rather than changing the session, adding statement hints or classifying individual messages.

## Decision

1. Add only `PdoSafeMatchedMutationAttempt::withGuardedNonStrict(): self` to the public runtime surface. Each call returns a fresh one-shot attempt. It opts in only `runByIdentity()`. Default construction and legacy `run()` remain strict-only, even on a factory-selected attempt. Every other eligibility rule stays unchanged.
2. Reuse the existing target, driver, execution, claim and savepoint machinery. A strict session keeps its published path, without diagnostic SQL. A successful empty locked read settles absence without preparing or executing diagnostic SQL.
3. On a non-strict matched path, precreate constant `SHOW COUNT(*) WARNINGS` before preparing the ordinary original-mode UPDATE, hold both statements alive through capture, execute the UPDATE once and validate row count 0 or 1. Confirm its cursor release, then execute the diagnostic before confirmation or any other SQL. Require exactly one nonnegative lossless integer count, confirmed EOF and confirmed diagnostic cursor release. Accept only zero. No detail reads, subtraction or whitelist are permitted.
4. Use the existing MatchedMutationExecutionException at Update for a library-detected nonzero/malformed count or unacknowledged diagnostic return; when the first failure is a genuine diagnostic driver/Host Throwable, it escapes unchanged. A later cleanup failure never replaces that first failure. A count alone creates no SQLSTATE or driver code. Preserve first Throwable identity and genuine driver evidence under the existing rules. After dispatch the effect is unknown until proven settlement. Recovery uses the existing R3 cursor, transport and session prerequisites; otherwise retain the claim and require discard, without blind cleanup or replay.
5. Do not change SQL mode, session settings, attributes, constructors, named parameters, defaults, enums, receipts, JSON or published exception behavior. The Host still owns schema, domain and storage validity. Zero diagnostics is not strict-mode equivalence or a lossless-storage proof: legitimate counted diagnostics fail too, and `sql_notes=0` can hide notes.

## Rationale

The explicit factory confines the new refusal and success semantics to opted-in identity calls. Precreation avoids a preparation round trip overwriting the workload's diagnostics, while the same driver and settlement engine preserve the ownership and first-error contract. Counting even legitimate diagnostics is a deliberate limitation of D1, not an input classifier.

## Consequences

- **Public Contract Evolution:** target classification `NON_BREAKING`, additive relative to published `1.0.0` and `1.1.0`. Final acceptance requires the complete checks, Fresh Full Lead Re-Review and Owner acceptance; this decision allocates no version and claims no release qualification.
- [Verification inventory](../architecture/GUARDED_NON_STRICT_MATCHED_MUTATION_VERIFICATION.md) maps the new path and continuing contracts to focused and existing tests. The [runnable example](../../examples/guarded_non_strict_matched_identity_usage.php) covers Basic and Professional use with receipt consumption before later SQL.
- D2, D3, consumer adoption, lifting a HOLD, release and merge remain outside this authorization. The implementation PR remains Draft for fresh review.
