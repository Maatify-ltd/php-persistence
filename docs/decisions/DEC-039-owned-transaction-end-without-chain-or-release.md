# DEC-039 — End package-owned transactions without chain or release

- **Decision ID:** `DEC-039`
- **Status:** `ACTIVE`
- **Date:** `2026-11-29`
- **Decision Authority:** Project Owner. [Approval recorded in Issue #118](https://github.com/Maatify-ltd/php-persistence/issues/118#issuecomment-7260829477).
- **Scope / Concern:** How the package ends a transaction it owns on `pdo_mysql` through `PdoTransactionRunner`, `PdoSavepointTransactionRunner` and raw `ScopedOrderingManager` operations.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference §5.1](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#51-pdotransactionrunnerrun).

## Context

[Issue #118](https://github.com/Maatify-ltd/php-persistence/issues/118) showed that Stable `1.0.0` ends a package-owned transaction with `PDO::commit()` or `PDO::rollBack()`. On `pdo_mysql` these statements follow the session's `completion_type`. With `CHAIN`, the server starts a new transaction after the result, and the next runner call joins it as a caller transaction. With `RELEASE`, the server closes the session. In both cases the database outcome is settled, but the session is not left idle and usable. The B, C1 and Protected paths already end their transactions with `AND NO CHAIN NO RELEASE`.

## Decision

1. On a `pdo_mysql` connection, a package-owned transaction ends with `COMMIT AND NO CHAIN NO RELEASE` or `ROLLBACK AND NO CHAIN NO RELEASE`. This covers the commit, the rollback after a callback or commit failure, and the rollback that raw Ordering requires before a `false` result.
2. The package does not read, check or change `completion_type`. A session with `CHAIN` or `RELEASE` stays eligible, including when the callback changes the setting during the owned transaction.
3. If the driver already reports no active transaction when the commit is due, the package calls `PDO::commit()` and keeps that failure, as before. Other drivers keep `PDO::commit()` and `PDO::rollBack()`.
4. An unacknowledged control statement still raises `TransactionExecutionException`. A thrown control failure and the original callback throwable keep their identity. Deadlock replay, caller-owned participation and savepoint behavior are unchanged.

## Rationale

An explicit end settles the database outcome and leaves the same session idle in one statement, whatever the session default. It needs no extra round trip, covers a callback that changes the setting, and adds no new rejection to calls that worked before. Rejecting a non-default `completion_type` before the work was considered and not chosen, for these reasons. The change restores the expected end state of the published owned-transaction contract and changes no signature. It is classified as a bug fix under the [Public Contract Evolution Standard §4.3](../php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md).

## Consequences

A Host whose session uses `CHAIN` or `RELEASE` gets an idle, open session after a package-owned transaction. The Host still controls the session setting and every transaction it owns. Integration coverage verifies commit and rollback under all three values, the identity of the original throwable, and that a second owned call owns its own transaction. This decision carries no merge, release or consumer adoption authority.
