# DEC-045 — Matched mutation by complete unique identity

- **Decision ID:** `DEC-045`
- **Title:** Matched mutation by complete unique identity
- **Status:** `ACTIVE`
- **Date:** `2026-12-01`
- **Decision Authority:** The Project Owner approved the corrected direction and its bounded contract, and the Technical Lead issued the execution authorization, in [Issue #123](https://github.com/Maatify-ltd/php-persistence/issues/123#issuecomment-7316582217), after the [design challenge R2](https://github.com/Maatify-ltd/php-persistence/issues/123#issuecomment-7316238711) and the [Lead's final disposition](https://github.com/Maatify-ltd/php-persistence/issues/123#issuecomment-7316372598).
- **Scope / Concern:** An additive generalization of Safe Matched Mutation from one positive integer key to a complete unique identity of one or several columns, with automatic or explicit ownership, inside the Transaction capability.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference, Safe Matched Mutation by complete unique identity](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#safe-matched-mutation-by-complete-unique-identity--unreleased). [DEC-037](DEC-037-safe-matched-mutation.md) stays `ACTIVE` for its published contract.

## Context

[DEC-037](DEC-037-safe-matched-mutation.md) covers an UPDATE by one positive integer key. Consumers whose identity is a code, a UUID, a binary key, a large integer or a composite such as tenant and code kept a local two-statement path, an UPDATE followed by an existence read, which cannot tell a matched row from one inserted in between. [Issue #123](https://github.com/Maatify-ltd/php-persistence/issues/123) asked for a shared capability. The [study](https://github.com/Maatify-ltd/php-persistence/issues/123#issuecomment-7315157839) showed the mechanism is independent of the key's shape, and [R2](https://github.com/Maatify-ltd/php-persistence/issues/123#issuecomment-7316238711) corrected its identity semantics: the guarantee is one proven identity, one locked target, at most one UPDATE, not an integer or composite rule, and equality must follow the declared domain, never a PHP value or an accidental engine coercion.

## Decision

1. Add `PdoSafeMatchedMutationAttempt::runByIdentity()`, a reusable final readonly `SafeMatchedIdentityMutationPlan` and a final readonly `MatchedMutationIdentityDomain` with the factories `integer(min, max)`, `text()` and `binary()`. Keep the published plan, `run()`, enum, receipt, JSON and exception unchanged. Add no enum case.
2. One normalized internal target, built from the plan and the lossless values, produces the single predicate that the locking read and the UPDATE both use. The existing driver, execution, claim and savepoint owner are reused. There is no second executor, state machine, checkout or composite-only path.
3. Integer identities are exact SQL integers over a closed declared range inside the BIGINT envelope, given as an int or a canonical decimal string, never a float. Text identities follow the column's own equality, collation and encoding and are never coerced to numbers or byte-compared in PHP. Binary identities are byte-exact, bound as hexadecimal text so no byte depends on the connection character set. The Host reviews and guarantees its schema: the column types, a complete unique key over exactly the declared NOT NULL columns, and the collation and encoding. The library does not introspect or certify the schema at runtime. It verifies the locked row and refuses a contradiction that the fetch can show before any UPDATE: a missing or extra row, an integer whose canonical value differs from the requested one, binary bytes that differ, or a text value that is not a string. A fetch cannot prove the column type or the unique key, so a schema that contradicts the declared domain without such a symptom is outside the guarantee. For example, under `PDO::ATTR_STRINGIFY_FETCHES` a numeric column read through a text domain returns a string and is not detected.
4. An omitted ownership on the new entry point selects Owned for a stable idle session with autocommit enabled and JoinHost for a stable active Host transaction, from state observed before and after the fully released probes, after the claim and before any transaction control. A changed or unknown state, idle with autocommit off, or an explicit mode that does not match is refused. There is never a fallback from one mode to the other.
5. The new entry point admits every native or emulated and buffered or unbuffered combination with the existing Exception, Silent and Warning modes, each qualified by real-database evidence. The published integer path keeps its native buffered requirement, its refusals and its admission order and probe sequence. The stability requirement of item 4 applies to the new entry point only, in both its automatic and explicit modes.
6. No claim is made for a nullable identity, an exact decimal or temporal identity, a prefix or expression key, an upsert, a conditional update or a multi-row mutation. They are not rejected as a principle and are added only when their equality, binding, uniqueness and locked-target invariants are established.
7. The identity and the assigned values are `#[SensitiveParameter]` through the plan, the normalized target, the driver and the execution, so they stay out of the arguments of the library's frames in exception traces. Receipts carry no values, SQL or raw driver text. No promise is made about driver messages, the Host's own frames or introspection outside the contract.

## Rationale

Eligibility-shaped consumers need the same guarantee that DEC-037 gives an integer key, without a surrogate lookup that is not equivalent (a non-locking lookup reports a re-created identity as missing) and without each consumer rebuilding the lock-then-update protocol. Sharing the one execution keeps the receipt and disposition contract identical. Binding by declared domain closes the coercion hazards that a bare PHP value cannot (an integer column compared with a text value, large integers near 2^53 and above `PHP_INT_MAX`).

## Consequences

- **Classification (Public Contract Evolution):** `NON_BREAKING`, additive. No published signature, parameter name, default, return type, enum case, receipt field or observable refusal of the integer path changes, and the new types are new names. No release version is allocated by this decision.
- A JoinHost `true` is pending in the Host's transaction and not durable. Automatic ownership is an explicit opt-in contract of the new entry point and does not discover who owns the transaction; the Host's serialized use, authority and effective settings remain its prerequisites.
- Evidence: unit, regression and real MySQL and MariaDB integration tests on every driver mode, the exact boundaries, the domains, the concurrent windows and the error modes, a runnable Basic and Professional example, and a clean installed Composer consumer. Eligibility's own adoption is a separate decision of that package; E1 in Eligibility has its own decision.
- This decision carries no release, merge, consumer adoption or HOLD-lift authority.
