# Deprecations and retirement obligations

This is the single ledger of deprecated public contracts of `maatify/php-persistence` and the obligations to migrate and retire them. It follows the Public Contract Evolution Standard §8. The CHANGELOG records release history, the [Package Reference](PHP_PERSISTENCE_PACKAGE_REFERENCE.md) records the supported behavior, and `@deprecated` DocBlocks raise the notice in PHP. This file owns the inventory. No runtime `E_USER_DEPRECATED` warning is raised, and no removal happens in a minor or patch release.

Availability follows §8.2(3): `Unreleased` before a change is allocated to a release target; once a target is allocated, its exact target version and the fact that it is not yet published; `Published` only after the actual publication of the release that carries the claim is proved. A legacy contract's own actual publication is stated as a historical fact once already proved; for an allocated-but-unpublished target, only the exact target version is claimed, never a date or a publication.

## Inventory

| ID | Deprecated contract | Approved replacement | Status | Available |
|---|---|---|---|---|
| `DEP-001` | `Maatify\PhpPersistence\Transaction\Repository\PdoTransactionAttempt` (final class, native `LogicException` lifecycle refusals) | `Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt` with `Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException` | `DEPRECATED` | Legacy: Published (1.1.0). Replacement and deprecation marking: Published (1.2.0, 2026-12-11) |
| `DEP-002` | Default construction and legacy lifecycle contract of `Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt`: `new PdoSafeMatchedMutationAttempt()` and its native `LogicException` repeat refusal (the class itself, `run()`, `runByIdentity()` and `settlement()` are not deprecated) | `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` (same class) with `Maatify\PhpPersistence\Transaction\Exception\TransactionLifecycleException` | `DEPRECATED` | Legacy: Published (`run()` in 1.0.0, `runByIdentity()` in 1.1.0). Replacement and deprecation marking: Published (1.2.0, 2026-12-11) |
| `DEP-003` | `Maatify\PhpPersistence\Pagination\Repository\PdoPageReadAttempt` (final class, native `LogicException` lifecycle refusals) | `Maatify\PhpPersistence\Pagination\Repository\PdoOneShotPageReadAttempt` with `Maatify\PhpPersistence\Pagination\Exception\PaginationLifecycleException` | `DEPRECATED` | Legacy: Published (1.1.0). Replacement and deprecation marking: Published (1.2.0, 2026-12-11) |

Later units of the same remediation append their own obligations here, one entry per contract identity.

## DEP-001 — `PdoTransactionAttempt`

### 1. Contract and scope

- **Old contract:** `PdoTransactionAttempt` as published in `1.1.0`: `__construct()`, `run(PDO, callable): mixed`, `runWithDecision(PDO, callable): mixed`, `settlement(): ?TransactionAttemptSettlementDTO`. A second or reentrant call throws `LogicException('A transaction attempt can only run once.')` before any I/O and keeps the first receipt. `serialize()` throws `LogicException('A transaction attempt cannot be serialized.')` and restoration throws `LogicException('A transaction attempt cannot be restored from serialized data.')`.
- **Replacement:** `PdoOneShotTransactionAttempt` with the same constructor, methods, argument names, returns, callback and decision semantics, admission, owned and Host savepoint paths, receipt types and evidence. Its lifecycle refusals (repeat, reentry, serialization, restoration) throw `TransactionLifecycleException`, a `SystemMaatifyException` carrying `PhpPersistenceExceptionInterface`. Restoration is refused without reading any serialized field.
- **Scope kept narrow:** what is deprecated is the contract of the old final FQCN `PdoTransactionAttempt`, including its published lifecycle-refusal behavior. PHP's `LogicException` type is not deprecated, and a genuine external `LogicException` stays an external failure. The capability (a one-shot transaction attempt with a receipt), `TransactionDecisionCommand`, the receipt DTO and the enums are not deprecated and are shared by the replacement.

### 2. Why the legacy class cannot be corrected in place, and the migration

