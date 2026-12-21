# DEC-039 — End package-owned transactions without chain or release

- **Decision ID:** `DEC-039`
- **Status:** `ACTIVE`
- **Date:** `2026-11-29`
- **Decision Authority:** Project Owner. [Approval recorded in Issue #118](https://github.com/Maatify-ltd/php-persistence/issues/118#issuecomment-7260829477). [Narrowing to native `PDO` and `Pdo\Mysql` confirmed](https://github.com/Maatify-ltd/php-persistence/issues/118#issuecomment-7262637207).
- **Scope / Concern:** How the package ends a transaction it owns on a native `PDO` or `Pdo\Mysql` connection with the `mysql` driver through `PdoTransactionRunner`, `PdoSavepointTransactionRunner` and raw `ScopedOrderingManager` operations.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference §5.1](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#51-pdotransactionrunnerrun).

## Context

[Issue #118](https://github.com/Maatify-ltd/php-persistence/issues/118) showed that Stable `1.0.0` ends a package-owned transaction with `PDO::commit()` or `PDO::rollBack()`. On `pdo_mysql` these statements follow the session's `completion_type`. With `CHAIN`, the server starts a new transaction after the result, and the next runner call joins it as a caller transaction. With `RELEASE`, the server closes the session. In both cases the database outcome is settled, but the session is not left idle and usable. The B, C1 and Protected paths already end their transactions with `AND NO CHAIN NO RELEASE`.

## Decision

1. On a connection that is exactly `PDO` or `Pdo\Mysql` with the `mysql` driver, a package-owned transaction ends with `COMMIT AND NO CHAIN NO RELEASE` or `ROLLBACK AND NO CHAIN NO RELEASE`. This covers the commit, the rollback after a callback or commit failure, and the rollback that raw Ordering requires before a `false` result.
2. The package does not read, check or change `completion_type`. A session with `CHAIN` or `RELEASE` stays eligible, including when the callback changes the setting during the owned transaction.
3. If the driver already reports no active transaction when the commit is due, the package calls `PDO::commit()` and keeps that failure, as before. A `PDO` subclass keeps `commit()` and `rollBack()`, so its overrides still run and the session setting still applies to those calls. Other drivers also keep these methods. The exact-class check matches the eligibility rule of B, Protected and Safe Matched Mutation.
4. When transaction control is the primary failure, a `false` control return or an unconfirmed mandatory owned rollback raises `TransactionExecutionException`; a driver `Throwable` propagates unchanged. When a callback or commit `Throwable` is already primary, best-effort rollback never replaces it; a `false` commit still raises `TransactionExecutionException` after best-effort cleanup. This follows [DEC-034](./DEC-034-raw-ordering-settlement-failures.md) item 2. Deadlock replay, caller-owned participation and savepoint behavior are unchanged.

## Rationale

An acknowledged explicit end settles the database outcome and leaves the same session without a chained transaction in one statement, whatever the session default. It needs no extra round trip, covers a callback that changes the setting, and adds no new rejection to calls that worked before. Rejecting a non-default `completion_type` before the work was considered and not chosen, for these reasons. Compatibility was classified with the evidence axes of the [Public Contract Evolution Standard §4.2](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#42-قاعدة-الدليل) and is `NON_BREAKING`:

- Signatures, named arguments, results and exception types are unchanged.
- With the default `NO_CHAIN`, the explicit statements have the same database and session effect as `PDO::commit()` and `PDO::rollBack()`.
- A native `PDO` or `Pdo\Mysql` object has no Host override to bypass. A subclass keeps its overrides, so inheritance-based Hosts observe no change.
- With `CHAIN` or `RELEASE`, the 1.0.0 effect contradicted published guarantees. A chained transaction was later joined as a caller-owned transaction, and `RELEASE` closed a connection that the Host owns ([Package Reference §1.1 and §4](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#4-ownership-vocabulary)). Under `CHAIN`, raw Ordering raised `TransactionExecutionException` instead of returning the `false` result it promises after an owned rollback to idle state. Under `RELEASE`, it returned `false` on a session that was already closed ([§5.4](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#54-scopedorderingmanager)).

The change therefore restores published guarantees and is a bug fix under [§4.3](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#43-bug-fix-مقابل-تغيير-ضمان-منشور).

## Consequences

When the explicit end is acknowledged, a Host whose session uses `CHAIN` or `RELEASE` gets back the same session with no chained transaction. A failed end or a lost reply confirms nothing about the session: the original throwable and its precedence are kept, cleanup remains best effort, and the failure gives no evidence that the connection can be reused. This decision adds no availability or settlement guarantee. The Host still controls the session setting and every transaction it owns. Integration coverage verifies runner commit and rollback under all three values, the identity of the original throwable, and that a second owned call owns its own transaction. It also covers a `Pdo\Mysql` instance, a subclass that keeps its override, a callback that ended the transaction, an unacknowledged commit in silent error mode, and a raw Ordering move and missing-target `false` result under `CHAIN` and `RELEASE`. On a native connection, the mandatory raw Ordering rollback after a real range shift is covered under each `completion_type`, and a lost rollback reply in exception and silent error modes never yields the ordinary `false`. This decision carries no merge, release or consumer adoption authority.
