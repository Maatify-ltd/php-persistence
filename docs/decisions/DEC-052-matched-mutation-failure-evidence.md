# DEC-052 — Exact failure evidence for the bound matched identity attempt

- **Decision ID:** `DEC-052`
- **Title:** Exact failure evidence for the bound matched identity attempt
- **Status:** `ACTIVE`
- **Date:** `2026-12-07`
- **Decision Authority:** The S1-U2 assignment "Exact failure evidence & E1" of [#132](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7469848654), under the approved design of [DEC-051](./DEC-051-bound-matched-identity-attempt.md).
- **Scope / Concern:** S1-U2 only. Public inventory: `PdoMatchedMutationOwner::failureOf()`, `Transaction\DTO\MatchedMutationFailureEvidenceDTO`, `Transaction\Enum\MatchedMutationFailureSourceEnum` and `Transaction\Enum\MatchedMutationFailureSiteEnum`. Internal, not public API: the per-operation `Transaction\Repository\MatchedMutationFailureRecorder` and its use in the matched engine and driver. The unbound `PdoSafeMatchedMutationAttempt` is unchanged: it keeps its existing coarse receipt evidence and gains no precise recorder or `failureOf`. It specifies nothing of S1-U3 or S1-U4.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference, optional bound matched identity mutation](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#optional-bound-matched-identity-mutation-unreleased). [DEC-051](./DEC-051-bound-matched-identity-attempt.md) remains `ACTIVE` and owns the attempt, owner, registry and gate.

## Context

A caller that catches the first `Throwable` of a bound attempt cannot tell from the Throwable alone where in the operation it arose, whether the library or the driver produced it, or whether it is a duplicate key on the intended UPDATE. Guessing from a message or from a `PDOException` code is unsafe: a Host warning handler, a different statement or session drift can produce the same code.

## Decision

1. Add `PdoMatchedMutationOwner::failureOf(PdoBoundMatchedMutationAttempt $attempt, Throwable $failure): ?MatchedMutationFailureEvidenceDTO`. It returns evidence only for the exact first `Throwable` of the first completed invocation of an attempt issued by this owner. A foreign, unrun, repeated, wrapped, translated or different Throwable, and an attempt whose invocation produced no Throwable, return `null`. It performs no I/O, is historical, and keeps answering after cleanup, retirement, stop and connection collection.
2. The DTO is final readonly with public promoted fields in this order: `source`, `site`, `preCallErrorMode`, `sqlState`, `driverCode`, `verifiedTargetExecuteDuplicate`, `settlement`. `settlement` is the same object as `$attempt->settlement()`. The enums are string-backed; the site enum has the 35 approved cases, with UPPER_SNAKE_CASE values. An unissued owner throws the lifecycle refusal; an attempt that is unissued, unrun, still running or of another owner returns `null`.
3. `source` is proven at the actual origin: `LibraryDetected` (the library created the Throwable), `DriverReturnedFailure` (a verified false return of a driver call), `ExternalCallThrew` (the exact Throwable thrown by a driver or Host call) and `Unattributed` (origin not proven). `site` is the exact site of the first failure (`null` only for `Unattributed`); the coarse stage stays on the receipt. A Throwable that is not the first recorded one is never attributed. A fetch that returned false is a driver failure only when the driver reported a well formed SQLSTATE outside the success, warning and no-data classes (`00`, `01`, `02`); a missing, malformed or such status code is a library refusal at the `*Validation` site.
4. **E1.** `verifiedTargetExecuteDuplicate` is true only when the intended UPDATE execute returned false with fresh statement evidence `23000`/`1062` (under any error mode), or when the pre-call `PDO::ATTR_ERRMODE`, read immediately before the intended execute (bound path only, between two authority checks and before the dispatch marker), was `ERRMODE_EXCEPTION` and the thrown `PDOException` `errorInfo` matches fresh same-handle evidence `23000`/`1062` with no drift. Authority must still be current when the proof completes, otherwise the flag and the codes stay absent. An unknown pre-call mode excludes the thrown path only. The proof is narrow: the exact admitted `PDO` or `Pdo\Mysql` object with the default statement class, the freshly prepared intended UPDATE with its typed bindings, the current lease and the existing Host noninterference contract; it is no guarantee against an arbitrary handler, a raw alias or asynchronous interference. A Throwable under warning or silent mode, a mismatch, an unknown mode, any other code and a counted diagnostic are false; false means not verified, never proof of absence. A verified false field is a fact about this invocation only; it is not authority, not a retry or cleanup permission and not a domain conversion.
5. SQLSTATE and driver code are kept only as a verified pair and never fabricated. The raw Throwable may carry sensitive driver text; the evidence copies none of it.
6. Evidence is not authority: it grants no lease, clearance or cleanup, and does not change the receipt, the disposition or the handoff of DEC-051.

## Consequences

- **Public Contract Evolution:** `NON_BREAKING` target. The additions (one method, one DTO, two enums) are absent from `1.1.0`; no published signature, receipt, enum, DTO, exception or serialized form changes and no JSON shape is added. The classification rests on the pull request evidence, the unchanged historical tests and CI, then Fresh Full Lead Review and Owner acceptance.
- No release, tag, version, DEP entry, standards or CI change. S1-U3 and S1-U4 stay design only.
- The recorder holds the Throwable weakly and compares identity at read time; the attempt keeps its own first Throwable as in DEC-051.
