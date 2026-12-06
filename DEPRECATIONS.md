# Deprecations and retirement obligations

This is the single ledger of deprecated public contracts of `maatify/php-persistence` and the obligations to migrate and retire them. It follows the Public Contract Evolution Standard §8. The CHANGELOG records release history, the [Package Reference](PHP_PERSISTENCE_PACKAGE_REFERENCE.md) records the supported behavior, and `@deprecated` DocBlocks raise the notice in PHP. This file owns the inventory. No runtime `E_USER_DEPRECATED` warning is raised, and no removal happens in a minor or patch release.

Availability uses `Unreleased` until a release target is actually allocated and published. No version, date or publication is claimed here.

## Inventory

| ID | Deprecated contract | Approved replacement | Status | Available |
|---|---|---|---|---|
| `DEP-001` | `Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt` (final class, native `LogicException` lifecycle refusals) | `Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt` with `Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException` | `DEPRECATED` | Legacy: Published (1.1.0). Replacement and deprecation marking: `Unreleased` |

Later units of the same remediation append their own obligations here, one entry per contract identity.

## DEP-001 — `PdoTransactionAttempt`

### 1. Contract and scope

- **Old contract:** `PdoTransactionAttempt` as published in `1.1.0`: `__construct()`, `run(PDO, callable): mixed`, `runWithDecision(PDO, callable): mixed`, `settlement(): ?TransactionAttemptSettlementDTO`. A second or reentrant call throws `LogicException('A transaction attempt can only run once.')` before any I/O and keeps the first receipt. `serialize()` throws `LogicException('A transaction attempt cannot be serialized.')` and restoration throws `LogicException('A transaction attempt cannot be restored from serialized data.')`.
- **Replacement:** `PdoOneShotTransactionAttempt` with the same constructor, methods, argument names, returns, callback and decision semantics, admission, owned and Host savepoint paths, receipt types and evidence. Its lifecycle refusals (repeat, reentry, serialization, restoration) throw `TransactionLifecycleException`, a `SystemMaatifyException` carrying `PhpPersistenceExceptionInterface`. Restoration is refused without reading any serialized field.
- **Scope kept narrow:** only this class and its lifecycle-refusal exception type are deprecated. The capability (a one-shot transaction attempt with a receipt), `TransactionDecisionCommand`, the receipt DTO and the enums are not deprecated and are shared by the replacement.

### 2. Why the legacy class cannot be corrected in place, and the migration

- **Proof of the break:** `MaatifyException` extends `RuntimeException`, while `LogicException` extends `Exception`, so one exception object cannot satisfy both. Replacing the thrown type inside the published class would stop `catch (LogicException)` handlers from catching repeated, reentrant or serialized use. A class that keeps the native type cannot also carry the package family required for new APIs.
- **Alternatives excluded:** an exception type that extends `LogicException` and implements the marker is not a Maatify exception; a duplicated class would copy the transaction state machine; a same-class factory cannot refuse restoration, because restoration allocates the object without a constructor or factory and a mode would have to be inferred from an untrusted payload.
- **How the replacement is correct:** the two public classes are thin final facades over one internal engine, `TransactionAttemptExecution`, which holds the one-shot claim, the receipt and the whole state machine. Evidence: the unchanged legacy unit, regression and integration tests; focused tests of both facades (exception type matrix, repeat and reentry with no I/O and an unchanged receipt, crafted and constructor-less restoration, repeated constructor call, trace privacy, structural parity and the absence of native exceptions in the replacement and the engine); and the existing CI.
- **Migration:** `new PdoTransactionAttempt()` becomes `new PdoOneShotTransactionAttempt()`. A `catch (LogicException)` for repeated, reentrant or serialized use becomes `catch (TransactionLifecycleException)`, or `catch (PhpPersistenceExceptionInterface)` to catch any package exception. Nothing else changes. See the [usage guide](docs/guides/USAGE_GUIDE.md#optional-transaction-attempt) and the [runnable example](examples/transaction_attempt_usage.php).
- **Intentional semantic deltas:** none for the legacy class. The replacement differs only in the lifecycle refusal type. Separately, one unreachable internal invariant of the shared engine (the witness savepoint not being opened) now throws `TransactionExecutionException` instead of `LogicException`; it was undocumented and cannot be reached through the supported lifecycle.

### 3. Deprecation start and availability

- **Started in:** `Unreleased`. The deprecation is recorded in the DocBlock of `PdoTransactionAttempt` and in this file; no release target has been allocated.
- **Legacy class:** Published in `1.1.0` and still supported with its published guarantees.
- **Replacement:** `Unreleased`; not in `1.1.0` or any earlier version.
- **Not established:** the next version number and any date. No publication is claimed.

### 4. Known consumers and migration status

Consumer identities are neutral and stable. Their names are not published here; the checked identifiers are kept for an authorized reviewer.

| Consumer | Declared requirement | Can its pinned version contain `PdoTransactionAttempt`? | Use of the class | Migration status |
|---|---|---|---|---|
| `C-01` | `^1.1` | Yes (admits `1.1.0`) | None found in 122 `.php` files at `2b3d7adf8eb0a0da1f75ea13445a137e7edb610a` (default branch) | Adoption on hold; no migration identified in that snapshot |
| `C-02` | `1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown; a qualification on `^1.0` is on hold |
| `C-03` | `>=1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-04` | `^1.0` (can select `1.1.0`) | Yes | None found in 179 `.php` files at `1b73cc72e888b829ca2ab209261e6d598ef4752e` (default branch) | No migration identified in that snapshot |
| `C-05` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-06` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |

- **Basis:** the declared `composer.json` requirements of each consumer's default branch, and the source trees of `v1.0.0-rc.1` and `v1.0.0-rc.2`, which contain none of `PdoTransactionAttempt`, `PdoPageReadAttempt` or `PdoSafeMatchedMutationAttempt`. A requirement proves a dependency, not use of an affected API or a completed migration. A pinned release candidate cannot use this class at its pinned version; its exposure appears only on an upgrade.
- **Limits:** the content scans cover `.php` files of the default branch of `C-01` and `C-04` at the identifiers above and the class name only. They do not cover other branches, non-PHP files or later commits. Use of the class by consumers outside the checked set, outside the organization or not visible is `unknown`. Absence there is not presumed.
- Prior coordination of the five-consumer adoption is closed and does not prove that adoption or migration is complete.

### 5. Obligation status and authority

- **Status:** `DEPRECATED`. The old contract stays supported with its published guarantees.
- **Authority:** Project Owner remediation direction and the Technical Lead's accepted design for issue #136; decision [DEC-048](docs/decisions/DEC-048-one-shot-transaction-attempt.md).
- **Next review boundary:** the first Owner-approved eligible breaking boundary. That boundary is a time for evaluation and does not by itself permit removal. Removal is not allowed in a minor or patch release, on an arbitrary date or in a major created only for cleanup, and requires the consumer status above to be reconciled first.
