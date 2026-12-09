# DEC-055 — Bound matched integer lookup

- **Decision ID:** `DEC-055`
- **Title:** Bound matched integer lookup
- **Status:** `ACTIVE`
- **Date:** `2026-12-09`
- **Decision Authority:** The STOP-2 Owner design approval and bounded implementation assignment of [#132](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7548101650), after the scratch-only binding and comparison evidence of [STOP-2-R1](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7546836313) and the policy clarification of [STOP-2-R2](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7547739082).
- **Scope / Concern:** STOP-2 only, as implemented. Public inventory: one additive method of the final `Transaction\Repository\PdoBoundMatchedMutationAttempt`, `runByIntegerLookup(PDO $pdo, SafeMatchedIdentityMutationPlan $plan, mixed $identity, array $assignments, ?MatchedMutationOwnershipEnum $ownership = null): bool`, with the same parameters, `#[SensitiveParameter]` carriers and result type as `runByIdentity()`. Internal only: `SafeMatchedIdentityMutationPlan::normalizeIntegerLookup()` (`@internal`) and the `MatchedMutationTarget::outsideDeclaredRange()` marker.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference, optional bound matched identity mutation](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#optional-bound-matched-identity-mutation-unreleased) · [DEC-051](./DEC-051-bound-matched-identity-attempt.md) · [DEC-045](./DEC-045-matched-mutation-by-complete-identity.md)

## Context

A Host that receives an integer identifier from outside (a route, a message) cannot always know that it lies inside the declared physical range of its key column. `runByIdentity()` refuses such a value at admission with `InvalidTransactionConfigurationException`, which is the correct answer for a caller that owns the value but forces every lookup-shaped caller to pre-validate the range itself or to treat a refusal as an absence. The STOP-2-R1 evidence showed, on MySQL 8.4.13 and MariaDB 11.4.14 in every native/emulated, buffered/unbuffered, error-mode and SQL-mode combination, that the existing locking read with the existing lossless typed binding returns an empty, confirmed result for a value outside a narrower column's range, and that a column wider than declared can return a row the declaration says cannot exist.

## Decision

1. `runByIntegerLookup()` is the same one-shot matched window as `runByIdentity()`. Both public methods delegate to one private invocation of the attempt: the consumed one-shot state, the authority and admission order, the lease, the gate, the recorder, the settlement and the terminal handoff are shared. A call of either after the first, in any order, is refused as a repeat with `TransactionLifecycleException` and leaves the first receipt and evidence unchanged.
2. Only a plan with exactly one integer identity column qualifies; a composite, text or binary plan is refused with `InvalidTransactionConfigurationException` at admission validation, before any connection access. The identity is a scalar or the exact one-column map, and its value must be a canonical integer (an `int`, or a decimal string without sign, padding, exponent or whitespace, `-0` excluded) inside the BIGINT envelope from `-9223372036854775808` to `18446744073709551615`. Anything else is refused the same way and never coerced.
3. The plan's declared range is not changed and no positivity or other rule is added. The out-of-range flag is computed from the plan's own declared domain at normalization; the caller never chooses it and the plan, the domain and their factories carry no new field.
4. Inside the declared range the lookup builds exactly the target of `runByIdentity()`: the same SQL, binding, proof and results.
5. Outside the declared range but inside the envelope, the same admission, lease and window run and the same actual locking `SELECT … FOR UPDATE` is sent with the same predicate and the same lossless typed binding (the canonical value as an integer parameter when it is exactly a native PHP `int`, otherwise as the canonical text). The library does not introspect the schema and never decides an absence without that read. An empty read with confirmed end of results is the ordinary absence: `false`, no UPDATE, and the existing settlement (Basic or Basic scope `NoMatch`/`RolledBack`/`IdleConfirmed`; a root child or subordinate scope operation `NoMatch`/`HostActive`/`HostActiveConfirmed`).
6. Outside the declared range any returned row, even one carrying the exact canonical value, contradicts the Host-reviewed schema and is refused before any UPDATE with the existing `MatchedMutationExecutionException` at the `Read` stage. Its evidence is the library's own detection at the existing target read validation (`LibraryDetected`, `TargetReadValidation`, no SQLSTATE or driver code, E1 false) and the existing recovery settles the window. No failure is caught and turned into `false`.
7. No new public type, enum case, exception, engine, registry or owner state; `MatchedMutationDriver` and `MatchedMutationExecution` are unchanged.

## Consequences

- **Public Contract Evolution:** `NON_BREAKING` target. One method is added to a final class that is absent from `1.1.0`; no published signature, default, receipt, DTO, enum, exception or serialization behavior changes, and `runByIdentity()` keeps its admission refusal of an out-of-range value. The classification rests on the pull request evidence, the unchanged historical tests and CI, then Lead review and Owner acceptance.
- A schema wider than its declaration is surfaced as a failure, never as a match. A schema narrower than its declaration is the Host's review error and is not detected.
- The STOP-2-R1 binding evidence was gathered on 64-bit PHP; on a 32-bit PHP build an envelope value beyond the native integer range is bound as text by the same rule. Supplemental 32-bit evidence is reported in the pull request, not claimed here.
- No release, tag, version, DEP entry, dependency, standards or CI change. LanguageCore, Pagination and Ordering, #135 and STOP-1 are untouched.