- **Proof of the break:** `MaatifyException` extends `RuntimeException`, while `LogicException` extends `Exception`, so one exception object cannot satisfy both. Replacing the thrown type inside the published class would stop `catch (LogicException)` handlers from catching repeated, reentrant or serialized use. A class that keeps the native type cannot also carry the package family required for new APIs.
- **Alternatives excluded:** an exception type that extends `LogicException` and implements the marker is not a Maatify exception. A same-class factory can refuse restoration unconditionally, but it cannot make newly allocated instances choose between the old and the new refusal type without a trusted discriminator, because restoration allocates the object without a constructor or factory and a mode would have to be inferred from an untrusted payload. A separate public facade is therefore needed for the new refusal types; it does not require a copy of the engine, and a duplicated class that copied the transaction state machine is excluded.
- **How the replacement is correct:** the two public classes are thin final facades over one internal engine, `TransactionAttemptExecution`, which holds the one-shot claim, the receipt and the whole state machine. Evidence: the unchanged legacy unit, regression and integration tests; focused tests of both facades (exception type matrix, repeat and reentry with no I/O and an unchanged receipt, crafted and constructor-less restoration, repeated constructor call, trace privacy, structural parity and the absence of native exceptions in the replacement and the engine); and the existing CI.
- **Migration:** for ordinary call semantics the intended change is the class identity and the lifecycle refusal type. `new PdoTransactionAttempt()` becomes `new PdoOneShotTransactionAttempt()`. Code that type-hints, imports or uses `instanceof` on `PdoTransactionAttempt` must migrate those references too, because the two final classes are unrelated types. A `catch (LogicException)` meant for a repeated, reentrant or serialized use becomes `catch (TransactionLifecycleException)`. `catch (PhpPersistenceExceptionInterface)` is a broader choice that also catches other package failures, not an equivalent of the lifecycle catch. A Host catch of `LogicException` that is intentionally broader, for example to catch an external `LogicException`, should be kept. See the [usage guide](docs/guides/USAGE_GUIDE.md#optional-transaction-attempt) and the [runnable example](examples/transaction_attempt_usage.php).
- **Intentional semantic deltas:** none for the legacy class. The replacement differs only in the lifecycle refusal type. Separately, one unreachable internal invariant of the shared engine (the witness savepoint not being opened) now throws `TransactionExecutionException` instead of `LogicException`; it was undocumented and cannot be reached through the supported lifecycle.

### 3. Deprecation start and availability

- **Started in:** `1.2.0` (published 2026-12-11). The deprecation is recorded in the DocBlock of `PdoTransactionAttempt` and in this file.
- **Legacy class:** Published in `1.1.0` and still supported with its published guarantees.
- **Replacement:** Published in `1.2.0` (2026-12-11); not in `1.1.0` or any earlier version.
- **Publication:** `1.2.0` was published on 2026-12-11 ([release](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0)), carrying the replacement and the deprecation marking. Retirement conditions and obligation status are unchanged.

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
- **Retirement gate (Public Contract Evolution Standard §9):** the obligation is reviewed at each eligible Owner-approved breaking boundary. At the first eligible boundary, and at each later one while the obligation stays open, it is either removed with evidence or explicitly deferred by the Owner with a rationale and a next review boundary. A review boundary is a time for evaluation and does not by itself permit removal. Continuing or unknown consumer usage is not by itself evidence of ineligibility, and no all-consumers-migrated condition or other release gate is added here. Removal is not allowed in a Stable minor or patch release, on an arbitrary date or in a major created only for cleanup.

## DEP-002 — default `PdoSafeMatchedMutationAttempt` construction and lifecycle refusal

### 1. Contract and scope

- **Old contract:** `new PdoSafeMatchedMutationAttempt()` as published in `1.0.0` (`run()`) and `1.1.0` (adds `runByIdentity()`): an implicit zero-argument construction and one shared one-shot state. A second or reentrant call of either entry point throws `LogicException('A matched mutation attempt can only be started once.')` before any validation, claim or I/O and keeps the first receipt. Both releases serialize the same two private fields (`started`, `receipt`) and define no constructor, clone or serialization hook.
- **Replacement:** `PdoSafeMatchedMutationAttempt::withLifecycleFailures()`, an additive factory of the **same class** that returns a fresh strict-policy attempt with the same admission, defaults, results, receipts and entry points. Its refusal of an already started attempt, through either entry point, is `TransactionLifecycleException` (`SystemMaatifyException`, `PhpPersistenceExceptionInterface`, `MAATIFY_ERROR`), before validation, claim, driver access or I/O, without replacing the first receipt or the first failure. The `withGuardedNonStrict()` factory, also added in `1.2.0`, uses the same refusal.
- **Scope kept narrow:** what is deprecated is the default construction and its legacy lifecycle contract. The class identity, `run()`, `runByIdentity()`, `settlement()`, the plans, the receipt, the enums, PHP's `LogicException` type and the new factories are not deprecated. A genuine external `LogicException` stays an external failure. The deprecation is marked with `@deprecated` on an explicit no-op constructor that preserves construction and repeated-call semantics and never resets state.

### 2. Why the legacy contract cannot be corrected in place, and the migration

- **Proof of the break:** `MaatifyException` extends `RuntimeException`, while `LogicException` extends `Exception`, so one exception object cannot satisfy both. Replacing the thrown type for default instances would stop `catch (LogicException)` handlers from catching repeated or reentrant use, and an old caller cannot be told apart from a new one at the call. A same-class default therefore has to keep the native type.
- **Why a same-class factory is sufficient here:** unlike DEP-001, the policy is instance-local data with a default equal to the legacy behavior. Evidence from the actual released classes: the two measured released-state fixtures (fresh, and consumed by an admission refusal with a NoAccess/Admission receipt) have identical serialized bytes across `v1.0.0` and `v1.1.0`; no other receipt shape or real database settlement was measured. Restored under the candidate, they get the default policy and neither opted in nor uninitialized, and a consumed one refuses with the legacy `LogicException`. A constructor-less object is a default attempt. Clone and a supported round trip of a new-profile attempt keep policy, consumption and receipt. A repeated explicit constructor call is a no-op. No global switch, constructor argument, reset method or serialization hook exists. No duplicated engine or facade class is introduced; the conditional facade alternative was not needed.
- **Migration:** `new PdoSafeMatchedMutationAttempt()` becomes `PdoSafeMatchedMutationAttempt::withLifecycleFailures()`. A `catch (LogicException)` meant for a repeated or reentrant use becomes `catch (TransactionLifecycleException)`. `catch (PhpPersistenceExceptionInterface)` is broader (it also catches ineligibility and execution failures) and is not an equivalent of the lifecycle catch. A deliberately broader `LogicException` catch stays valid. The class identity is unchanged, so no type-hint or `instanceof` migration is needed. See the [usage guide](docs/guides/USAGE_GUIDE.md#matched-mutation-lifecycle-refusals) and the [runnable example](examples/safe_matched_identity_usage.php).
- **Intentional semantic deltas:** supported default invocation and refusal behavior is unchanged. The additive, observable representation differences are the explicit no-op constructor (Reflection and member inventory) and two more private fields than the Stable `1.0.0` and `1.1.0` tags; byte identity and downgrade are not promised ([DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md) item 3). The new profile differs only in the lifecycle refusal type. `withGuardedNonStrict()`, which no release before `1.2.0` contained, changes its native repeat refusal to the package refusal (an explicit amendment recorded in DEC-049, with no published behavior affected).

### 3. Deprecation start and availability

- **Started in:** `1.2.0` (published 2026-12-11). Recorded in the DocBlock of the constructor and in this file.
- **Default construction:** Published (`run()` in `1.0.0`, `runByIdentity()` in `1.1.0`) and still supported with its published guarantees.
- **Replacement:** Published in `1.2.0` (2026-12-11); not in `1.1.0` or any earlier version.
- **Publication:** `1.2.0` was published on 2026-12-11 ([release](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0)), carrying the replacement and the deprecation marking. Retirement conditions and obligation status are unchanged.

### 4. Known consumers and migration status

Consumer identities are those of DEP-001 (neutral identifiers `C-01` to `C-06`); their names are not published here. The evidence below is the earlier scoped executor scan recorded for DEP-001 and in the accepted [#136 R2 supplement](https://github.com/Maatify-ltd/php-persistence/issues/136#issuecomment-7454851336); it is reused here, not independently re-executed, and it is not a claim of universal non-use.

| Consumer | Declared requirement | Can its pinned version contain `PdoSafeMatchedMutationAttempt`? | Use of the class | Migration status |
|---|---|---|---|---|
| `C-01` | `^1.1` | Yes (admits `1.1.0`) | None found: zero references to `PdoSafeMatchedMutationAttempt` (and the other two affected classes) in 122 `.php` files at the default-branch snapshot recorded in DEP-001 | No migration identified in that snapshot; adoption on hold (DEP-001) |
| `C-02` | `1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-03` | `>=1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-04` | `^1.0` (can select `1.0.0` and `1.1.0`) | Yes | None found: zero references to `PdoSafeMatchedMutationAttempt` (and the other two affected classes) in 179 `.php` files at the default-branch snapshot recorded in DEP-001 | No migration identified in that snapshot |
| `C-05` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-06` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |

- **Basis:** the declared requirements and the exact default-branch identifiers recorded for DEP-001, the R2 supplement's scan for all three affected class names, and the source trees of `v1.0.0-rc.1` and `v1.0.0-rc.2`, which do not contain `PdoSafeMatchedMutationAttempt`; `v1.0.0` and `v1.1.0` do. A requirement proves a dependency, not use of the class or a completed migration; a pinned release candidate cannot use the class at its pinned version, and its exposure appears only on an upgrade.
- **Limits:** the scans cover the `.php` files of the default branch of `C-01` and `C-04` at those snapshots and the class names only. Other branches, non-PHP files, later commits, and use by consumers outside the checked set or the organization are `unknown`; absence there is not presumed. No consumer repository was read or changed for this unit and no rescan was run. `DEP-001` is unchanged.

### 5. Obligation status and authority

- **Status:** `DEPRECATED`. The old contract stays supported with its published guarantees.
- **Authority:** Project Owner remediation direction and the Technical Lead's accepted design and U2 assignment for issue #136; decision [DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md).
- **Retirement gate (Public Contract Evolution Standard §9):** the obligation is reviewed at each eligible Owner-approved breaking boundary. At the first eligible boundary, and at each later one while the obligation stays open, it is either removed with evidence or explicitly deferred by the Owner with a rationale and a next review boundary. A review boundary is a time for evaluation and does not by itself permit removal. Continuing or unknown consumer usage is not by itself evidence of ineligibility, and no all-consumers-migrated condition or other release gate is added here. Removal is not allowed in a Stable minor or patch release, on an arbitrary date or in a major created only for cleanup. No automatic removal and no forced migration are implied.

## DEP-003 — `PdoPageReadAttempt`

### 1. Contract and scope

- **Old contract:** `PdoPageReadAttempt` as published in `1.1.0`: `__construct(PageReadPolicyEnum $policy = PageReadPolicyEnum::SnapshotRequired)` with a promoted private readonly policy, `run(PDO, PdoPaginationQueryDescriptor, PageRequest, PaginationConfig, callable): PageResultDTO` and `settlement(): ?PageReadSettlementDTO`. A second or reentrant call throws `LogicException('A page read attempt can only run once.')` before any I/O and keeps the first receipt. `serialize()` throws `LogicException('A page read attempt cannot be serialized.')` and restoration throws `LogicException('A page read attempt cannot be restored from serialized data.')`.
- **Replacement:** `PdoOneShotPageReadAttempt` with the same constructor parameter name, type and default, the same methods, return types, generic mapper contract, policy, admission, owned and Host-managed paths and receipt types and evidence. Its lifecycle refusals (repeat, reentry, serialization, restoration) throw `PaginationLifecycleException`, a `SystemMaatifyException` carrying `PhpPersistenceExceptionInterface`. Restoration is refused without reading any serialized field or uninitialized property.
- **Scope kept narrow:** what is deprecated is the contract of the old final FQCN `PdoPageReadAttempt`, including its published lifecycle-refusal behavior. PHP's `LogicException` type is not deprecated, and a genuine external `LogicException` stays an external failure. The capability (a one-shot page read with a receipt), `PageReadPolicyEnum`, the receipt DTO and the enums are not deprecated and are shared by the replacement.

### 2. Why the legacy class cannot be corrected in place, and the migration

- **Proof of the break:** `MaatifyException` extends `RuntimeException`, while `LogicException` extends `Exception`, so one exception object cannot satisfy both. Replacing the thrown type inside the published class would stop `catch (LogicException)` handlers from catching repeated, reentrant or serialized use. Restoration allocates an object without a constructor, so a same-class opt-in cannot choose the refusal type from an untrusted payload; as for the transaction attempt in DEC-048, an unconditional refusal needs a distinct class. The difference from the transaction attempt is the promoted readonly constructor: a repeated explicit constructor call is a PHP engine `Error` here, not a no-op. A duplicated state machine is excluded: both classes are thin facades over one internal engine, `PageReadAttemptExecution`, which runs the one page engine `PdoPaginationExecution`.
- **Constructor and restoration behavior:** the published constructor initializes a promoted readonly policy, so a repeated explicit constructor call is a PHP engine `Error`, not a no-op as in DEP-001. Both classes keep that behavior, never reset a started or consumed attempt, and keep the policy immutable. An object allocated without its constructor has an uninitialized policy, which is read only where the state machine needs it, as published; no default policy is invented. Observing such an object with `settlement()` stays compatible. Restoration is refused unconditionally in both classes, including crafted payloads and constructor-less objects.
- **Evidence:** the legacy unit, regression, integration, admission, transport and trace tests, with the same scenarios and assertions (the legacy integration file only retargets its reflection seams to the engine that now holds the moved private methods); focused tests of both facades (exact public shape and defaults, hierarchy and marker, repeat and reentry before driver I/O, receipt identity, same-type external Throwable, serialization and restoration, private clone, constructor immutability and consumption); runtime scenarios of both facades against a real server in required CI; and a line-by-line parity of the extracted engine with the former class body, whose only difference is the policy read through a reader.
- **Migration:** `new PdoPageReadAttempt(...)` becomes `new PdoOneShotPageReadAttempt(...)` with the same arguments. Code that type-hints, imports or uses `instanceof` on `PdoPageReadAttempt` must migrate those references too, because the two final classes are unrelated types. A `catch (LogicException)` meant for a repeated, reentrant or serialized use becomes `catch (PaginationLifecycleException)`. `catch (PhpPersistenceExceptionInterface)` is broader and not an equivalent of the lifecycle catch. A deliberately broader `LogicException` catch stays valid for genuine external native failures, but it does not catch the new refusal. See the [usage guide](docs/guides/USAGE_GUIDE.md#optional-page-read-attempt) and the [runnable example](examples/pagination_page_read_usage.php).
- **Intentional semantic deltas:** none for the legacy class. The replacement differs only in the lifecycle refusal type. No internal exception delta was introduced.

### 3. Deprecation start and availability

- **Started in:** `1.2.0` (published 2026-12-11). Recorded in the DocBlock of `PdoPageReadAttempt` and in this file.
- **Legacy class:** Published in `1.1.0` and still supported with its published guarantees.
- **Replacement:** Published in `1.2.0` (2026-12-11); not in `1.1.0` or any earlier version.
- **Publication:** `1.2.0` was published on 2026-12-11 ([release](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0)), carrying the replacement and the deprecation marking. Retirement conditions and obligation status are unchanged.

### 4. Known consumers and migration status

Consumer identities are those of DEP-001; their names are not published here. The evidence is the earlier scoped scan recorded for DEP-001 and the accepted [#136 R2 supplement](https://github.com/Maatify-ltd/php-persistence/issues/136#issuecomment-7454851336), which covers all three affected class names. It is reused here, not re-executed, and it is not a claim of universal non-use.

| Consumer | Declared requirement | Can its pinned version contain `PdoPageReadAttempt`? | Use of the class | Migration status |
|---|---|---|---|---|
| `C-01` | `^1.1` | Yes (admits `1.1.0`) | None found in 122 `.php` files at the default-branch snapshot recorded in DEP-001 | No migration identified in that snapshot; adoption on hold (DEP-001) |
| `C-02` | `1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-03` | `>=1.0.0-rc.2 <=1.0.0-rc.2` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-04` | `^1.0` (can select `1.1.0`) | Yes | None found in 179 `.php` files at the default-branch snapshot recorded in DEP-001 | No migration identified in that snapshot |
| `C-05` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |
| `C-06` | `>=1.0.0-rc.1 <=1.0.0-rc.1` | No | Not applicable to the pinned version | Upgrade exposure unknown |

- **Limits:** the scans cover the `.php` files of the default branch of `C-01` and `C-04` at those snapshots only. Other branches, upgrades, non-PHP files, later commits and use by consumers outside the checked set or the organization are `unknown`; absence there is not presumed. No consumer repository was read or changed for this unit and no rescan was run. `DEP-001` and `DEP-002` are unchanged.

### 5. Obligation status and authority

- **Status:** `DEPRECATED`. The old contract stays supported with its published guarantees.
- **Authority:** Project Owner remediation direction and the Technical Lead's accepted design and U3 assignment for issue #136; decision [DEC-050](docs/decisions/DEC-050-one-shot-page-read-attempt.md).
- **Retirement gate (Public Contract Evolution Standard §9):** the obligation is reviewed at each eligible Owner-approved breaking boundary. At the first eligible boundary, and at each later one while the obligation stays open, it is either removed with evidence or explicitly deferred by the Owner with a rationale and a next review boundary. A review boundary is a time for evaluation and does not by itself permit removal. Continuing or unknown consumer usage is not by itself evidence of ineligibility, and no other release gate is added here. Removal is not allowed in a Stable minor or patch release, on an arbitrary date or in a major created only for cleanup. No runtime warning, automatic removal or forced migration is implied.
