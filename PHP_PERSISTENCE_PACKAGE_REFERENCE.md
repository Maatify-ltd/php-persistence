# PHP Persistence Package Reference

This is the public runtime contract for the published Stable `1.2.0` release (2026-12-11) of `maatify/php-persistence`. See the [release artifact](README.md#release-artifact) and [installation instructions](README.md#installation). Use the archived [RC.2 reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.0.0-rc.2/PHP_PERSISTENCE_PACKAGE_REFERENCE.md) when working with that version.

**Added in `1.2.0`:** `PdoOneShotTransactionAttempt`, `TransactionLifecycleException`, `PdoOneShotPageReadAttempt`, `PaginationLifecycleException`, the matched mutation lifecycle factory `PdoSafeMatchedMutationAttempt::withLifecycleFailures()`, the guarded non-strict identity factory `withGuardedNonStrict()`, and the bound matched identity mutation family (`PdoMatchedMutationOwner`, `PdoBoundMatchedMutationAttempt`, `PdoBoundMatchedMutationTransaction`) are not part of `1.1.0`. `PdoTransactionAttempt` and `PdoPageReadAttempt` are deprecated in favor of their one-shot replacements and their behavior is unchanged (see [DEPRECATIONS.md](DEPRECATIONS.md)). For `1.1.0`, use the [published 1.1.0 reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.1.0/PHP_PERSISTENCE_PACKAGE_REFERENCE.md).

**Added in `1.1.0`:** the optional page read attempt (`PdoPageReadAttempt`, its policy, receipt and enums, [§5.3.6](#536-optional-page-read-attempt)) and the optional transaction attempt (`PdoTransactionAttempt`, `TransactionDecisionCommand`, its receipt and enums, [§5.2.4](#524-optional-transaction-attempt)) are not part of `1.0.0`. For `1.0.0`, use the [published 1.0.0 reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.0.0/PHP_PERSISTENCE_PACKAGE_REFERENCE.md).

This document is the single canonical Package Reference required by the pinned [Package Building Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/PACKAGE_BUILDING_STANDARD.md) §3. It owns the stable public Runtime API inventory, behavior and exception guarantees, and package boundaries. It supersedes [docs/architecture/CONTRACT_MATRIX.md](docs/architecture/CONTRACT_MATRIX.md) and [docs/architecture/BEHAVIOR_CONTRACT.md](docs/architecture/BEHAVIOR_CONTRACT.md) as the *current* public-contract surface; those documents remain as dated design/evidence records (legacy mapping and the test evidence recorded per behavior) and are not a second competing contract.

Composer package identity, PHP/extension requirements, dependencies, autoloading, configuration and distribution are owned exclusively by [`composer.json`](composer.json) under the pinned [Composer Package Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md). This document explains runtime implications of that manifest; it does not restate or override it.

Every claim below is verified directly against the current `src/` tree and the named test files under `tests/Unit/`, `tests/Regression/` and `tests/Integration/`, re-read for this document. It does not copy the WU-3 design tables unchecked.

---

## 1. Purpose and boundaries

The package offers three independent capabilities over a **caller-supplied `PDO` connection** to MySQL or MariaDB:

- **Transaction** — run a callback inside a transaction, or inside a savepoint when the caller already owns one; optional bounded deadlock replay for a package-owned transaction.
- **Pagination** — parameterized, whitelist-sorted, bounded pagination that returns a validated result DTO.
- **Ordering** — next-position allocation and move operations for integer display-order columns, with locking reads and savepoint-protected moves.

### 1.1 What the package does not do (non-goals)

- It does not open, pool, or configure PDO connections. The host creates and owns the `PDO` instance and its attributes (error mode, charset, etc.).
- The Host controls PDO attributes and server or session defaults, including isolation, `autocommit`, `completion_type` (see §5.1) and `innodb_snapshot_isolation` (see §7.3). A transaction the package owns on a native `pdo_mysql` connection ends with `AND NO CHAIN NO RELEASE` without changing `completion_type`. B issues `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` for the next transaction when the Host explicitly requests a start, and the page read attempt issues it on its Owned path, for the one transaction it starts on a stable idle session with server autocommit. Neither changes a session default. See [§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction) and [§5.3.6](#536-optional-page-read-attempt).
- It is not an ORM, query builder, schema manager, or migration tool. `Pagination\Repository\PdoPaginator` executes SQL text supplied by the caller through `PdoPaginationQueryDescriptor`; it does not generate SQL from a model.
- It owns no table, schema, or domain-owned persisted state of its own. It operates entirely on tables the host application owns and names.
- It contains no HTTP controllers, routes, middleware, permission checks, UI, or export logic.
- Operation state is scoped to each call or operation object. The optional B source and the protected write checkout maintain their own reservation state across calls. The one-shot C1 operation retains its grant and terminal outcome on its own object, as specified by [DEC-018](docs/decisions/DEC-018-optional-delegated-snapshot-pagination.md).
- B is a stateful, opt-in exception. The source maintains a shared reservation, checkout and transaction generation across calls. A process-local `WeakMap` prevents rebinding the same PDO while that object still exists. Each page attempt retains its own terminal settlement. See [DEC-036](docs/decisions/DEC-036-pascalcase-enums-and-stable-settlement-json.md) and [§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction).
- A protected write checkout keeps one exclusive reservation, one Host-directed transaction, and its final settlement. Its registration is separate from Pagination checkout APIs. See [§5.2.1](#521-optional-protected-host-write-transaction).
- It is not a connection factory and does not perform dependency injection wiring; a host wires it directly or through its own container.

### 1.2 Operational Read / Reporting classification

Per the pinned [Package Building Standard §15](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/PACKAGE_BUILDING_STANDARD.md), a package is only In Scope for Operational Read / Reporting contracts when it owns persisted domain or operational state of its own (orders, balances, jobs, statuses, and the like). This package owns none: it is a direct-PDO infrastructure mechanism that reads and writes rows in tables the *host* owns, names, and is responsible for interpreting. It allocates ordering positions and paginates host-supplied queries, but it does not own the meaning of those rows.

**Classification: Out of Scope.** No listing, search, status-summary, count, aggregate, or monitoring-read API is provided or required, and none is added merely for template compliance.

### 1.3 Coexistence with `maatify/persistence`

This package is a separate Composer package from the published `maatify/persistence` (root namespace `Maatify\Persistence\`), not a drop-in replacement. Per [DEC-005](docs/decisions/DEC-005-coexistence-with-legacy-package.md):

- Both packages can be installed together in one Composer root; their namespaces do not collide.
- `composer.json` declares no `replace`, `provide`, or `conflict` against `maatify/persistence`, and the package ships no `class_alias`, bridge, or adapter between the two type systems.
- Published legacy `v1.4.0` and the unpublished legacy `main` used as source provenance are distinct baselines ([DEC-007](docs/decisions/DEC-007-legacy-source-baseline-and-deprecated-retirement.md)). This package has its own namespace and public API.
- Consumer migration from `maatify/persistence` to this package is explicitly **not** addressed by this document and needs its own separate authorization ([DEC-030](docs/decisions/DEC-030-successor-transition-before-first-stable.md)).

### 1.4 Release artifact

The [README](README.md#installation) records the exact installation target and the condition for external Composer resolution. [`composer.json`](composer.json) governs the current package identity, PHP and extension requirements, and Composer dependencies.

### 1.5 RC.2 constructor input migration

RC.2 documented identifier patterns using `$` as the end anchor. In PHP, those patterns can match immediately before a final line feed (LF). Stable `1.0.0` checks the entire supplied name, so constructors reject inputs with an LF that RC.2 could accept. This is a breaking change at the input boundary. Callers can use the same constructors and pass canonical names. The array and JSON shape of valid page results stays the same. See [DEC-035](docs/decisions/DEC-035-reject-terminal-lf-in-constructor-inputs.md).

| Constructor input | Exception | Migration |
| --- | --- | --- |
| Direct `PageResultDTO` sort key | `PaginationExecutionException` | Supply the intended canonical sort key in `sortBy`, for example `id` when that is the intended key. |
| `SortWhitelist` public keys and SQL identifier paths | `InvalidPaginationConfigurationException` | Correct the keys and trusted identifier path segments at their source. Use the corrected keys for the default and tie-breaker in `PaginationConfig`. |
| `PdoPaginationQueryDescriptor` binding keys | `InvalidPaginationQueryException` | Use the exact bare name of each SQL placeholder in the corresponding parameter map. For example, use the map key `status` for `:status` in SQL. |
| `ScopedOrderingConfig` table and column names | `InvalidOrderingConfigurationException` | Supply the intended trusted table or `schema.table` name and canonical column names. |

The paginator still trims an Offset `PageRequest` sort key before whitelist lookup, as specified in [§5.3](#53-pdopaginatorpaginate). COUNT text returned by PDO must already consist of decimal digits within the documented range. A trailing LF in a COUNT string violates that published RC.2 requirement.

### 1.6 RC.2 sort direction migration

In RC.2, the PHP enum cases were `SortDirectionEnum::ASC` and `SortDirectionEnum::DESC`. This release declares `Asc` and `Desc` as its cases. Existing comparisons, arguments and defaults that use the old constants still resolve to the corresponding case through compatibility aliases. SQL receives the same direction tokens. `value`, `from()`, `tryFrom()` and pagination JSON continue to use the backing strings `ASC` and `DESC`.

Code consuming `name`, `cases()` or Reflection's enum case list must use the PascalCase names. For persisted data, decode any RC.2 native PHP enum payloads with RC.2 before upgrading, then store the backing string and restore it with `SortDirectionEnum::from()`. Native serialized data names the case and an ordinary constant alias does not restore the RC.2 payload. Rebuild caches containing RC.2 serialized enums, including enums nested in DTOs. See [DEC-036](docs/decisions/DEC-036-pascalcase-enums-and-stable-settlement-json.md).

---

## 2. Source topology

```text
Source Topology: Multi Capability

Capabilities:
- Ordering
- Pagination
- Transaction
```

One Composer package, three independent capability folders under `src/`, per [DEC-010](docs/decisions/DEC-010-package-topology-multi-capability.md) and [DEC-011](docs/decisions/DEC-011-responsibility-placement-and-savepoint-helper.md). Dependency direction: `Ordering → Transaction`; `Pagination` and `Transaction` do not depend on each other or on `Ordering`.

```text
src/
├── Exception/PhpPersistenceExceptionInterface.php
├── Ordering/
│   ├── Config/ScopedOrderingConfig.php
│   ├── Config/UniqueOrderingConfig.php
│   ├── Exception/InvalidOrderingConfigurationException.php
│   ├── Exception/InvalidOrderingOperationException.php
│   ├── Exception/OrderingExecutionException.php
│   ├── Repository/OrderingOperations.php   (@internal)
│   ├── Repository/ProtectedScopedOrderingManager.php
│   ├── Repository/ScopedOrderingManager.php
│   ├── Repository/UniqueOrderingOperations.php   (@internal)
│   ├── Repository/UniqueOrderingSchema.php   (@internal)
│   └── Repository/UniqueOrderingSql.php   (@internal)
├── Pagination/
│   ├── Config/PaginationConfig.php
│   ├── Config/StaticSortPlan.php
│   ├── Criteria/HostSnapshotBindings.php   (@internal)
│   ├── Criteria/HostSnapshotCatalog.php
│   ├── Criteria/HostSnapshotCommandPlan.php
│   ├── Criteria/HostSnapshotPageAttempt.php
│   ├── Criteria/HostSnapshotPageGrant.php
│   ├── Criteria/HostSnapshotPagePlan.php
│   ├── Criteria/KeysetQueryDescriptor.php
│   ├── Criteria/PageRequest.php
│   ├── Criteria/PdoPaginationQueryDescriptor.php
│   ├── DTO/HostSnapshotPageSettlementDTO.php
│   ├── DTO/KeysetPageResultDTO.php
│   ├── DTO/MultiSortPageResultDTO.php
│   ├── DTO/PageReadSettlementDTO.php
│   ├── DTO/PageResultDTO.php
│   ├── DTO/SnapshotConnectionOutcomeDTO.php
│   ├── Enum/HostSnapshotAccessModeEnum.php
│   ├── Enum/HostSnapshotCheckoutStateEnum.php
│   ├── Enum/HostSnapshotCommandEffectEnum.php
│   ├── Enum/HostSnapshotCommandResultModeEnum.php
│   ├── Enum/HostSnapshotPageAttemptStateEnum.php
│   ├── Enum/HostSnapshotPageDispositionEnum.php
│   ├── Enum/HostSnapshotPageSettlementReasonEnum.php
│   ├── Enum/HostSnapshotRetirementDispositionEnum.php
│   ├── Enum/PageReadCleanupStatusEnum.php
│   ├── Enum/PageReadConnectionObservationEnum.php
│   ├── Enum/PageReadConsistencyEnum.php
│   ├── Enum/PageReadFailureStageEnum.php
│   ├── Enum/PageReadHostActionEnum.php
│   ├── Enum/PageReadPolicyEnum.php
│   ├── Enum/PageReadScopeEnum.php
│   ├── Enum/PageReadTransactionOutcomeEnum.php
│   ├── Enum/SnapshotConnectionDispositionEnum.php
│   ├── Enum/SortDirectionEnum.php
│   ├── Exception/HostSnapshotPaginationException.php
│   ├── Exception/HostSnapshotRowLimitExceededException.php   (@internal)
│   ├── Exception/InvalidKeysetCursorException.php
│   ├── Exception/InvalidPaginationConfigurationException.php
│   ├── Exception/InvalidPaginationQueryException.php
│   ├── Exception/PaginationExecutionException.php
│   ├── Exception/PaginationLifecycleException.php   (Added in 1.2.0)
│   ├── Exception/SnapshotPaginationException.php
│   ├── Repository/HostSnapshotAttemptRecord.php   (@internal)
│   ├── Repository/HostSnapshotConnection.php   (@internal)
│   ├── Repository/HostSnapshotGrantRegistration.php   (@internal)
│   ├── Repository/HostSnapshotPageReader.php   (@internal)
│   ├── Repository/HostSnapshotRetirement.php
│   ├── Repository/KeysetCursor.php   (@internal)
│   ├── Repository/PageReadEvidence.php   (@internal)
│   ├── Repository/PaginationConnection.php   (@internal)
│   ├── Repository/PaginationDriverFacts.php   (@internal)
│   ├── Repository/PaginationStatement.php   (@internal)
│   ├── Repository/PdoHostSnapshotCheckout.php
│   ├── Repository/PdoHostSnapshotPaginator.php
│   ├── Repository/PdoHostSnapshotSource.php
│   ├── Repository/PdoKeysetPaginator.php
│   ├── Repository/PageReadAttemptExecution.php   (@internal, Added in 1.2.0)
│   ├── Repository/PdoOneShotPageReadAttempt.php   (Added in 1.2.0)
│   ├── Repository/PdoPageReadAttempt.php   (deprecated facade)
│   ├── Repository/PdoPaginationExecution.php   (@internal)
│   ├── Repository/PdoPaginator.php
│   ├── Repository/PdoSnapshotPaginator.php
│   ├── Repository/SnapshotReadResources.php   (@internal)
│   ├── ValueObject/ResolvedDynamicSort.php   (@internal)
│   ├── ValueObject/SortIdentifier.php   (@internal)
│   └── ValueObject/SortWhitelist.php
└── Transaction/
    ├── Criteria/ProtectedTransactionCommandCatalog.php
    ├── Criteria/ProtectedTransactionCommandPlan.php
    ├── Criteria/SafeMatchedIdentityMutationPlan.php   (Added in 1.1.0)
    ├── Criteria/SafeMatchedMutationPlan.php
    ├── Command/TransactionDecisionCommand.php
    ├── Command/VerifiedTransactionDecisionCommand.php
    ├── DTO/ProtectedTransactionSettlementDTO.php
    ├── DTO/MatchedMutationFailureEvidenceDTO.php   (Added in 1.2.0)
    ├── DTO/MatchedMutationSettlementDTO.php
    ├── DTO/TransactionAttemptSettlementDTO.php
    ├── DTO/VerifiedTransactionSettlementDTO.php
    ├── Enum/ProtectedTransactionDispositionEnum.php
    ├── Enum/ProtectedTransactionReasonEnum.php
    ├── Enum/MatchedMutationDispositionEnum.php
    ├── Enum/MatchedMutationFailureSiteEnum.php   (Added in 1.2.0)
    ├── Enum/MatchedMutationFailureSourceEnum.php   (Added in 1.2.0)
    ├── Enum/MatchedMutationFailureStageEnum.php
    ├── Enum/MatchedMutationOperationOutcomeEnum.php
    ├── Enum/MatchedMutationOwnershipEnum.php
    ├── Enum/MatchedMutationTransactionOutcomeEnum.php
    ├── Enum/TransactionAttemptCleanupStatusEnum.php
    ├── Enum/TransactionAttemptConnectionObservationEnum.php
    ├── Enum/TransactionAttemptFailureStageEnum.php
    ├── Enum/TransactionAttemptHostActionEnum.php
    ├── Enum/TransactionAttemptOperationOutcomeEnum.php
    ├── Enum/TransactionAttemptOwnershipEnum.php
    ├── Enum/TransactionAttemptTransactionOutcomeEnum.php
    ├── Enum/VerifiedTransactionOutcomeEnum.php
    ├── Enum/VerifiedTransactionReasonEnum.php
    ├── Exception/InvalidTransactionConfigurationException.php
    ├── Exception/MatchedMutationExecutionException.php
    ├── Exception/ProtectedTransactionException.php
    ├── Exception/TransactionExecutionException.php
    ├── Exception/TransactionLifecycleException.php
    ├── Repository/OwnedTransactionExecutor.php   (@internal)
    ├── Repository/MatchedMutationDriver.php   (@internal)
    ├── Repository/MatchedMutationExecution.php   (@internal)
    ├── Repository/MatchedMutationAdmissionRecord.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationConnectionHandle.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationHandle.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationRootSeam.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationStatementHandle.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationFailureRecorder.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationOwnerRegistration.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationResourceFrame.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationResourceProof.php   (@internal, Added in 1.2.0)
    ├── Repository/MatchedMutationTarget.php   (@internal)
    ├── Repository/MatchedMutationTerminalRecord.php   (@internal, Added in 1.2.0)
    ├── Repository/PdoBoundMatchedMutationAttempt.php   (Added in 1.2.0)
    ├── Repository/PdoBoundMatchedMutationTransaction.php   (Added in 1.2.0)
    ├── Repository/PdoMatchedMutationOwner.php   (Added in 1.2.0)
    ├── Repository/PdoProtectedTransactionCheckout.php
    ├── Repository/PdoSafeMatchedMutationAttempt.php
    ├── Repository/PdoSavepointTransactionRunner.php
    ├── Repository/PdoOneShotTransactionAttempt.php   (Added in 1.2.0)
    ├── Repository/PdoTransactionAttempt.php   (deprecated facade)
    ├── Repository/PdoTransactionRunner.php
    ├── Repository/PdoVerifiedTransactionCheckout.php
    ├── Repository/ProtectedTransactionCommandExecutor.php   (@internal)
    ├── Repository/ProtectedTransactionConnection.php   (@internal)
    ├── Repository/ProtectedTransactionDriver.php   (@internal)
    ├── Repository/ProtectedTransactionStatement.php   (@internal)
    ├── Repository/SavepointScope.php   (@internal)
    ├── Repository/SavepointTransactionRunnerInterface.php
    ├── Repository/TransactionAttemptConnection.php   (@internal)
    ├── Repository/TransactionAttemptEvidence.php   (@internal)
    ├── Repository/TransactionAttemptExecution.php   (@internal, Added in 1.2.0)
    ├── Repository/TransactionConnectionClaim.php   (@internal)
    ├── Repository/TransactionConnectionClaimState.php   (@internal, Added in 1.2.0)
    ├── Repository/TransactionConnectionLease.php   (@internal, Added in 1.2.0)
    ├── Repository/TransactionRunnerInterface.php
    ├── Repository/VerifiedTransactionCommandScope.php   (@internal)
    ├── Repository/VerifiedTransactionCommandsInterface.php
    └── ValueObject/MatchedMutationIdentityDomain.php   (Added in 1.1.0)
```

Root PSR-4 namespace: `Maatify\PhpPersistence\` → `src/` ([DEC-004](docs/decisions/DEC-004-package-identity-namespace-and-exception-marker.md)). `@internal` classes are loadable (PHP enforces no visibility on a class itself) but are **not** part of the public contract or SemVer; see §3.5.

---

## 3. Public Runtime API inventory

Conventions used below: every listed class is `final`; `readonly` is noted when declared on the class. `$x = v` marks a constructor default. Promoted constructor parameters that are also public properties are written as `public <type> $name`. Every exception class listed implements `Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface`, directly or through its base class, unless stated otherwise.

### 3.1 Package-wide exception marker

**`Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface`** — `interface … extends \Throwable {}`

Package-defined exceptions implement this interface, including the internal types in §3.5. Catch `PhpPersistenceExceptionInterface` to handle any public package exception listed in §6.

```php
catch (PhpPersistenceExceptionInterface $e) { ... }
```

External throwables such as `\PDOException` are **not** wrapped and do **not** implement this interface (§6).

### 3.2 Transaction capability — `Maatify\PhpPersistence\Transaction\`

#### `Repository\TransactionRunnerInterface`

```php
interface TransactionRunnerInterface
{
    /**
     * @template TResult
     * @param callable(): TResult $callback
     * @return TResult
     */
    public function run(callable $callback): mixed;
}
```

#### `Repository\SavepointTransactionRunnerInterface`

```php
interface SavepointTransactionRunnerInterface extends TransactionRunnerInterface {}
```

Adds no members; it exists so a consumer can type-hint "a runner that uses a savepoint when participating in a caller-owned transaction" distinctly from a plain runner.

#### `Repository\PdoTransactionRunner` (`final readonly class`, implements `TransactionRunnerInterface`)

```php
public function __construct(private PDO $pdo, int $maxDeadlockRetries = 0)
```

- `$pdo` is not a public property (the PDO connection is not readable back from the runner).
- `$maxDeadlockRetries` must be in `[0, 3]`; otherwise the constructor throws `InvalidTransactionConfigurationException` (raised while constructing the internal `OwnedTransactionExecutor`). `0` (the default) means no deadlock replay.

```php
/**
 * @template TResult
 * @param callable(): TResult $callback
 * @return TResult
 */
public function run(callable $callback): mixed
```

Behavior: see §5.1.

#### `Repository\PdoSavepointTransactionRunner` (`final readonly class`, implements `SavepointTransactionRunnerInterface`)

```php
public function __construct(private PDO $pdo, int $maxDeadlockRetries = 0)
```

Same constructor contract as `PdoTransactionRunner` (range `[0, 3]`, same exception).

```php
/**
 * @template TResult
 * @param callable(): TResult $callback
 * @return TResult
 */
public function run(callable $callback): mixed
```

Behavior: see §5.2.

#### Optional protected write checkout

`Repository\PdoProtectedTransactionCheckout` represents one exclusive delegation and one Host-directed write transaction.

```php
public static function attachExclusive(PDO $pdo, ProtectedTransactionCommandCatalog $catalog): self
public function begin(): void
public function runRegisteredCommand(string $commandId, array $bindings = []): int|array
public function commit(): void
public function rollBack(): void
public function settlement(): ?ProtectedTransactionSettlementDTO
public function returnForHost(): PDO
public function discardForHost(): void
```

`Criteria\ProtectedTransactionCommandCatalog::__construct(array $commands)` accepts a map of identifiers to `ProtectedTransactionCommandPlan` objects. A plan is constructed with `string $sql, array $parameterNames, ?int $maxRows = null`. A null bound requests affected-row count. A positive bound requests a list of associative result rows, with PDO column-key semantics, and rejects a result exceeding that bound. Bindings match the registered unique names exactly and carry strings, integers, booleans, or null. Names omit the colon. Plans accept statements beginning with SELECT, INSERT, UPDATE, DELETE, REPLACE or WITH, without semicolons. The Host warrants single-statement InnoDB behavior that preserves the session and transaction, including the behavior of any routines or triggers.

`DTO\ProtectedTransactionSettlementDTO` is readonly and exposes `public ProtectedTransactionDispositionEnum $disposition` and `public ProtectedTransactionReasonEnum $reason`. Its JSON object contains `disposition` and `reason` using the stable string codes in [§3.6](#36-settlement-enum-json-codes). See §5.2.1 for the dispositions and reasons.

#### Optional verified write checkout

`Repository\PdoVerifiedTransactionCheckout` is final. It rejects cloning, serialization and restoration.

~~~php
public static function attachExclusive(#[SensitiveParameter] PDO $pdo, ProtectedTransactionCommandCatalog $catalog): self
/** @param Closure(VerifiedTransactionCommandsInterface): VerifiedTransactionDecisionCommand $operation */
public function runOwned(Closure $operation): mixed
public function beginHost(): void
public function runRegisteredCommand(string $commandId, array $bindings = []): int|array
/** @param Closure(VerifiedTransactionCommandsInterface): VerifiedTransactionDecisionCommand $operation */
public function runInHost(Closure $operation): mixed
public function commit(): void
public function rollBack(): void
public function settlement(): VerifiedTransactionSettlementDTO
public function returnForHost(): PDO
public function discardForHost(): void
~~~

`Repository\VerifiedTransactionCommandsInterface` exposes only `runRegisteredCommand(string $commandId, array $bindings = []): int|array`. `Command\VerifiedTransactionDecisionCommand` is final readonly with `bool $isApply` and `mixed $payload` and the factories `apply(mixed $payload = null): self` and `discard(mixed $payload = null): self`. The payload may be false or null and its identity is preserved. The command is a PHP callback result with no JSON contract.

`DTO\VerifiedTransactionSettlementDTO` is final readonly. Its constructor takes the public properties in order, without defaults. Its JSON object uses the same five property names. Each populated enum field projects its stable string code from [§3.6](#36-settlement-enum-json-codes). Each unset field is null.

| Property | Type |
| --- | --- |
| operationOutcome | ?VerifiedTransactionOutcomeEnum |
| operationReason | ?VerifiedTransactionReasonEnum |
| transactionOutcome | ?VerifiedTransactionOutcomeEnum |
| checkoutReason | ?VerifiedTransactionReasonEnum |
| disposition | ?ProtectedTransactionDispositionEnum |

The unbacked `Enum\VerifiedTransactionOutcomeEnum` has `NotStarted`, `PendingHost`, `LocalUndone`, `Committed`, `RolledBack`, `Unknown`. The unbacked `Enum\VerifiedTransactionReasonEnum` has `QualificationFailed`, `StartUnconfirmed`, `ContinuityUnconfirmed`, `SavepointUnconfirmed`, `CallbackFailed`, `CommandFailed`, `CursorUnconfirmed`, `RollbackToUnconfirmed`, `ReleaseUnconfirmed`, `CommitOutcomeUnknown`, `RollbackUnconfirmed`, `HandoffUnconfirmed`, `TransactionLost`, `HostDiscarded`. The settlement carries data without authority to use PDO. Its JSON field names and codes follow the contract above. See [§5.2.2](#522-optional-verified-apply-and-discard).

#### `Repository\PdoOneShotTransactionAttempt` (final, one operation per instance)

The capability was added in `1.1.0` as `PdoTransactionAttempt`; this replacement class is **Added in `1.2.0`** and not in `1.1.0`. It is the current entry point: an opt-in, one-shot write on the Host's own PDO. The callback runs in an owned transaction, or behind an operation savepoint inside an active Host transaction, and the attempt publishes a settlement receipt. Construction performs no I/O. The first call consumes the attempt before any driver call. A second or reentrant call throws `TransactionLifecycleException` before I/O and leaves the receipt unchanged. Serialization and restoration are always refused with `TransactionLifecycleException`, restoration without reading any serialized field. Cloning is rejected by the engine (`Error`, a private `__clone`). No intentionally created native exception exists in this class or in the shared engine.

`PdoOneShotTransactionAttempt` and the deprecated `PdoTransactionAttempt` are both thin final facades over one internal engine, `TransactionAttemptExecution` (`@internal`, not public API). They have the same constructor, methods, signatures, callback and decision semantics, admission, owned and Host savepoint paths, receipt types and evidence; only the lifecycle refusal type differs. The signatures below apply to both.

```php
public function __construct();

/** @template TResult  @param callable(): TResult $callback  @return TResult */
public function run(PDO $pdo, callable $callback): mixed;

/**
 * @template TPayload
 * @param callable(): TransactionDecisionCommand<TPayload> $callback Must return a TransactionDecisionCommand.
 * @return TPayload
 */
public function runWithDecision(PDO $pdo, callable $callback): mixed;

public function settlement(): ?TransactionAttemptSettlementDTO;
```

- `run()` returns the callback result unchanged, including `false`, `null` and a `TransactionDecisionCommand` object, after the work is committed or kept pending in the Host transaction and confirmed.
- `runWithDecision()` returns the command payload unchanged after the requested effect is confirmed, and static analysis carries the payload type from `apply()` or `discard()`, including the default `null`, to this return. Any other callback value is a failure (`TransactionExecutionException`); nothing is committed. The runtime signature stays `mixed`; the generic relationship is a PHPDoc contract.
- `Command\TransactionDecisionCommand` is final and readonly, with a private constructor, the public readonly properties `isApply` (`bool`) and `payload` (`mixed`, documented as the covariant template `TPayload`), and the factories `apply(mixed $payload = null): self` and `discard(mixed $payload = null): self`, documented to return `self<TPayload>` for the payload they receive. It is an independent type, separate from `VerifiedTransactionDecisionCommand`.
- `DTO\TransactionAttemptSettlementDTO` is a final readonly, data-only receipt. Its constructor and public readonly properties are, in order: `ownership` (`TransactionAttemptOwnershipEnum`), `operationOutcome` (`TransactionAttemptOperationOutcomeEnum`), `transactionOutcome` (`TransactionAttemptTransactionOutcomeEnum`), `connectionObservation` (`TransactionAttemptConnectionObservationEnum`), `hostAction` (`TransactionAttemptHostActionEnum`), `failureStage` (`?TransactionAttemptFailureStageEnum`), `cleanupStatus` (`TransactionAttemptCleanupStatusEnum`), `failureSqlState` (`?string`), `failureDriverCode` (`?int`), `cleanupFailureStage` (`?TransactionAttemptFailureStageEnum`), `cleanupSqlState` (`?string`) and `cleanupDriverCode` (`?int`). Its JSON object uses the same keys, with the stable codes in [§3.6](#36-settlement-enum-json-codes) and null where a value is unavailable. It never contains a driver object, message, exception or payload.
- `settlement()` returns null before and during the attempt and the same immutable DTO afterward, including after an exception. The accessor performs no I/O.

Behavior: see §5.2.4.

#### `Repository\PdoTransactionAttempt` (final, deprecated compatibility facade)

Added in `1.1.0`; not in `1.0.0`. **Deprecated, Added in `1.2.0` marking:** use `PdoOneShotTransactionAttempt`. The class keeps its published FQCN, signatures, behavior and messages unchanged: a second or reentrant call throws `LogicException` before I/O and leaves the receipt unchanged, serialization and restoration throw `LogicException`, and cloning is rejected by the engine. These native refusals are why it cannot be corrected in place: `MaatifyException` extends `RuntimeException`, so one object cannot also be a `LogicException`, and changing the thrown type would break published catch behavior. It is a facade over the same internal engine; it adds no second implementation. A repeated explicit call of its constructor neither resets nor errors. See [DEPRECATIONS.md](DEPRECATIONS.md).

Migration: replace `new PdoTransactionAttempt()` with `new PdoOneShotTransactionAttempt()` and catch `Exception\TransactionLifecycleException` (or `PhpPersistenceExceptionInterface`) instead of `LogicException` for a repeated, reentrant or serialized use.

#### `Exception\InvalidTransactionConfigurationException` / `Exception\TransactionExecutionException` / `Exception\ProtectedTransactionException`

See §6.1.

#### Safe Matched Mutation

`Criteria\SafeMatchedMutationPlan` is a final readonly Host-reviewed target description. Its constructor validates ASCII identifiers, a non-empty list of writable columns, case-insensitive uniqueness, and exclusion of the key column. Invalid plans throw `InvalidTransactionConfigurationException` before I/O.

```php
public function __construct(string $schema, string $table, string $keyColumn, array $writableColumns)
```

`Repository\PdoSafeMatchedMutationAttempt` is final. **Current design (Added in `1.2.0`):** create each attempt with `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` ([lifecycle refusals](#matched-mutation-lifecycle-refusals)) and keep it to inspect its receipt if the operation throws. The plan may be reused in new attempts. **Compatibility:** `new PdoSafeMatchedMutationAttempt()` is the construction published in `1.0.0` and `1.1.0`; it keeps working with its native `LogicException` lifecycle refusal and is deprecated for new code (DEP-002). The factory is not in `1.1.0`.

```php
public function run(PDO $pdo, SafeMatchedMutationPlan $plan, int $key, array $assignments, MatchedMutationOwnershipEnum $ownership): bool
public function settlement(): ?MatchedMutationSettlementDTO
```

The key is a positive integer representable by PHP and valid for the declared column. Assignments form a non-empty map of exact approved names to int, string, bool or null. `MatchedMutationOwnershipEnum` has `Owned` (`OWNED`) and `JoinHost` (`JOIN_HOST`). A second `run()` on the same default instance (the published behavior) raises `LogicException` without replacing the initial receipt; an attempt from [`withLifecycleFailures()`](#matched-mutation-lifecycle-refusals), added in `1.2.0`, raises `TransactionLifecycleException` instead. `settlement()` returns null before and during the attempt, and the same terminal receipt thereafter.

`DTO\MatchedMutationSettlementDTO` is final readonly. Its constructor takes these public properties in the shown order without defaults. Its JSON object uses the same names and order. Enum fields project the stable backed codes below; null fields remain null. The receipt records the disposition observed for this PDO during the attempt. It carries no PDO or statements and supplies no transferable authorization or permission to replay.

| Property | Type |
| --- | --- |
| operationOutcome | MatchedMutationOperationOutcomeEnum |
| transactionOutcome | MatchedMutationTransactionOutcomeEnum |
| disposition | MatchedMutationDispositionEnum |
| failureStage | ?MatchedMutationFailureStageEnum |
| sqlState | ?string |
| driverCode | ?int |

| Enum | PHP cases and stable codes |
| --- | --- |
| MatchedMutationOperationOutcomeEnum | NotRun → NOT_RUN, NoMatch → NO_MATCH, NoWrite → NO_WRITE, PendingHost → PENDING_HOST, Committed → COMMITTED, RolledBack → ROLLED_BACK, LocalUndone → LOCAL_UNDONE, Unknown → UNKNOWN |
| MatchedMutationTransactionOutcomeEnum | NotObserved → NOT_OBSERVED, HostActive → HOST_ACTIVE, HostLost → HOST_LOST, Committed → COMMITTED, RolledBack → ROLLED_BACK, Unknown → UNKNOWN |
| MatchedMutationDispositionEnum | NoAccess → NO_ACCESS, IdleConfirmed → IDLE_CONFIRMED, HostActiveConfirmed → HOST_ACTIVE_CONFIRMED, DiscardRequired → DISCARD_REQUIRED |
| MatchedMutationFailureStageEnum | Admission → ADMISSION, Probe → PROBE, Begin → BEGIN, Savepoint → SAVEPOINT, Read → READ, Update → UPDATE, Release → RELEASE, RollbackTo → ROLLBACK_TO, Rollback → ROLLBACK, Commit → COMMIT, Confirmation → CONFIRMATION |

`Exception\MatchedMutationExecutionException` implements the package marker. It exposes readonly `failureStage` (`MatchedMutationFailureStageEnum`), `sqlState` (`?string`) and `driverCode` (`?int`). See [§5.2.3](#523-safe-matched-mutation) and [§6.1](#61-transaction).

#### Safe Matched Mutation by complete unique identity

Added in `1.1.0`; not in `1.0.0`. It generalizes the single positive integer target to a complete unique identity of one or several columns, with the same attempt, receipt, enums and exception. Everything above stays exactly as published.

`ValueObject\MatchedMutationIdentityDomain` is final readonly and is created only by its three factories. It declares the value and equality domain of one identity column, never SQL.

```php
public static function integer(mixed $minimum, mixed $maximum): self  // int|string bounds, canonical base-10
public static function text(): self
public static function binary(): self
```

`Criteria\SafeMatchedIdentityMutationPlan` is a final readonly, reusable, Host-reviewed target description.

```php
public function __construct(string $schema, string $table, array $keyColumns, array $writableColumns)
// $keyColumns: non-empty exact column name => MatchedMutationIdentityDomain, in key order
// $writableColumns: non-empty list of exact names, unique ignoring case, excluding every key column
```

`Repository\PdoSafeMatchedMutationAttempt::runByIdentity()` is added to the existing final class.

```php
public function runByIdentity(PDO $pdo, SafeMatchedIdentityMutationPlan $plan, mixed $identity, array $assignments, ?MatchedMutationOwnershipEnum $ownership = null): bool
```

- **Identity:** PHPDoc `int|string|array<string, int|string>`; `mixed` at runtime so that a bool, float, null or object is refused and never coerced. A scalar is valid only for a plan with one identity column. Otherwise pass the exact column name => value map in any order; a missing, extra or differently cased name is refused. Every refusal happens before the connection claim and before any I/O, with the usual `NoAccess` receipt.
- **Domains:** `integer` accepts an int or a canonical base-10 string (`0`, or digits without leading zeros, optionally negative; no `-0`, plus sign, whitespace, exponent or fraction) inside its declared closed range, which lies between `-9223372036854775808` and `18446744073709551615`, so a value beyond `PHP_INT_MAX` is exact. `text` accepts a string of any content, including numeric-looking text and the empty string, compared by the column's own equality, collation and encoding, with no case or trim change and no numeric conversion. `binary` accepts a string of bytes compared byte for byte, including NUL and bytes that are not valid text.
- **One predicate:** the plan and the normalized values build one complete predicate over all identity columns that the locking read and the UPDATE both use. Values are typed parameters and never SQL text. Integers inside the PHP range bind as ints and others as exact decimal text; binary values bind as hexadecimal text decoded by the engine, so no byte depends on the connection character set. The locked read returns the identity columns. The attempt requires zero or one row, proves the row's identity in the declared domain (an integer equals the requested value exactly, a binary equals the requested bytes, a text value is a string and never a coerced number; when the Host has set `PDO::NULL_EMPTY_STRING`, a null fetched for a text component, or for a binary component of requested empty bytes, is read as the existing empty value of that NOT NULL column, and any other null stays a refusal. The attempt never changes the Host's attribute), reaches EOF and releases the cursor before it sends the UPDATE. A second row or a row of the wrong shape fails before the UPDATE. The library reports only the contradictions that this read can show. It does not introspect or certify the column type, the unique key or the collation, so the Host-reviewed schema stays the guarantee: a domain that contradicts the real column without a visible symptom is not detected, for example a numeric column declared as text while `PDO::ATTR_STRINGIFY_FETCHES` makes the driver return strings.
- **Ownership:** `null` selects the path at admission, after the claim and before any transaction control: the transaction state is observed before and after the fully released session probes, an idle session with autocommit enabled is Owned, and an active transaction under the Host's authority is JoinHost. An idle session with autocommit off, or an explicit mode that does not match a stable state, is refused as `NoAccess` and never falls back. For the identity entry point, automatic or explicit, a transaction state that changed between the admission observations is not a mode choice even when the final state happens to match the requested mode: it is refused before any transaction control or work as `DiscardRequired`, with `HostLost` when a Host transaction vanished and `Unknown` otherwise. The published integer `run()` keeps its documented admission order and behavior. The Host's serialized use, authority over an active transaction and the effective settings remain its prerequisites; the library cannot infer them from `inTransaction()`. Passing `Owned` or `JoinHost` keeps the exact published meaning. The published enum gains no case.
- **Result:** `true` after a matched, accepted UPDATE (including an unchanged value, with either FOUND_ROWS setting) and confirmed settlement: committed in Owned, pending in the Host's transaction in JoinHost. `false` after an empty locked read and confirmed settlement. Absence holds only at the read. The affected-row count never decides existence.
- **Connection:** the exact `PDO` or `Pdo\Mysql` object, driver `mysql`, non-persistent, default statement class, with multi-statements disabled at construction by the Host (`Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`): the library never changes Host settings. Unlike the integer path, every native or emulated and buffered or unbuffered combination is admitted, with Exception, Silent and Warning error modes. Session, claim, probes, savepoint, evidence, receipt, disposition and failure rules are those of §5.2.3. The integer `run()` keeps its native buffered requirement.
- **Sensitive values:** the identity and the assigned values are marked `#[SensitiveParameter]` through the plan, the normalized target, the driver and the execution, so they do not appear in the arguments of the library's frames when exception arguments are enabled. Receipts never carry values, SQL or raw driver text. Driver messages and the Host's own frames are outside this promise.
- **Lifecycle:** one instance serves one call of either entry point. A second or reentrant call on a default instance throws `LogicException` before I/O and keeps the first receipt. The `withLifecycleFailures()` and `withGuardedNonStrict()` attempts, added in `1.2.0`, throw `TransactionLifecycleException` instead ([lifecycle refusals](#matched-mutation-lifecycle-refusals)).
- **Host prerequisites:** a permanent InnoDB table with a complete PRIMARY or UNIQUE key over exactly the declared NOT NULL columns, the declared domains, values representable in the connection and column encoding, no temporary shadow or trigger or cascade that changes the identity or effects outside the contract, and authorization. A nullable identity, an exact decimal or temporal identity, a prefix or expression key, an upsert, a conditional update and a multi-row mutation are not part of this capability. See [DEC-045](docs/decisions/DEC-045-matched-mutation-by-complete-identity.md) and the [runnable example](examples/safe_matched_identity_usage.php).

#### Matched mutation lifecycle refusals

Added in `1.2.0`; not in `1.1.0`.

```php
public static function withLifecycleFailures(): self;
public function __construct(); // deprecated marker only (DEP-002): no parameters, no work, never resets state
```

`withLifecycleFailures()` is an additive factory on `Transaction\Repository\PdoSafeMatchedMutationAttempt` that returns a fresh strict-policy attempt. Admission, strict-only eligibility, defaults, results, receipts and exceptions are those of the default instance for **both** `run()` and `runByIdentity()`. Only the refusal of an attempt that has already started differs: it throws `Transaction\Exception\TransactionLifecycleException` (a `SystemMaatifyException` with `PhpPersistenceExceptionInterface`, the exception introduced for [§5.2.4](#524-optional-transaction-attempt); no new exception type). `withGuardedNonStrict()` uses the same refusal for both entry points and keeps its other rules unchanged: non-strict admission for `runByIdentity()` only, and the integer `run()` strict-only. This amends the earlier, never published, native refusal of that factory ([DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md), superseding DEC-047).

- **Shared one-shot state:** one started state serves both entry points. The refusal happens before input validation, claim, driver access or any I/O, and it replaces neither the first receipt nor the first failure. A repeated or reentrant call may carry another PDO; that PDO is never covered by the receipt and the refusal grants no recovery or reuse entitlement.
- **Provenance:** an external `Throwable` of any type escapes unchanged, even a `TransactionLifecycleException`. The origin of a throw, not its caught type, decides whether it is a lifecycle refusal created by this class.
- **Receipt boundary:** `settlement()` and the Host action its disposition names belong only to the first attempted invocation and the PDO that invocation used (null while that call still runs). A refused repeated or reentrant call never touches its PDO, which may differ from the first; it is not covered by the receipt, and the receipt grants no recovery or reuse authority for it, for a clone or for a restored receipt on another PDO. A fresh ordinary clone is an independent new attempt, not a reset of a consumed object. The refusal precedes this library's validation, claim and driver access; PHP's own argument type checks happen first.
- **Default instances:** `new PdoSafeMatchedMutationAttempt()`, an instance restored from a payload of the published `1.0.0` or `1.1.0` class, and an object allocated without its constructor keep the native `LogicException('A matched mutation attempt can only be started once.')`, the same type and message as published. The [published classes](https://github.com/Maatify-ltd/php-persistence/blob/v1.1.0/src/Transaction/Repository/PdoSafeMatchedMutationAttempt.php) cannot be corrected in place because `MaatifyException` extends `RuntimeException` while `LogicException` extends `Exception`; one object cannot satisfy both, so changing the thrown type would break `catch (LogicException)` handlers.
- **Instance-local policy:** the choice is a private flag of the instance (`lifecycleFailures`), with a default that equals the legacy behavior; a set `guardedNonStrict` flag also selects the corrected refusal, so every guarded instance refuses with the package type whatever its other field holds. No constructor argument, public property or global switch exists, and no method resets it. A repeated explicit `__construct()` call is a no-op that neither revives a consumed attempt nor changes the policy. Ordinary `clone` and a supported `serialize()`/`unserialize()` round trip of an attempt keep its policy, consumption and receipt; a restored fresh attempt is still fresh. The package adds no `__clone`, `__serialize` or `__unserialize` hook and promises no serialization format: an arbitrary forged payload is not a security boundary.
- **Released-byte evidence (scope):** the two measured fixtures, a fresh attempt and an attempt consumed by an admission refusal (receipt `NoAccess`/`Admission`), generated by executing the actual `v1.0.0` and `v1.1.0` sources, have identical bytes with the fields `started` and `receipt` only. Restored under the `1.2.0` class they get the default policy, neither opted in nor uninitialized, and the consumed one refuses with the legacy `LogicException` and keeps its receipt. No other receipt shape and no real database settlement was measured, and no claim about other payloads is made.
- **Representation deltas (additive):** the class now declares an explicit no-op constructor (an observable Reflection and member-inventory difference: the Stable `1.0.0` and `1.1.0` tags declare none) and carries two more private fields than those tags: `lifecycleFailures` and `guardedNonStrict`, which no release before `1.2.0` contained. The package does not promise identical private serialization bytes. The evidence is same-version round trips and old-to-new restoration; downgrade (new payload read by an old release) is not promised, and the serialized format is not a contract.
- **Intermediate pre-U2 state:** a legitimately serialized object of the D1 class as it stood before the lifecycle unit (`guardedNonStrict` set, no `lifecycleFailures` field), a state that was never part of a published release, restored under the `1.2.0` class keeps non-strict admission for `runByIdentity()` and refuses with the package type. This is a lifecycle delta of that unreleased intermediate state only, covered by a focused fixture, and no compatibility guarantee for intermediate unreleased states is created.
- **Deprecation (DEP-002):** only the default construction and its legacy lifecycle contract are deprecated, by `@deprecated` on the explicit no-op constructor. `run()`, `runByIdentity()`, `settlement()`, the plans, the receipt, PHP's `LogicException` type and the new factories are not deprecated. No runtime `E_USER_DEPRECATED`, no removal in a minor or patch release. See [DEPRECATIONS.md](DEPRECATIONS.md).
- **Migration:** `new PdoSafeMatchedMutationAttempt()` becomes `PdoSafeMatchedMutationAttempt::withLifecycleFailures()`; a `catch (LogicException)` meant for a repeated or reentrant use becomes `catch (TransactionLifecycleException)`. `catch (PhpPersistenceExceptionInterface)` is broader (it also catches `InvalidTransactionConfigurationException` and `MatchedMutationExecutionException`) and is not an equivalent of the lifecycle catch. A deliberately broader `LogicException` catch, for example one meant for an external `LogicException`, stays valid. The class identity is unchanged, so no `instanceof` or type-hint migration is needed. The factories allocate through the deprecated constructor only as a no-op and select their policy before exposing the object (Public Contract Evolution §7, bounded internal allocation); this is no recommendation to use the legacy profile.

#### Guarded non-strict matched identity mutation

Added in `1.2.0`; not in `1.1.0`.

```php
public static function withGuardedNonStrict(): self;
```

This additive factory on `Transaction\Repository\PdoSafeMatchedMutationAttempt` returns a fresh one-shot attempt with no receipt yet. Register the factory once if needed and call it for each operation. Only its `runByIdentity()` opts into a non-strict session; `new PdoSafeMatchedMutationAttempt()` and every legacy `run()` remain strict-only. It also uses the [`TransactionLifecycleException` refusal](#matched-mutation-lifecycle-refusals) for both entry points, unlike a default instance. A factory-created attempt on a strict session follows the unchanged strict path. Strict and no-match paths execute no additional diagnostic SQL. This factory is not in Stable `1.1.0`.

Every other admission rule and Host prerequisite of the identity entry point remains required: exact eligible PDO class and attributes, stable session/ownership, a reviewed permanent InnoDB schema, declared domains and a complete unique key, authorization and application validation. The factory neither changes session settings or connection attributes nor adds hints. It does not provide strict-mode equivalence or certify lossless storage.

For an eligible non-strict session with a locked match, the shared driver precreates constant `SHOW COUNT(*) WARNINGS` before preparing the ordinary, original-mode typed UPDATE. It holds both statements through capture, dispatches the UPDATE once, validates its row count as 0 or 1, and confirms UPDATE cursor release. Before any confirmation or other SQL, it executes the precreated diagnostic, reads exactly one nonnegative lossless integer count, confirms EOF and cursor release, and accepts only zero. It reads no diagnostic details, subtracts no counts and has no whitelist. A matched zero-change UPDATE remains `true` after settlement; an empty locked read remains `false` only after confirmed settlement.

A library-detected nonzero or malformed diagnostic count, or an unacknowledged diagnostic driver return, fails with the existing `MatchedMutationExecutionException` at `MatchedMutationFailureStageEnum::Update`. When the first failure is a genuine driver or Host `Throwable` thrown during diagnostic preparation, execution, fetch or cursor release, it escapes unchanged instead; a later cleanup failure never replaces the first failure. A counted diagnostic alone fabricates neither SQLSTATE nor driver code; genuine driver evidence and the receipt failure stage follow the existing capture and settlement rules. After UPDATE dispatch the effect stays unknown until the existing settlement machinery proves it; only safe cursor/transport/session evidence permits local undo. An unconfirmed cursor, transport or end can require `DiscardRequired` and retention of the claim, with no blind cleanup or retry. Read the unchanged receipt before further SQL; `NoAccess` grants no authority and `DiscardRequired` stops every alias.

**Diagnostic limits:** legitimate counted warnings or notes, such as DECIMAL rounding with `sql_notes=1`, fail too. `sql_notes=0` can hide notes and their conversions; zero counted diagnostics is not a proof of lossless assignment or strict equivalence. Host domain, schema and storage rules remain necessary. See [DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md) (superseding [DEC-047](docs/decisions/DEC-047-guarded-non-strict-matched-mutation.md), which keeps the historical D1 rationale), [usage](docs/guides/USAGE_GUIDE.md#guarded-non-strict-matched-identity) and the [Basic and Professional runnable example](examples/guarded_non_strict_matched_identity_usage.php).

#### Optional bound matched identity mutation

Added in `1.2.0`; not in `1.1.0`. [DEC-051](docs/decisions/DEC-051-bound-matched-identity-attempt.md) owns the Basic use of one reusable owner and a fresh attempt per operation, Owned outside a root. [DEC-052](docs/decisions/DEC-052-matched-mutation-failure-evidence.md) adds exact failure evidence (`failureOf()`). [DEC-053](docs/decisions/DEC-053-bound-matched-root-child-transaction.md) adds the Professional root transaction with sequential children (`newTransaction()`). [DEC-054](docs/decisions/DEC-054-bound-matched-resource-scopes.md) adds resource scopes, trusted Host work and the composite stop (`scope()`, `hostWork()`, `stopAfterCompositeFailure()`). [DEC-055](docs/decisions/DEC-055-bound-matched-integer-lookup.md) adds the integer lookup (`runByIntegerLookup()`).

```php
final class PdoMatchedMutationOwner
{
    public static function strictIdentity(PDO $pdo): self;
    public static function guardedNonStrictIdentity(PDO $pdo): self;
    public function newAttempt(): PdoBoundMatchedMutationAttempt;
    public function newTransaction(): PdoBoundMatchedMutationTransaction;
    public function isStopped(): bool;
    public function failureOf(PdoBoundMatchedMutationAttempt $attempt, Throwable $failure): ?MatchedMutationFailureEvidenceDTO;
    public function scope(callable $work): mixed;
    public function hostWork(callable $work): mixed;
    public function stopAfterCompositeFailure(Throwable $first, ?callable $cleanup = null): void;
}

final class PdoBoundMatchedMutationAttempt
{
    public function runByIdentity(
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        mixed $identity,
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership = null,
    ): bool;
    public function runByIntegerLookup(
        PDO $pdo,
        SafeMatchedIdentityMutationPlan $plan,
        mixed $identity,
        array $assignments,
        ?MatchedMutationOwnershipEnum $ownership = null,
    ): bool;
    public function settlement(): ?MatchedMutationSettlementDTO;
}

final class PdoBoundMatchedMutationTransaction
{
    public function run(callable $work): mixed;
    public function settlement(): ?TransactionAttemptSettlementDTO;
    public function transactionOutcome(): ?TransactionAttemptTransactionOutcomeEnum;
    public function failureOf(Throwable $failure): ?TransactionAttemptSettlementDTO;
}
```

All three classes (the owner, the attempt and the root) are final and have a private constructor: the owner exists only from its two factories, an attempt only from `newAttempt()` and a root only from `newTransaction()`. None can be cloned (the engine refuses it), and explicit serialization and restoration of each are refused with `TransactionLifecycleException`, without reading any serialized field. An object that no factory or owner created is refused the same way before any driver access. The owner is reusable; each attempt and each root it issues is one-shot.

- **Compose once, run per operation.** Register one owner for the exact PDO with the strict or the guarded non-strict profile, keep the reusable `SafeMatchedIdentityMutationPlan`, and call `newAttempt()` for each operation. Registration is memory only: it sends no SQL, reads no attribute, changes no PDO or session setting and grants no authority. The owner refers to the PDO weakly and the Host keeps ownership, serialized use and disposal. At most one live registration exists for a PDO; a second one, and a connection that is claimed, leased or retired, are refused with `InvalidTransactionConfigurationException` before any driver call.
- **Same matched window.** `runByIdentity()` uses the same plan, identity domains, assignment validation, admission rules, result and `MatchedMutationSettlementDTO` as `PdoSafeMatchedMutationAttempt::runByIdentity()`. The guarded profile keeps its zero counted diagnostics rule; neither profile changes a connection setting. There is no legacy integer-key `run()` entry point.
- **Integer lookup (STOP-2, DEC-055).** `runByIntegerLookup()` takes the same parameters, `#[SensitiveParameter]` carriers, ownership, contexts (Basic, Basic scope, root child, subordinate scope), profiles, receipt, evidence and handoff as `runByIdentity()`, and shares the attempt's one invocation with it: a call of either after the first is refused as a repeat with `TransactionLifecycleException`, whatever the order. Only a plan with exactly one integer identity column qualifies; a composite, text or binary plan is refused with `InvalidTransactionConfigurationException` before any connection access. The identity is a scalar or the exact one-column map whose value is a canonical integer (an `int`, or a canonical base-10 string with an optional leading minus for a nonzero value and no plus sign, leading zeros, exponent or whitespace, `-0` excluded, as for `runByIdentity()`) inside the BIGINT envelope from `-9223372036854775808` to `18446744073709551615`; anything else is refused the same way and never coerced. Inside the plan's declared range the call is exactly `runByIdentity()`. Outside it, the declared range is neither widened nor used to refuse: the same admission, lease and window run and the same locking `SELECT … FOR UPDATE` is sent with the same predicate and lossless typed binding. An empty read is the ordinary absence with no UPDATE and the ordinary absence receipt (Basic or Basic scope `NoMatch`/`RolledBack`/`IdleConfirmed`; root child or subordinate scope `NoMatch`/`HostActive`/`HostActiveConfirmed`): `false` is returned only after the actual empty locking read with confirmed end of results, the confirmed cursor release, the continuity proof, the acknowledged settlement and the authentic handoff, exactly as for an in-range absence. A failure before or during any of them (an external Throwable, an unconfirmed step, a failed recovery or handoff) stays that failure and is never turned into `false`; no rollback or clearance is guaranteed beyond what the existing settlement reports. Any row it returns, even one with the exact requested value, is an observed contradiction of the declared-domain and exact-lookup premise (not a proof of unequal values or of a specific schema cause) and is refused before any UPDATE with `MatchedMutationExecutionException` at stage `Read`, evidence `LibraryDetected` at `TargetReadValidation` with no SQLSTATE or driver code and no duplicate fact, and then the existing recovery and settlement rules, with no guaranteed rollback or clearance. The library never introspects or certifies the schema and never decides an absence without the read: a column wider than declared can still match a valid in-range request, and an empty outside read proves nothing about the physical range. The outside-range path is computed from the plan, never chosen by the caller. `runByIdentity()` keeps refusing an out-of-range value at admission.
- **Basic: Owned outside a root.** This bullet describes the standalone Basic use, outside every owning frame of this owner (no root callback and no resource scope); the binding, receipt and failure bullets that follow state their child rules where they differ. A null or explicit `Owned` ownership runs an owned transaction on an idle connection with autocommit enabled; a `true` result is the accepted UPDATE after the confirmed commit and the receipt is `IdleConfirmed`. An explicit `JoinHost`, and a connection that already has an active transaction, are refused with `InvalidTransactionConfigurationException`: nothing is joined and nothing falls back. Mind the difference from the unbound entry point, whose null ownership may join an active Host transaction. Inside the authentic current callback of this owner's own root the same attempt is a child: an automatic (`null`) or explicit `JoinHost` ownership is a child, an explicit `Owned` is refused, a `true` result is `PendingHost` and its receipt is `HostActiveConfirmed` (see Children below). The owner is reusable and registers one exact PDO: `strictIdentity()` and `guardedNonStrictIdentity()` register it, and `newAttempt()` and `newTransaction()` each issue a fresh object in memory, any number of times. Each issued attempt and each issued root is one-shot and has its own serialization, lifecycle and failure contract; the owner itself is not. Inside the authentic current callback of this owner's Basic resource scope (S1-U4, below) an attempt is still a Basic `Owned` operation, not a child: it takes one sequential operation lease under the scope's lease instead of the exclusive lease, runs the existing matched Owned window **without a witness** (its own `START`, its own explicit end), and its `IdleConfirmed` handback releases only that operation lease while the scope keeps holding the connection; the scope itself sends no transaction control. A witness savepoint belongs only to the verified generic transaction attempt and to the root. Inside a subordinate scope of a root the attempt is a `JoinHost` child of that root, as described under Children. In both scopes its admission must observe the session the frame verified, in the frame's expected state (idle for a Basic scope, active inside a root): a contradiction of either, or a failed eligibility predicate under that already qualified frame, is a loss of the frame's resource, never a standalone `NoAccess` refusal (see Payload and stops).
- **Exact binding and authority.** The first call is consumed before any validation. The PDO passed must be the owner's exact object; another object is refused in memory. Standalone, outside every owning frame of this owner, the attempt then takes the owner's exclusive lease in memory, which is refused while another operation holds the connection or a legacy capability has claimed it, and proves eligibility and an idle session under that lease before any transaction control. The mode (Basic or child) is selected at invocation in the authentic callback, not when the attempt is issued, and issuing it performs no I/O and takes no lease; inside the authentic current callback of this owner's root it takes one sequential child lease under the root's lease instead, never the root lease itself, and inside the authentic current callback of a resource scope of this owner it takes one sequential operation lease under that scope's lease (a Basic `Owned` operation in a Basic scope, a child of the root in a subordinate scope). Every driver interaction after that, including attribute reads, cursor release and diagnostic reads, first confirms in memory that this exact lease is current and that the connection is neither retired nor stopped; the check sends no SQL. Holding the current token is ownership of that token only: while a stop or a retirement is recorded it grants no driver clearance, so every driver interaction is refused in memory even for the token holder, who can still hand its own token back.
- **Receipt and handoff.** `settlement()` is null before and during the call, then the same immutable `MatchedMutationSettlementDTO`, once, even after a failure. Before the result returns or the failure escapes, the attempt settles exactly its own lease. With its current lease and no stop or retirement, a Basic attempt's `IdleConfirmed`, a child's `HostActiveConfirmed` (which releases only its own child lease), a Basic scope operation's `IdleConfirmed` (which releases only its own operation lease and never the scope's) and an attempt's own known refusal that sent nothing to settle (`NoAccess`) hand it back, while any other outcome retires the connection while the PDO object lives (a known refusal before any lease was taken touches nothing), including an uncertain failure before the engine ran, which publishes `NotRun`, `NotObserved` and `DiscardRequired`. The handoff is authenticated: it names the exact transition of exactly this lease. If the lease is missing or no longer current, the handoff fails closed. Nothing of another participant is touched, the confirmed COMMIT or ROLLBACK facts stay but the disposition becomes `DiscardRequired`, the owner reads as stopped, the receipt invents no `failureStage`, SQLSTATE or driver code for a handoff-only failure after an engine result (they stay null when none was recorded), a first Throwable still escapes unchanged, and without one the call throws one `TransactionExecutionException`, which is also the terminal record's first Throwable, instead of returning normally. The loss also records a sticky stop in the same internal registry, separate from any lease: no new owner and no new lease can be taken for that PDO object, even after the owner is gone or another holder's lease ends, and every attempt the stopped owner issued earlier is refused in memory before any driver call. The stop never releases, retires or overwrites a lease that belongs to someone else. A stop already recorded when an attempt finalizes is treated like a lost handoff even if its own token is still current: it may end its own possession, but it never publishes `IdleConfirmed` or a normal result. The COMMIT or ROLLBACK facts and a first Throwable are kept, the disposition becomes `DiscardRequired`, and without a first Throwable it throws the one `TransactionExecutionException` and keeps the stop. The four outcomes differ: a successful own handback releases the lease; a known `NoAccess` refusal releases it without claiming anything about other claims; an own retirement keeps the connection retired while the object lives; a sticky stop restricts the connection without seizing another participant's token. `NoAccess` means that no workload was admitted; a known refusal before any lease was taken touches no lease, and with its own current lease it hands back only that one, which proves nothing about an active or idle state. It grants no authority, is no clearance, does not prove that no admission read was sent, and does not prove that the connection is free of other claims (a lease taken and returned after a known refusal also publishes it). A retirement is not cleared by a new attempt, a new owner, destruction of the owner, unwinding or garbage collection, and `isStopped()` then answers true. `isStopped()` answers true for this owner's retirement, for an operation of this owner that lost its authority without an authentic handoff, for a sticky stop recorded for the connection object by any registration, and for a collected connection. False is never a clearance and never proof that the connection is usable; an opaque legacy claim is a conflict, not a retirement.
- **Failures.** A repeated or reentrant call, and an unissued object, throw `TransactionLifecycleException` before any driver access and leave the first receipt and every lease untouched, even for another PDO; the first receipt describes only the first invocation and its PDO and is never used to interpret a later call. An owner can issue any number of attempts, each running once. A lost or stale gate raises the engine's `MatchedMutationExecutionException` before the next driver interaction, and a missing handoff after a normal engine result raises the existing `TransactionExecutionException`, never `TransactionLifecycleException`; neither adds an exception type. A foreign PDO, `JoinHost` outside a root, `Owned` inside a root callback, invalid identity or assignments, an ineligible connection or a busy, claimed or retired connection throw `InvalidTransactionConfigurationException` with a `NoAccess` receipt. A child whose outcome is not a confirmed active Host transaction (or its own known refusal) retires the connection. The first genuine driver or Host Throwable, and the engine's `MatchedMutationExecutionException`, escape unchanged and are never replaced; only when the library itself must create the failure at that final check is it a `TransactionExecutionException`, whose message names the child. That receipt grants no new authority; it is not a history of claims, since a lease of this attempt may have been taken and returned after a known refusal. The engine's `MatchedMutationExecutionException`, and a genuine driver or Host `Throwable`, escape unchanged; the first one keeps its exact identity and a later cleanup failure never replaces it. A `Throwable` is never reclassified by its type, even an external `TransactionLifecycleException`.
- **Root transaction with sequential children (S1-U3, DEC-053).** `$root = $owner->newTransaction();` issues a fresh one-shot root, memory only; `$root->run(static function (PdoMatchedMutationOwner $context): mixed { ... })` passes the same owner exactly once to the callback and returns the callback's payload only after the root's confirmed `COMMIT` and the authentic handback of its own lease. A `false` or `null` payload is not a rollback command: throw to request a rollback. Successful child work can therefore commit despite a `false` payload, when the root's own commit is confirmed (authority current, no pending child, proofs holding); if every row must match, the Host must reject explicitly by throwing. There is no decision command and no retry, and no nested or overlapping root on one connection (the reusable owner issues further roots one after another): a repeated, reentrant or unissued call throws `TransactionLifecycleException` before any I/O and never replaces the receipt.
  - **Admission and lifecycle.** The root takes the owner's exclusive lease, proves an idle same-session connection (autocommit on, READ-COMMITTED or REPEATABLE-READ, read-write, foreign key and unique checks on, strict or the owner's guarded non-strict profile, exact native `PDO`/`Pdo\Mysql`, mysql, non-persistent, default statement class) under error mode `EXCEPTION`, `WARNING` or `SILENT`, then runs the verified Owned lifecycle of the one-shot attempt engine: `START TRANSACTION READ WRITE`, same-session and witness-savepoint proof, the callback, witness release and, only while the root's authority is current, no child is pending and every preceding step and proof succeeded, one `COMMIT AND NO CHAIN NO RELEASE` after a normal return (a callback failure requests a `ROLLBACK` instead, sent only on the same conditions and never guaranteed) and an idle confirmation. An acknowledged end stays acknowledged if the idle confirmation or the handoff then fails, and the payload returns only after the verified settlement and the authentic handback. A reply lost for START or for the end is never followed by a blind end. A raw active transaction is detected by the admission reads, which precede any transaction control or write; a foreign, legacy or unbound claim, a nested root and a reentry are refused in memory before any I/O; a known refusal sends no transaction control and hands back only its own lease.
  - **Children.** Inside the authentic current callback of this owner's root, an attempt issued by the same owner and invoked inside that authentic current callback (automatic `null` or explicit `JoinHost` ownership) is a sequential child under a child lease; an explicit `Owned` is refused. A child `true` is `PendingHost`: it is not committed, its `MatchedMutationSettlementDTO` and its `failureOf` evidence (including E1) stay as they were when it returned and are never rewritten by the root's end, and, while the root is open, a suitably isolated second connection does not see them. Four facts stay separate: the actual server commit makes the writes durable and can be visible to such an observer even when its reply was lost; the library acknowledges it only for an acknowledged COMMIT (`Committed`, otherwise `Unknown`, and an unacknowledged end is not proof of a rollback or of invisibility); the idle confirmation after the end; and the authentic handback. What an observer reads still depends on its own isolation level and snapshot, and nothing is guaranteed for an arbitrary external reader. A child whose local window is confirmed usable (`HostActiveConfirmed`, or a known refusal) releases only its child lease and does not by itself poison the root; any other child outcome retires the connection. The root sends no SQL while a child is pending or its callback runs. The Host keeps its serialized use of the PDO: a raw alias used inside the callback is outside the library's control and can only be detected through the same-session and active-transaction proofs.
  - **First Throwable and authority.** The exact first Throwable keeps precedence over every later cleanup, diagnostic or handoff failure, and no driver code is copied from a callback or child Throwable into the root receipt. If the authority is stopped, lost or a child is unfinished, the root performs no outer I/O at all, not even a rollback. If the callback swallowed a stop, the root never commits and never returns a payload: the recorded stop cause (kept weakly, so it is available only while that Throwable is still alive), otherwise a `TransactionExecutionException`, escapes. A translated or wrapped Throwable is kept as the root's own first failure, and the original is kept separately by the child that produced it.
  - **Observation and receipt.** `transactionOutcome()` is read-only and memory only: `null` before the call, `NotStarted` before START was dispatched, `Unknown` after dispatch without an acknowledged end, `Lost` only for an established loss, and `Committed` or `RolledBack` as soon as that end was acknowledged, staying so through a failed confirmation or handoff. `settlement()` is `null` before and during the call, then one immutable `TransactionAttemptSettlementDTO` whose `ownership` is `OWNED` once the admitted root began its lifecycle, and `NOT_ADMITTED` with outcome `NOT_STARTED` for a known pre-admission refusal. A known refusal (a new root refused on an already stopped connection, for instance) has host action `NONE`, while an unproved admission (`NOT_ADMITTED` with `NOT_STARTED`, or an admitted root that is stopped or unproved) names `STOP_AND_RECONCILE_CONNECTION`; a `NONE` for a new refusal never clears an earlier stop, nor does a historical receipt, and every acknowledged fact is kept without an invented stage or driver code. `failureOf(Throwable)` returns that same receipt only for the exact first Throwable of this root's first completed invocation, including a known first-invocation admission refusal or the exact translated or wrapped object that escaped its callback, and `null` for anything else: a before-or-during read, a later repeat or reentry refusal, a different or foreign object (a later wrapper or translation of the first included) and a root that finished without a first failure. All of it is historical, grants no authority and stays readable after retirement or collection of the connection.
  - **Limits.** The Host keeps the connection, its serialized use, raw aliases, DDL and other implicit commits inside the callback, transaction or session replacement and open cursors; this is not a PDO sandbox. Resource scopes, `hostWork` and the composite stop are described below (S1-U4, DEC-054). Example: [bound_matched_transaction_usage.php](examples/bound_matched_transaction_usage.php).
- **Resource scopes, trusted Host work and the composite stop (S1-U4, DEC-054).** Three owner methods compose bound matched operations with a Host resource that must be held across them (a named lock, for example). They add no type, DTO, enum or exception, and none is a transaction: a scope sends no `START`, `COMMIT` or `ROLLBACK` and opens no witness.
  - **`scope(callable $work): mixed`, Basic.** Outside any scope or root of this owner, it takes the owner's exclusive lease in memory, then proves under that lease and before the callback the same qualified idle resource as a root (the admission rules above). It passes the same owner to the callback exactly once. An attempt run inside it is a sequential operation under the scope's lease and stays `Owned`: its `true` is committed by its own confirmed end and its `false` follows a settled no-match rollback; its handback leaves the scope's lease held. An explicit `JoinHost` is refused, and so is a root inside a Basic scope. A connection that does not qualify is refused with `InvalidTransactionConfigurationException` after the admission reads and before any workload, and only the scope's own lease is handed back.
  - **`scope()`, Professional.** Inside the authentic current callback of this owner's root it is one subordinate sequential resource scope of that root, under its own scope lease, not a second root or transaction owner: its attempts join the root (`null` or `JoinHost`, a `true` is `PendingHost`), an explicit `Owned` is refused, and its handback never releases or ends the root. The root sends no I/O while the scope, a `hostWork` call, an operation, a cleanup or a library boundary proof is pending: the root's usable authority is restored only by the scope's authentic handback after its proof. When a scope is fenced instead (an unwinding, an abandoned Fiber, a stop), the registry's parent pointer is returned to the root frame as bookkeeping only; the stop stays recorded, so that root never regains usable authority, sends nothing more and returns no payload.
  - **Payload and stops.** Pending means not yet authentically handed back: it covers the callback, every operation, `hostWork` call and cleanup, and also the library's own boundary proof and the scope's handback; observing the owner (`isStopped()`, `failureOf()`) and issuing an attempt are not access. The current scope or root callback itself is the one place where its own sequential participating work (operations, `hostWork`, a nested Professional scope of a root, a composite stop) may start, one after another; overlapping work is refused. This is no sandbox: raw aliases stay the Host's responsibility. Scopes never nest or overlap, and one cannot start while an operation, `hostWork`, cleanup or proof is pending; those refusals are `TransactionLifecycleException`, made in memory before any driver access. The payload returns only after the callback returned, no stop was recorded and the same session was proven again in its expected state (idle for Basic, active inside a root) under the scope's own authority. Every bound operation run inside a scope must use the same session the scope verified at admission, in the frame's expected state; another session, a positively observed contradicting transaction state (an active transaction in a Basic scope, an ended one inside a root) and a failed eligibility predicate under the already qualified frame are each a loss of the frame's resource, decided before any transaction control: the operation's receipt is `DiscardRequired` (no `NoAccess`, no invented driver evidence), it retires the connection and the frame is stopped, so the next `hostWork` or cleanup is refused and the scope returns no payload. A known refusal outside every frame stays the ordinary `NoAccess` refusal. This is an observed-loss rule, not detection of arbitrary hidden raw alias interference. A proof read is followed by a fresh in-memory check of the frame's authority, so authority lost during the last read gives no payload. A library-detected or driver-returned failure of the proof read is a `TransactionExecutionException` whose previous is that matched failure; a session or state mismatch and a lost gate found by the proof itself are a `TransactionExecutionException` with no matched previous; an external Throwable of a driver or Host call escapes unchanged. A completed failure and unfinished work are different. A callback or library proof that threw has returned control: the stop is recorded first, then its own phase ends with no clearance, so the Host may still report that same primary from the still-current frame and get zero cleanup. Work that never returned (a destroyed or suspended Fiber) keeps its phase pending and is fenced: no probe, no end, no payload, it is never taken as a normal handback, and a late continuation restores nothing. A later terminal retirement may discard the phase bookkeeping; the connection stays retired and nothing is reopened. The earliest recorded cause always wins as the recorded cause: a later report, a retired operation or the root's end never replaces it. What escapes differs by path: a Throwable that actually escapes the callback escapes itself, unchanged; a callback that returned after a swallowed stop escapes the recorded cause (or the library's fallback `TransactionExecutionException` when none is alive). A `false` or `null` payload is an ordinary result, not a rollback command. A callback that throws stops the resource without any further I/O and its exact Throwable escapes. A callback that returns after a stop returns no payload: the exact recorded primary escapes, or a `TransactionExecutionException` when none is alive. After any stop the scope's lease is retired, never released, while the PDO object lives.
  - **`hostWork(callable $work): mixed`.** Invokes a trusted Host callback once with the owner's exact PDO, only inside the authentic current scope or root callback of this owner and with no operation, `hostWork` or cleanup pending (otherwise `TransactionLifecycleException`, in memory; a stopped scope gives `InvalidTransactionConfigurationException`). It is not a proxy, a command engine or a sandbox. The callback must serialize every alias, keep the session and transaction (no end, replacement, reconnect, setting change, savepoint or DDL), close every cursor, prove its own resource acquisition and release with an affirmative result, and throw a genuine failure rather than return a false one. Its result is returned only after the library proves the same session in the expected state. A Throwable of the callback escapes unchanged and stops the resource at once: no probe, release, rollback, receipt or cleanup eligibility follows, and it invalidates an earlier cleanup candidate. An abandoned Fiber inside it stops the resource too, with no invented cause, and its phase stays pending. A boundary proof that fails by throwing (a driver Throwable, a failed read, a detected mismatch, a lost gate) has completed: its exact failure escapes and the resource stays stopped, and reporting that same primary to `stopAfterCompositeFailure()` from the still-current scope gets zero cleanup, not a lifecycle refusal. A proof that never returned (an abandoned Fiber) stays pending and the scope is fenced.
  - **`stopAfterCompositeFailure(Throwable $first, ?callable $cleanup = null): void`.** Restriction only, never a retry, grant or recovery. It acts only inside the authentic current scope or root callback of this owner with nothing pending (otherwise `TransactionLifecycleException` and nothing changes). The cleanup is qualified only when `$first` is exactly the first Throwable of the latest bound operation of this same scope whose authentic handback proved a usable resource (`IdleConfirmed` in Basic, `HostActiveConfirmed` inside a root), with no work since and the scope's authority current. `NoAccess`, `DiscardRequired`, an operation of another scope or owner, a wrapper or translation, an older failure, any later `hostWork`, operation or scope, a stop and a retirement are never qualified. Any fresh invocation of a bound operation in that frame, even one refused before any lease and even while an earlier operation is still pending, invalidates the candidate durably: that earlier operation's own later handoff can no longer offer one, while its lease, gate and result stay untouched. Issuing an attempt, a repeated call of a consumed attempt and an operation of another owner do not invalidate it. The candidate is bound to its operation lease and its frame. When qualified and a closure is given, the eligibility is consumed, CleanupOnly entered and the stop with the exact primary recorded before the closure is called once with no arguments; during it every participating access (operation, `hostWork`, scope, root end, another stop) is refused. A Throwable of the closure is kept as a secondary failure only and never replaces the primary. In every case, even after a successful cleanup, the current resource is then stopped for good: the enclosing scope or root returns no payload and sends nothing more, and the primary should be rethrown or translated by the Host.
  - **Consequences.** No timing of the server's release, disposal or rollback is promised. A Basic write committed before a failed release can already be durable; inside a root, earlier pending writes may stay unsettled and cannot be described as rolled back. Stop every alias and dispose of or reconcile the actual connection through its real owner; never release or replay from a replacement session. The registry refers to the current frame weakly and keeps its stop cause weakly; the frame itself, held strongly by any unfinished call that still refers to it, directly (the scope or root call that created it, an attempt that began in it, a suspended cleanup or `hostWork`) or through a subordinate frame that names it as parent, possibly after the creating call ended, and only weakly by the claim registry; holding it grants no authority, keeps its candidate and first cause alive until its final release. Letting go of a reference the library holds can run Host code through its destruction, which may throw, suspend a Fiber or reenter the owner, so no authority transition lets go of one: an invalidated candidate is only moved aside, still held. Each kind of reference is let go of at its own point, always under control (a Throwable of that destruction is caught and let go of the same way, never escaping in front of a Throwable already escaping or of an abandoned Fiber's unwinding). (a) Invalidated candidates: when a fresh attempt invocation starts, it receives its freshness number first (it counts as fresher even if refused before any lease, and its lease, when it takes one, is bound to exactly that number in exactly that frame; an invocation whose frame is no longer current is refused and never binds to another frame or lease); only if its frame is then idle (no operation, `hostWork`, cleanup, proof or other release pending) does it let them go, in a release phase that refuses every participating access (operation, `hostWork`, proof, handback, scope, stop, driver work) in memory, and a Throwable of that release is that invocation's exact first failure with its one `NoAccess` terminal record; a phase already pending keeps its right to complete and its own result, and the references stay held until a later idle start or the frame's end. (b) The first secondary of a running frame and its recorded stop: held until the frame ends. (c) A `hostWork` result that will not be returned (a failed or interrupted proof, a stop, a lost phase): let go of as soon as that `hostWork` ends, even while its enclosing scope continues; the stop is recorded first. (d) A frame's end: after the proof and the handback (or the fence) complete, the frame is marked ended (it retains nothing new from then on, even for a suspended continuation that still holds it) and its final release begins; that release can still be running when the frame is already ended, and it is complete only once every held reference is let go of. Each reference is let go of from the pending `finally` of the one before, and a scope or root payload that will not be returned is let go of after the release in the same way, so a Fiber that is suspended inside any of these steps and then abandoned still lets go of the rest during its unwinding. After an authentic scope handback, or a root's confirmed end and handback, the first Throwable of that release escapes itself, the handback and an acknowledged COMMIT standing; a Fiber abandoned inside that release lets go of what is left and of the payload during its unwinding. (e) After a frame has ended it retains nothing new, while its final release in (d) may still be letting go of what it already held: an unfinished call can still hold the ended frame, directly or through a subordinate frame, and the claim registry refers to it weakly; such a hold restores no lease and opens no gate. Separately, a cleanup or `hostWork` that continues late has its secondary, or the result it returned, let go of at once under control, for a new stop cause it reports, ended frames do not acquire a new `stopFirst`, the registry holds its first still-live stop cause weakly, and a parent frame that has not ended can retain a first cause when its own `stopFirst` is empty; the stop stays. A root's `settlement()` and `failureOf()` stay `null` until its call has completed or unwound; its publication runs no Host code and is the pending `finally` of every release in (d), so it is reached after all of them even when the first suspension happens inside that cleanup (its `transactionOutcome()` stays live meanwhile); then its one immutable receipt reflects the proven facts and maps exactly the first terminal Throwable when there is one (a release Throwable creates no driver failure stage, SQLSTATE, rollback or retry, and an interruption invents none). A scope keeps no receipt of its own. Destruction that the Host's own code triggers elsewhere stays the Host's. Example: [composite_resource_scope_usage.php](examples/composite_resource_scope_usage.php).
- **Failure evidence (S1-U2, DEC-052).** `PdoMatchedMutationOwner::failureOf(PdoBoundMatchedMutationAttempt $attempt, Throwable $failure): ?MatchedMutationFailureEvidenceDTO` returns evidence only for the exact first `Throwable` (object identity, never message, type or trace) of the first completed invocation of an attempt issued by this owner, and `null` for everything else: an attempt that has not run or is still running (a read from inside the run included), an attempt of another owner, a first invocation that ended without a Throwable, and any other Throwable (old, foreign, wrapped, translated, a repeated-call refusal, or a same-type twin). An owner that no factory created throws `TransactionLifecycleException`, like every use of it; an attempt object that no owner issued returns `null`. The call performs no I/O, is historical, and keeps answering after cleanup, retirement, a stop and the collection of the PDO.
  - **View.** `Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO` is a final readonly class whose public promoted fields are, in order, `source: MatchedMutationFailureSourceEnum`, `site: ?MatchedMutationFailureSiteEnum`, `preCallErrorMode: ?int`, `sqlState: ?string`, `driverCode: ?int`, `verifiedTargetExecuteDuplicate: bool` and `settlement: MatchedMutationSettlementDTO` (the same object as `$attempt->settlement()`). It adds no custom serialization or JSON contract.
  - **Enums** (`Maatify\PhpPersistence\Transaction\Enum\`, string-backed). `MatchedMutationFailureSourceEnum`: `LibraryDetected` (`LIBRARY_DETECTED`, the library created the Throwable), `DriverReturnedFailure` (`DRIVER_RETURNED_FAILURE`, a driver call returned a verified failure), `ExternalCallThrew` (`EXTERNAL_CALL_THREW`, the exact Throwable thrown by a driver or Host call) and `Unattributed` (`UNATTRIBUTED`, origin not proven, `site` is `null`). `MatchedMutationFailureSiteEnum` has 35 cases whose value is the UPPER_SNAKE_CASE of the case name: admission (`AdmissionValidation`, `AdmissionAuthority`, `AdmissionDriverAttribute`, `AdmissionEligibility`), `AuthorityGate`, `SessionProbe*` (`Query`, `Fetch`, `ErrorCode`, `CursorRelease`, `Validation`, `Attribute`, `Activity`), `TargetRead*` (`Prepare`, `Bind`, `Execute`, `Fetch`, `ErrorCode`, `Attribute`, `CursorRelease`, `Validation`), `TargetUpdate*` (`Prepare`, `Bind`, `ErrorMode`, `Execute`, `RowCount`, `CursorRelease`), `Diagnostic*` (`Prepare`, `Execute`, `Fetch`, `ErrorCode`, `CursorRelease`, `Validation`), `TransactionControl`, `Confirmation` and `TerminalHandoff`; [the declaration](src/Transaction/Enum/MatchedMutationFailureSiteEnum.php) is authoritative.
  - **Meaning.** `site` is the exact site of the first failure and is `null` only for `Unattributed`; the coarse stage stays on the receipt (`settlement->failureStage`). A fetch that returned `false` is a `DriverReturnedFailure` at its fetch site only when the driver reported a well formed SQLSTATE outside the success, warning and no-data classes (`00`, `01`, `02`); a missing, malformed or such status code proves no failed fetch and is a `LibraryDetected` refusal at the matching `*Validation` site, with no codes. `sqlState` and `driverCode` are reported only as a verified pair taken from the emitting handle and never contradicted by the driver's own code; otherwise both are `null`. `preCallErrorMode` is the recognized `PDO::ATTR_ERRMODE` value (`ERRMODE_SILENT`, `ERRMODE_WARNING` or `ERRMODE_EXCEPTION`) actually read immediately before the intended UPDATE execute, and `null` for every other site and for a read value that is not one of them.
  - **E1 (`verifiedTargetExecuteDuplicate`).** True only for the intended target UPDATE execute, by one of two paths. Returned false: the statement returned `false` and its own fresh evidence is `23000`/`1062`, under any error mode. Thrown: the pre-call mode read just before the execute was `ERRMODE_EXCEPTION`, the thrown `PDOException` `errorInfo` is `23000`/`1062`, and it equals fresh evidence of the same handle with no drift. Authority must still be current when the proof completes. A Throwable thrown under warning or silent mode (a Host handler included), a mismatch, an unrecognized pre-call mode on the thrown path (the thrown path needs a recognized `ERRMODE_EXCEPTION` read before dispatch; the returned-false path does not depend on the mode value, and the view publishes `null` for an unrecognized value on either path; a mode read that itself throws fails before dispatch), any other code, a counted warning and any other site are `false`. The proof is narrow: it holds for the exact admitted `PDO` or `Pdo\Mysql` object with the default statement class, the freshly prepared intended UPDATE with its typed bindings, and the current lease, under the existing Host noninterference contract. It gives no guarantee against an arbitrary handler, a raw alias or asynchronous interference. `false` means not verified; it is not proof that the failure was not a duplicate key. The proof covers only this invocation, native PDO and Host handlers can change what a call returns or throws, and the flag is no authority to retry, clean up or convert to a domain error.
  - **Limits.** Evidence grants no authority, receipt or disposition change. The raw Throwable may carry sensitive driver text and the view copies none of it. The unbound `PdoSafeMatchedMutationAttempt` is unchanged: it keeps its existing coarse receipt evidence and has no precise recorder or `failureOf`. Example: [bound_matched_identity_usage.php](examples/bound_matched_identity_usage.php) catches, reads `failureOf`, and rethrows the exact first Throwable unless the receipt is a confirmed idle one and the duplicate is verified.
- **Compatibility.** The unbound `PdoSafeMatchedMutationAttempt`, its constructor, factories, clone, serialization and `DEP-002`, the other capabilities, every enum, DTO and JSON shape are unchanged. The internal legacy claim trio (`exists`, `acquire`, `release`, not public API) keeps its meaning for the supported participating calls: Protected and Verified checkouts and the unbound matched attempts. An active lease, a retirement or a stop reads as a claim to them, and their release never drops any of the three.
- **Host obligations.** Serialize use of the PDO, read the receipt before any further SQL, stop every raw alias after `DiscardRequired`, and dispose of a retired connection through its real owner; the library cannot fence raw aliases of the same PDO and an owner does not make a stopped connection reusable. The registry holds no strong reference to the PDO, owner, attempt or Throwable; an attempt does keep its own first Throwable, whose trace may in turn reference objects until the attempt is released. This is a supported-API contract and no claim of protection against PHP internals or reflection. A missing or retired authority permits no outer cleanup, retry or replay.

### 3.3 Pagination capability — `Maatify\PhpPersistence\Pagination\`

#### `Criteria\PageRequest` (`final readonly class`)

```php
public function __construct(
    public int|string|null $page = null,
    public int|string|null $perPage = null,
    public ?string $sortBy = null,
    public ?string $sortDirection = null,
)
```

No validation is performed here; this is the raw, untrusted request shape. `PdoPaginator::paginate()` performs all normalization (§5.3). Pass only values matching these parameter types. At a request boundary, discard or reject arrays and other values outside the accepted types before constructing `PageRequest`.

#### `Config\PaginationConfig` (`final readonly class`)

```php
public function __construct(
    public SortWhitelist $sortWhitelist,
    public string $defaultSortBy,
    public SortDirectionEnum $defaultSortDirection,
    public string $tieBreakerSortBy,
    public SortDirectionEnum $tieBreakerDirection,
    public int $defaultPerPage = 20,
    public int $minPerPage = 1,
    public int $maxPerPage = 200,
)
```

Throws `InvalidPaginationConfigurationException` when constructed with:

- `$minPerPage < 1`, or `$maxPerPage < $minPerPage`, or `$defaultPerPage` outside `[$minPerPage, $maxPerPage]`;
- `$defaultSortBy` or `$tieBreakerSortBy` missing from `$sortWhitelist`. Both must be exact matches for keys that satisfy the full-string grammar enforced by `SortWhitelist`.

#### `Config\StaticSortPlan` (`final readonly class`)

```php
public function __construct(PaginationConfig $config, array $profiles)
```

Each entry uses a whitelist key and an explicit `null` or an ordered list of trailing terms. The constructor validates every entry. See [§5.3.4](#534-optional-static-composite-offset-pagination) for the profile format, fallback, and error contract.

#### `ValueObject\SortWhitelist` (`final readonly class`)

```php
/** @param non-empty-array<non-empty-string, non-empty-string> $sorts */
public function __construct(array $sorts)

public function contains(string $key): bool

/** @return non-empty-string */
public function quotedIdentifierFor(string $key): string
```

- Each key and each path segment must match `\A[A-Za-z_][A-Za-z0-9_]*\z` as supplied. An ASCII line feed (LF) anywhere in the name, including at the end, is invalid.
- Each identifier path has one to three dot-separated segments. The constructor quotes each segment with backticks (e.g. `orders.created_at` → `` `orders`.`created_at` ``).
- The constructor throws `InvalidPaginationConfigurationException` for an empty map or any key or identifier value that violates these rules, including non-string keys and values.
- `quotedIdentifierFor()` throws `InvalidPaginationConfigurationException` for a key not in the whitelist.

#### `Criteria\PdoPaginationQueryDescriptor` (`final readonly class`)

```php
/**
 * @param array<string, string|int|bool|null> $totalParams
 * @param array<string, string|int|bool|null> $filteredCountParams
 * @param array<string, string|int|bool|null> $dataParams
 */
public function __construct(
    public string $totalSql,
    public array $totalParams,
    public string $filteredCountSql,
    public array $filteredCountParams,
    public string $dataSql,
    public array $dataParams,
)
```

Constructor validation throws `InvalidPaginationQueryException` when:

- any of the three SQL strings is blank, contains a literal `;`, or contains the reserved placeholder prefix `:__pagination_`;
- any parameter key is not a string, starts with `:`, fails the full-string pattern `\A[A-Za-z_][A-Za-z0-9_]*\z` as supplied, or starts with the reserved prefix `__pagination_`;
- any parameter value is not `string|int|bool|null`.

A parameter key containing LF anywhere, including at the end, fails the full-string pattern.

The three SQL statements are the caller's own text: a count of the whole dataset (`$totalSql`), a count after filters (`$filteredCountSql`), and the unsorted/unlimited data query (`$dataSql`, to which `PdoPaginator` appends `ORDER BY`/`LIMIT`/`OFFSET`). The reserved placeholder names `__pagination_limit` and `__pagination_offset` are owned by `PdoPaginator` (§3.3, `Repository\PdoPaginator`) and must not be used by caller SQL.

#### `Enum\SortDirectionEnum` (`enum … : string`)

```php
enum SortDirectionEnum: string
{
    case Asc = 'ASC';
    case Desc = 'DESC';

    public const ASC = self::Asc;
    public const DESC = self::Desc;
}
```

PHP provides the enum’s read-only `name` and `value` properties and the standard backed-enum methods `cases(): array`, `from(int|string $value): static`, and `tryFrom(int|string $value): ?static`. The compatibility constants are aliases. Reflection and `cases()` report the two PascalCase cases. See [the RC.2 migration](#16-rc2-sort-direction-migration).

#### `DTO\PageResultDTO` (`final readonly class`, implements `JsonSerializable`, `@template T of array<array-key, mixed>|object`)

```php
/** @param list<T> $data */
public function __construct(
    public array $data,
    public int $page,
    public int $perPage,
    public int $total,
    public int $filtered,
    public int $totalPages,
    public bool $hasNext,
    public bool $hasPrevious,
    public string $sortBy,
    public SortDirectionEnum $sortDirection,
)

public function toArray(): array
public function jsonSerialize(): array    // returns toArray()
```

The constructor throws `PaginationExecutionException` unless all of these invariants hold:

- `data` is a list of arrays or objects, with at most `perPage` items.
- `page` and `perPage` are positive, and the counts and `totalPages` are non-negative.
- The supplied `sortBy` must match `\A[A-Za-z_][A-Za-z0-9_]*\z` as is. An LF anywhere in the key, including at the end, causes `PaginationExecutionException` (`Invalid pagination result state.`).
- `totalPages` is the ceiling of `filtered / perPage`. When `filtered` is zero, `data` is empty, `page` is 1, and both navigation flags are false. Otherwise `page` must be within `1..totalPages`.
- `hasNext` equals `page < totalPages`, and `hasPrevious` equals `page > 1 && totalPages > 0`.

When `PdoPaginator` builds the DTO, `sortBy` is the whitelist key resolved after request normalization (§5.3). The DTO accepts `filtered > total` and can contain empty `data` even when `filtered > 0`; separately executed statements can observe different database states. `toArray()` and `jsonSerialize()` return:

```text
array{
    data: list<T>,
    pagination: array{
        page: int, per_page: int, total: int, filtered: int, total_pages: int,
        has_next: bool, has_previous: bool, sort_by: string, sort_direction: 'ASC'|'DESC',
    },
}
```

`PageResultDTO` is normally produced by `PdoPaginator::paginate()`, but its constructor is public and may be used directly by a caller that already has the raw numbers (for example when composing a result from a cache).

#### `DTO\MultiSortPageResultDTO` (`final readonly class`, implements `JsonSerializable`, `@template T of array<array-key, mixed>|object`)

Produced by the [dynamic Offset entry point](#535-optional-dynamic-offset-sorting). The constructor is private. The read-only properties and result representations are:

```text
PageResultDTO<T> $page
list<array{key: string, direction: SortDirectionEnum}> $selectedSorts
non-empty-list<array{key: string|null, direction: SortDirectionEnum}> $effectiveSorts

toArray(): array
jsonSerialize(): array
```

Both methods return the page array with `selected_sorts` and `effective_sorts` appended in that order to `pagination`. List elements have `key` and `direction` in that order, with direction serialized as `ASC` or `DESC`. An automatically appended tie has a null key. The first effective term always agrees with the page's `sort_by` and `sort_direction`. The library creates the wrapper from the same validated order it uses for SQL. Native PHP restoration via `unserialize()` fails with `PaginationExecutionException`.

#### `Repository\PdoPaginator` (`final readonly class`, no declared constructor)

```php
/**
 * @template TItem of array<array-key, mixed>|object
 * @param callable(array<string, mixed>): TItem $mapper
 * @return PageResultDTO<TItem>
 */
public function paginate(
    PDO $pdo,
    PdoPaginationQueryDescriptor $query,
    PageRequest $request,
    PaginationConfig $config,
    callable $mapper,
): PageResultDTO
```

Throws `PaginationExecutionException` when PDO reports failure through a return value or error status, a count result violates §5.3, a data row has no columns or a non-string key, or a mapper returns a value other than an array or object. Exceptions thrown by PDO or the mapper propagate unchanged. Behavior: see §5.3.

The optional [static composite path](#534-optional-static-composite-offset-pagination) uses the same result and execution contract.

```php
/**
 * @template TItem of array<array-key, mixed>|object
 * @param callable(array<string, mixed>): TItem $mapper
 * @return PageResultDTO<TItem>
 */
public function paginateWithStaticSort(
    PDO $pdo,
    PdoPaginationQueryDescriptor $query,
    PageRequest $request,
    StaticSortPlan $plan,
    callable $mapper,
): PageResultDTO
```

The optional [dynamic Offset path](#535-optional-dynamic-offset-sorting) uses an ordered request list and returns the dedicated wrapper.

```php
/**
 * @template TItem of array<array-key, mixed>|object
 * @param callable(array<string, mixed>): TItem $mapper
 * @return MultiSortPageResultDTO<TItem>
 */
public function paginateWithDynamicSort(
    PDO $pdo,
    PdoPaginationQueryDescriptor $query,
    PageRequest $request,
    PaginationConfig $config,
    array $sorts,
    callable $mapper,
    bool $allowTieBreakerSelection = false,
): MultiSortPageResultDTO
```

#### `Repository\PdoSnapshotPaginator` (final, one operation per Host checkout)

C1 is an opt-in source API for a single consistent page. The Host constructs and owns an eligible PDO session and declares an exclusive grant through `forExclusiveRead()`. The factory performs no SQL. The first invocation of `paginate()` consumes the operation, including on rejection or failure. Reentry or another invocation throws `SnapshotPaginationException` before database I/O. Cloning, serialization and restoration from serialized data are rejected.

```php
public static function forExclusiveRead(PDO $pdo): self;

public function paginate(
    PdoPaginationQueryDescriptor $query,
    PageRequest $request,
    PaginationConfig $config,
    callable $mapper,
): PageResultDTO;

public function connectionOutcome(): ?SnapshotConnectionOutcomeDTO;
```

- `DTO\SnapshotConnectionOutcomeDTO` is readonly. The constructor takes `SnapshotConnectionDispositionEnum $disposition` and `?string $diagnostic`, also available as public readonly properties. A `Discard` outcome requires a non-blank diagnostic. Use the enum for decisions and the diagnostic for safe failure-stage information. Its JSON object contains `disposition` as a stable string code from [§3.6](#36-settlement-enum-json-codes) and `diagnostic` as a string or null.
- `Enum\SnapshotConnectionDispositionEnum` has cases `Unchanged`, `Reusable` and `Discard`.
- `connectionOutcome()` returns null before a terminal outcome and the same immutable DTO afterward. The accessor performs no I/O. The operation releases its own reference to the PDO and the outcome holds only the enum and diagnostic.

Behavior: see §5.3.1.

#### `Repository\PdoOneShotPageReadAttempt` (final, one page per instance)

The capability was added in `1.1.0` as `PdoPageReadAttempt`; this replacement class is **Added in `1.2.0`** and not in `1.1.0`. It is the current entry point: an opt-in, one-shot read of one page on the Host's own PDO with an explicit policy and a settlement receipt. It reuses the descriptor, request, configuration, mapper and result types of `PdoPaginator`. Construction performs no I/O. The first `run()` consumes the attempt before any driver call. A second or reentrant call throws `PaginationLifecycleException` before I/O and leaves the receipt unchanged; the receipt belongs only to the first read and the PDO it used, and is null while that call runs. Serialization and restoration are always refused with `PaginationLifecycleException`, restoration without reading any serialized field or uninitialized property. Cloning is rejected by the engine (`Error`, a private `__clone`), which is not a library-created refusal. The policy is a promoted readonly property: an explicit repeated constructor call is a PHP engine `Error` and never resets a started or consumed attempt. No intentionally created native exception exists in this class or in the shared engine.

`PdoOneShotPageReadAttempt` and the deprecated `PdoPageReadAttempt` are both thin final facades over one internal engine, `PageReadAttemptExecution` (`@internal`, not public API), which runs the single page engine `PdoPaginationExecution` unchanged. They have the same constructor, methods, signatures, generic mapper contract, policy, admission, owned and Host-managed paths and receipt types and evidence; only the lifecycle refusal type differs. The signatures below apply to both.

```php
public function __construct(
    PageReadPolicyEnum $policy = PageReadPolicyEnum::SnapshotRequired,
);

public function run(
    PDO $pdo,
    PdoPaginationQueryDescriptor $query,
    PageRequest $request,
    PaginationConfig $config,
    callable $mapper,
): PageResultDTO;

public function settlement(): ?PageReadSettlementDTO;
```

- `Enum\PageReadPolicyEnum` has cases `SnapshotRequired` (default) and `SnapshotOrHostTransaction`.
- `DTO\PageReadSettlementDTO` is a final readonly, data-only receipt. Its constructor and public readonly properties are, in order: `scope` (`PageReadScopeEnum`), `consistency` (`PageReadConsistencyEnum`), `transactionOutcome` (`PageReadTransactionOutcomeEnum`), `connectionObservation` (`PageReadConnectionObservationEnum`), `hostAction` (`PageReadHostActionEnum`), `failureStage` (`?PageReadFailureStageEnum`), `cleanupStatus` (`PageReadCleanupStatusEnum`), `failureSqlState` (`?string`), `failureDriverCode` (`?int`), `cleanupFailureStage` (`?PageReadFailureStageEnum`), `cleanupSqlState` (`?string`) and `cleanupDriverCode` (`?int`). Its JSON object uses the same keys, with the stable codes in [§3.6](#36-settlement-enum-json-codes) and null where a value is unavailable. It never contains a driver object, message or payload.
- `settlement()` returns null before and during the attempt and the same immutable DTO afterward, including after an exception. The accessor performs no I/O.

Behavior: see §5.3.6.

#### `Repository\PdoPageReadAttempt` (final, deprecated compatibility facade)

Added in `1.1.0`; not in `1.0.0`. **Deprecated, Added in `1.2.0` marking:** use `PdoOneShotPageReadAttempt`. The class keeps its published FQCN, constructor parameter name, type and default, signatures, behavior and messages unchanged: a second or reentrant call throws `LogicException` before I/O and leaves the receipt unchanged, serialization and restoration throw `LogicException`, restoration unconditionally, and cloning is rejected by the engine. These native refusals are why it cannot be corrected in place: `MaatifyException` extends `RuntimeException`, so one object cannot also be a `LogicException`, and changing the thrown type would break published catch behavior. It is a facade over the same internal engine; it adds no second implementation. A repeated explicit call of its constructor is a PHP engine `Error` because the promoted policy is readonly, as published, and never resets state. An object allocated without its constructor has an uninitialized policy, read only where the published class read it. See [DEPRECATIONS.md](DEPRECATIONS.md).

Migration: replace `new PdoPageReadAttempt(...)` with `new PdoOneShotPageReadAttempt(...)`, update type-hints and `instanceof` checks of the old class, and catch `Exception\PaginationLifecycleException` instead of `LogicException` for a repeated, reentrant or serialized use. `catch (PhpPersistenceExceptionInterface)` is a broader package-wide policy (it also catches `InvalidPaginationQueryException`, `PaginationExecutionException` and others), not an equivalent of the lifecycle catch. A `catch (LogicException)` kept for genuine external native failures does not catch the new refusal.

#### Optional Keyset API (forward by stable `id`)

The three types below are `final readonly`. Keyset is an opt-in reader on the Host's existing PDO connection. It has its own result and leaves the injection, counting, ordering, and navigation contracts of `PdoPaginator` and `PdoSnapshotPaginator` in effect. See §5.3.2 for registration and continuation requirements.

```php
// Criteria\KeysetQueryDescriptor
public function __construct(
    string $queryId,
    string $revision,
    string $table,
    array $columns,
    string $scopePredicate,
    array $parameterNames,
    string $filterPredicate = '1 = 1',
);

// Repository\PdoKeysetPaginator
public function __construct(
    string $activeKeyId,
    #[\SensitiveParameter] array $keys,
    int $defaultLimit = 20,
    int $maxLimit = 200,
);

public function paginate(
    PDO $pdo,
    KeysetQueryDescriptor $query,
    string $scope,
    array $bindings,
    callable $mapper,
    ?string $cursor = null,
    ?int $limit = null,
): KeysetPageResultDTO;

// DTO\KeysetPageResultDTO implements JsonSerializable
public function __construct(
    public array $data,
    public bool $hasNext,
    public ?string $nextCursor,
);

public function jsonSerialize(): array;
```

- `$keys` is a list of `array{id: string, secret: string}` records. Each ID matches `[A-Za-z0-9_-]{1,32}`, is unique, and remains a string even when all its characters are digits. The active ID must be present. Supply a cryptographically random secret of at least 32 bytes for each ID. The limit policy is `1 <= defaultLimit <= maxLimit < PHP_INT_MAX`. Invalid configuration raises `InvalidPaginationConfigurationException`.
- `$bindings` is an exact map from declared names to `string|int|bool|null`. The mapper receives one associative array with the requested columns after release of the read statement and returns an array or object. The reserved projection is removed and the extra row is never mapped.
- The result constructor accepts a list of arrays or objects in supplied order, enforces `$hasNext === ($nextCursor !== null)`, rejects an empty cursor string, and rejects continuation on an empty page. Invalid construction raises `PaginationExecutionException`. JSON has the keys `data`, `hasNext`, and `nextCursor`. The paginator verifies cursor authenticity and context when consuming it.
- `serialize()` and restoration through `unserialize()` of the paginator raise `PaginationExecutionException` with the message `Keyset paginator does not support serialization or restoration.`. Its normal `var_dump()` representation excludes key material. Library-generated messages and ordinary backtrace arguments redact signing material and sensitive request inputs. This representation is scoped to PHP's regular diagnostics. Reflection and `var_export()` have their own property-inspection semantics. The Host controls any logging of driver and mapper failures, which keep their original identity.

#### Optional B API (pagination in the Host's transaction)

B provides a source, an exclusive checkout, and a one-shot authorization per read. Its public surface in the Pagination namespace is:

```php
// Repository\PdoHostSnapshotSource
public static function attachExclusive(PDO $pdo, HostSnapshotCatalog $catalog): self;
public function checkout(): PdoHostSnapshotCheckout;
public function retireForHost(): HostSnapshotRetirement;
public function discardForHost(): void;

// Repository\PdoHostSnapshotCheckout
public function beginRepeatableRead(HostSnapshotAccessModeEnum $mode = HostSnapshotAccessModeEnum::ReadWrite): void;
public function runRegisteredCommand(string $commandId, array $bindings = []): int|array;
public function commit(): void;
public function rollBack(): void;
public function state(): HostSnapshotCheckoutStateEnum;
public function authorizePage(string $queryId, array $bindings, PageRequest $request): HostSnapshotPageGrant;
public function newAttempt(HostSnapshotPageGrant $grant): HostSnapshotPageAttempt;
public function release(): void;

// Repository\PdoHostSnapshotPaginator
public function paginate(HostSnapshotPageAttempt $attempt): PageResultDTO;

// Criteria\HostSnapshotPageAttempt
public function state(): HostSnapshotPageAttemptStateEnum;
public function settlement(): ?HostSnapshotPageSettlementDTO;

// Criteria\HostSnapshotCatalog
public function __construct(array $pagePlans, array $hostCommands = []);

// Criteria\HostSnapshotPagePlan
public function __construct(
    string $totalSql,
    string $filteredCountSql,
    string $dataSql,
    array $totalParameterNames,
    array $filteredParameterNames,
    array $dataParameterNames,
    PaginationConfig $config,
    Closure $mapper,
);

// Criteria\HostSnapshotCommandPlan
public function __construct(
    string $sql,
    array $parameterNames,
    HostSnapshotCommandResultModeEnum $resultMode,
    ?int $maxRows = null,
    HostSnapshotCommandEffectEnum $effect = HostSnapshotCommandEffectEnum::InvalidateGeneration,
);
```

- The source issues the opaque checkout, grant, and attempt. These identities and the source reject cloning, serialization, and restoration. Members marked @internal are implementation details. Explicit B contract rejections use Pagination\Exception\HostSnapshotPaginationException and the package marker.
- `DTO\HostSnapshotPageSettlementDTO` is readonly with two public fields: `disposition` (`Enum\HostSnapshotPageDispositionEnum`) and `reason` (`Enum\HostSnapshotPageSettlementReasonEnum`). Its JSON object contains `disposition` and `reason` using the stable string codes in [§3.6](#36-settlement-enum-json-codes). See the [page settlement contract in §5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction) for their values and meaning. `Repository\HostSnapshotRetirement` is readonly with public `HostSnapshotRetirementDispositionEnum disposition` and `PDO pdo` fields. It transfers the live connection in PHP with no JSON contract.
- Checkout states are `Idle`, `TransactionActive`, `TransactionUnqualified`, `Busy`, `Quarantined`, `Released`, and `Retired`. Access modes are `ReadWrite` and `ReadOnly`. Command result modes are `AffectedRows` and `BoundedRows`. Effects are `InvalidateGeneration` and `PreservesTransaction`.

#### Pagination exceptions

`InvalidPaginationConfigurationException`, `InvalidPaginationQueryException`, `PaginationExecutionException`, `PaginationLifecycleException` (Added in `1.2.0`), `SnapshotPaginationException`, `InvalidKeysetCursorException`, `HostSnapshotPaginationException` — see §6.2.

### 3.4 Ordering capability — `Maatify\PhpPersistence\Ordering\`

#### `Config\ScopedOrderingConfig` (`final readonly class`)

```php
public function __construct(
    public string $table,
    public ?string $scopeColumn = null,
    public string $idColumn = 'id',
    public string $orderColumn = 'display_order',
    public ?string $deletedAtColumn = 'deleted_at',
    public bool $nullableScope = false,
    public ?string $updatedAtColumn = null,
)

public function quotedTable(): string
public function quotedIdColumn(): string
public function quotedOrderColumn(): string
public function quotedScopeColumn(): ?string
public function quotedDeletedAtColumn(): ?string
public function quotedUpdatedAtColumn(): ?string
```

Throws `InvalidOrderingConfigurationException` when:

- `$table` fails the full-string pattern `\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z` for `table` or `schema.table`;
- `$idColumn`, `$orderColumn`, a non-null `$scopeColumn`, a non-null `$deletedAtColumn`, or a non-null `$updatedAtColumn` fails the full-string pattern `\A[A-Za-z_][A-Za-z0-9_]*\z` for a single column;
- `$nullableScope === true` while `$scopeColumn === null` (a nullable scope requires a configured scope column).

Table and column names are checked as supplied. An LF anywhere in either kind of name is invalid.

All identifier arguments **must be trusted application constants**, never raw user input: they are validated and quoted but are never bound as PDO parameters (table/column names cannot be). Row ids, scope values, and order numbers *are* bound as PDO parameters by `ScopedOrderingManager`. Passing `null` for `$deletedAtColumn` disables soft-delete filtering for that configuration; passing `null` for `$updatedAtColumn` (the default) means `moveWithinScope()` never sets a mutation timestamp.

#### `Repository\ScopedOrderingManager` (`final readonly class`, no declared constructor)

```php
public function getNextPosition(
    PDO $pdo, ScopedOrderingConfig $config, int|string|null $scopeValue = null,
): int

public function getNextPositionForUpdate(
    PDO $pdo, ScopedOrderingConfig $config, int|string|null $scopeValue = null,
    int $maxTailReads = 64,
): int

public function moveWithinScope(
    PDO $pdo, ScopedOrderingConfig $config, int|string|null $scopeValue,
    int $id, int $newOrder, ?string $updatedAtValue = null,
): bool

public function rowExistsInScope(
    PDO $pdo, ScopedOrderingConfig $config, int|string|null $scopeValue, int $id,
): bool
```

`$scopeValue` is required (non-null) whenever `$config->scopeColumn` is set, unless `$config->nullableScope` is `true`, in which case `null` means the single NULL scope; it must be `null` when `$config->scopeColumn` is `null` (global ordering). Every method throws `InvalidOrderingOperationException` for inconsistent scope usage. Full behavior, including updated-at argument rules and the MariaDB hazard, is in §5.4.

#### `Repository\ProtectedScopedOrderingManager`

```php
public function getNextPositionForUpdate(
    PdoProtectedTransactionCheckout $checkout, ScopedOrderingConfig $config,
    int|string|null $scopeValue = null, int $maxTailReads = 64,
): int

public function moveWithinScope(
    PdoProtectedTransactionCheckout $checkout, ScopedOrderingConfig $config,
    int|string|null $scopeValue, int $id, int $newOrder, ?string $updatedAtValue = null,
): bool
```

Both methods use the active protected Host transaction and its reservation. For allocation, validate `$maxTailReads` in 2–512 inclusive, then return a position only after two consecutive matching tail reads, including stability on the last allowed read. If the tail remains unstable after the last closed result, throw `OrderingExecutionException` with metadata `reason=TAIL_READ_LIMIT_EXCEEDED` and integer `maxTailReads`. The cap bounds the number of reads. Engine lock-wait settings still apply to each statement. The Host can insert at the allocated position through a registered command and retains control of the transaction and its locks.

#### `Config\UniqueOrderingConfig` and protected B1 methods

```php
public function __construct(
    ScopedOrderingConfig $ordering,
    string $anchorTable,
    string $anchorIdColumn,
    ?int $globalAnchorId,
    int $maxPosition,
    int $maxScopeRows,
    array $schemaAttestation,
    string $activeSchemaRevision,
);

public function getNextUniquePositionForAppend(
    PdoProtectedTransactionCheckout $checkout,
    UniqueOrderingConfig $config,
    ?int $scopeId,
): int;

public function moveUniqueWithinScope(
    PdoProtectedTransactionCheckout $checkout,
    UniqueOrderingConfig $config,
    ?int $scopeId,
    int $id,
    int $newOrder,
): bool;

public function deleteUniqueWithinScope(
    PdoProtectedTransactionCheckout $checkout,
    UniqueOrderingConfig $config,
    ?int $scopeId,
    int $id,
    string $deleteCommandId,
): bool;
```

The last three methods belong to `Repository\ProtectedScopedOrderingManager`. Pass `deletedAtColumn: null`, omit `updatedAtColumn` and use `nullableScope: false` in the underlying `ScopedOrderingConfig`. See [§5.4.1](#541-protected-unique-safe-ordering-b1) for the eligibility, result and settlement contract.

#### Ordering exceptions

`InvalidOrderingConfigurationException`, `InvalidOrderingOperationException`, and `OrderingExecutionException` — see §6.3.

### 3.5 `@internal` types (excluded from the public contract)

PHP can load these classes and reach public members marked `@internal`. These implementation details carry **no SemVer guarantee** and may change in any release. Consumers use the public inventory in §§3.1–3.4.

- **`Pagination\Repository\KeysetCursor`** and **`Pagination\Criteria\KeysetQueryDescriptor::registration()`** — internal cursor protocol and the repository’s registration accessor.
- **`Pagination\Repository\PdoPaginationExecution`** — executes counts and data for ordinary, static composite and dynamic Offset pagination, C1 and the page read attempt. B reuses its pagination normalization and SQL construction.
- **`Pagination\Repository\PaginationConnection`** and **`PaginationStatement`** — driver holders so the page engine's own frames carry no PDO or statement argument. For the page read attempt only, they record the `errorInfo()` of the object whose call returned failure, through **`PaginationDriverFacts`**, and clear it on every later call.
- **`Pagination\Repository\PageReadEvidence`** — collects one page read attempt's evidence and builds its terminal receipt.
- **`Pagination\ValueObject\SortIdentifier`** and the `@internal` members of **`Pagination\Config\StaticSortPlan`** support plan resolution and trusted identifier quoting.
- **`Pagination\ValueObject\ResolvedDynamicSort`** and the `@internal` members of **`Pagination\DTO\MultiSortPageResultDTO`** carry the validated order into Offset SQL and result construction.
- **`Pagination\Repository\SnapshotReadResources`** — tracks and confirms release of C1 and page read attempt cursors, with a capability-specific exception for its own failures.
- **`Pagination\Repository\HostSnapshotConnection`** — tracks B's PDO and statement lifetimes, executes SQL, and verifies session state.
- **`Pagination\Repository\HostSnapshotPageReader`** — reads the registered page and releases statement resources before mapping.
- **`Pagination\Repository\HostSnapshotAttemptRecord`** — holds one attempt's state and published settlement.
- **`Pagination\Criteria\HostSnapshotBindings`** — validates registered parameter names and freezes typed binding values.
- **`Pagination\Repository\HostSnapshotGrantRegistration`** — binds a registered read and request to the source's checkout identity and transaction generation.
- **`Pagination\Exception\HostSnapshotRowLimitExceededException`** — signals that a result exceeded its row bound. B handles it during cleanup and reports the applicable public pagination exception.
- **`Transaction\Repository\OwnedTransactionExecutor`** — the shared begin/callback/commit-with-replay mechanism behind both Transaction runners. Exposes `public const MAX_DEADLOCK_RETRIES = 3`, which is the same bound documented publicly through the runners' `$maxDeadlockRetries` constructor parameter (§3.2); this constant is not a separate contract.
- **`Ordering\Repository\OrderingOperations`** — shared Ordering SQL and validation behind both managers.
- **`Ordering\Repository\UniqueOrderingOperations`**, **`UniqueOrderingSchema`** and **`UniqueOrderingSql`** — the B1 implementation: dense-ordering commands, the schema and anchor eligibility checks, and the SQL it issues. They are not entry points; B1 is used through `Config\UniqueOrderingConfig` and the three `ProtectedScopedOrderingManager` methods in §5.4.1. The `UniqueOrderingConfig::$anchor` property holds a `ScopedOrderingConfig` for the anchor, which validates the identifiers and provides safely quoted identifiers through its accessors. It is public in PHP visibility but is marked `@internal` and is not part of the public contract.
- **`Transaction\Repository\ProtectedTransactionConnection`** and **`ProtectedTransactionStatement`** — scoped driver receivers. Ordering reaches the private checkout reservation inside the package. The checkout exposes no callback entry point. Receivers expire at the end of the reservation and provide no raw-resource accessor.
- **`Transaction\Repository\TransactionAttemptExecution`** (Added in `1.2.0`) — the single internal engine behind both `PdoOneShotTransactionAttempt` and the deprecated `PdoTransactionAttempt`. It owns the one-shot claim, the terminal receipt and the admission, owned and Host savepoint state machine, and creates no native exception; each public facade refuses a repeated or reentrant call itself before delegating. The `PdoBoundMatchedMutationTransaction`, added in `1.2.0`, drives the same engine through the opt-in internal `MatchedMutationRootSeam` (root admission, callback phase, memory-only gate and authentic terminal handoff) without a second state machine. It is an internal boundary, not a consumer API: do not construct, extend or type-hint it, and it carries no compatibility promise.
- **`Pagination\Repository\PageReadAttemptExecution`** (Added in `1.2.0`) — the single internal engine behind both `PdoOneShotPageReadAttempt` and the deprecated `PdoPageReadAttempt`. It owns the one-shot claim, the policy reader, the terminal receipt and the admission, owned and Host-managed state machines, runs the unchanged `PdoPaginationExecution`, and creates no native exception; each public facade refuses a repeated or reentrant call itself before delegating. It is an internal boundary, not a consumer API: do not construct, extend or type-hint it, and it carries no compatibility promise.
- **`Transaction\Repository\TransactionAttemptConnection`** and **`TransactionAttemptEvidence`** — the transaction attempt's driver holder, so its own frames and the savepoint frames it uses carry no PDO, and its evidence recorder that builds the terminal receipt once. The holder records the `errorInfo()` of the object whose call returned failure and clears it on every later call. A holder opted in by the bound root (added in `1.2.0`) also gates every interaction in memory and, only for its instrumented calls (`exec` and the probe's query, fetch and cursor release, each with its emitting handle), makes a best-effort read of the verified same-handle facts of a call that threw, while the authority is current before and after the read. `attribute()` and `inTransaction()` clear the facts, pass the gate and call directly, and capture none. There is no guarantee that every throwing site has facts, and no code is ever copied from a Host or child Throwable into the root receipt; the root admission supplies its own exact boundary facts through the internal `MatchedMutationAdmissionRecord`.
- **Safe matched mutation internals** — MatchedMutationDriver and MatchedMutationExecution implement the protocol and track the outcome of the attempt. The supported entry points are PdoSafeMatchedMutationAttempt (unbound) and, added in `1.2.0`, the bound PdoMatchedMutationOwner with the PdoBoundMatchedMutationAttempt and PdoBoundMatchedMutationTransaction it issues. Internal helpers on the same engine, added in `1.2.0`, none of them API: MatchedMutationRootSeam (the opt-in seam through which the root drives the verified engine), MatchedMutationResourceFrame (the private record of one owning frame: a Basic resource scope, a root's callback or its subordinate scope, with its lease, parent, verified session snapshot, latest operation, one-use cleanup candidate and first stop cause; held strongly by any unfinished call that still refers to it, directly (the scope or root call that created it, an attempt that began in it, a suspended cleanup or `hostWork`) or through a subordinate frame that names it as parent, possibly after the creating call ended, and only weakly by the claim registry; holding it grants no authority), MatchedMutationResourceProof (the one shared memory-gated qualified idle admission of a root and a Basic scope and the same-session continuity proof of a scope handback or a `hostWork` boundary), MatchedMutationAdmissionRecord (the exact admission Throwable of one root run and the driver facts proven for that same failure) and MatchedMutationHandle with MatchedMutationConnectionHandle and MatchedMutationStatementHandle (diagnostic handle wrappers that keep the raw PDO and PDOStatement out of library frames).
- **Transaction Repository internals for exclusive write checkouts** — TransactionConnectionClaim (which also keeps the owner registration (added in `1.2.0`), exclusive lease, sequential child (operation) lease under the current owning frame, callback phase, subordinate scope lease, weak current frame, `hostWork`, CleanupOnly and boundary-proof phases, sticky retirement and sticky stop records of the bound matched identity attempt, root transaction and resource scopes through TransactionConnectionClaimState, TransactionConnectionLease and MatchedMutationOwnerRegistration, in the same single registry; the matched engine also passes the internal per-operation MatchedMutationFailureRecorder, which is not public API), ProtectedTransactionDriver, ProtectedTransactionCommandExecutor and VerifiedTransactionCommandScope share claims, implement driver controls and restrict callback authority. These types are package internals and are not attachment or command entry points for consumers.
- **Members tagged `@internal` in public classes** — beyond those named above (for example in the Protected and Host-snapshot catalogs, plans, attempts, grants and settlement DTO constructors), the `@internal` tag in the source docblock is authoritative. A public class does not make its `@internal` members part of the contract.
- **`Transaction\Repository\SavepointScope`** — the shared `SAVEPOINT`/`RELEASE SAVEPOINT`/`ROLLBACK TO SAVEPOINT` helper used by `PdoSavepointTransactionRunner`, the Ordering managers, Safe Matched Mutation in `JoinHost` mode and the transaction attempt. Safe Matched Mutation and the transaction attempt supply a strict dispatch hook to preserve driver diagnostics and verify continuity and settlement themselves; the attempt passes its driver holder instead of the PDO. See [DEC-011](docs/decisions/DEC-011-responsibility-placement-and-savepoint-helper.md) and [DEC-037](docs/decisions/DEC-037-safe-matched-mutation.md). Savepoint names use the format `maatify_persistence_sp_<32 lowercase hex characters>`.

---

### 3.6 Settlement enum JSON codes

C1, B, the page read attempt, the transaction attempt, Protected, and Verified settlement DTOs project the following strings in fields that hold PHP enum values. The property retains its original enum type and the DTO preserves null fields. The C1, B, Protected and Verified settlement enums are unit enums. The page read and transaction attempt enums are string-backed enums whose backing values are these same codes. Enum case names in PHP use PascalCase. The JSON code remains stable if the PHP name changes.

| PHP enum | PHP case → JSON code |
| --- | --- |
| `SnapshotConnectionDispositionEnum` | `Unchanged` → `UNCHANGED`, `Reusable` → `REUSABLE`, `Discard` → `DISCARD` |
| `HostSnapshotPageDispositionEnum` | `NotAccepted` → `NOT_ACCEPTED`, `ReturnedToHost` → `RETURNED_TO_HOST`, `HostActionRequired` → `HOST_ACTION_REQUIRED` |
| `HostSnapshotPageSettlementReasonEnum` | `SourceUnavailable` → `SOURCE_UNAVAILABLE`, `StaleContext` → `STALE_CONTEXT`, `GrantConsumed` → `GRANT_CONSUMED`, `Busy` → `BUSY`, `PageCompleted` → `PAGE_COMPLETED`, `ReadFailed` → `READ_FAILED`, `ResourceReleaseUnconfirmed` → `RESOURCE_RELEASE_UNCONFIRMED`, `ScopeUnconfirmed` → `SCOPE_UNCONFIRMED`, `SettlementUnconfirmed` → `SETTLEMENT_UNCONFIRMED` |
| `ProtectedTransactionDispositionEnum` | `Unchanged` → `UNCHANGED`, `Reusable` → `REUSABLE`, `DiscardRequired` → `DISCARD_REQUIRED` |
| `ProtectedTransactionReasonEnum` | `CancelledBeforeQualification` → `CANCELLED_BEFORE_QUALIFICATION`, `ServerQualificationFailed` → `SERVER_QUALIFICATION_FAILED`, `StartUnconfirmed` → `START_UNCONFIRMED`, `TransactionLost` → `TRANSACTION_LOST`, `OperationUnconfirmed` → `OPERATION_UNCONFIRMED`, `CommitOutcomeUnknown` → `COMMIT_OUTCOME_UNKNOWN`, `CommitConfirmedConnectionUnsafe` → `COMMIT_CONFIRMED_CONNECTION_UNSAFE`, `RollbackUnconfirmed` → `ROLLBACK_UNCONFIRMED`, `Committed` → `COMMITTED`, `RolledBack` → `ROLLED_BACK`, `HostDiscarded` → `HOST_DISCARDED` |
| `VerifiedTransactionOutcomeEnum` | `NotStarted` → `NOT_STARTED`, `PendingHost` → `PENDING_HOST`, `LocalUndone` → `LOCAL_UNDONE`, `Committed` → `COMMITTED`, `RolledBack` → `ROLLED_BACK`, `Unknown` → `UNKNOWN` |
| `VerifiedTransactionReasonEnum` | `QualificationFailed` → `QUALIFICATION_FAILED`, `StartUnconfirmed` → `START_UNCONFIRMED`, `ContinuityUnconfirmed` → `CONTINUITY_UNCONFIRMED`, `SavepointUnconfirmed` → `SAVEPOINT_UNCONFIRMED`, `CallbackFailed` → `CALLBACK_FAILED`, `CommandFailed` → `COMMAND_FAILED`, `CursorUnconfirmed` → `CURSOR_UNCONFIRMED`, `RollbackToUnconfirmed` → `ROLLBACK_TO_UNCONFIRMED`, `ReleaseUnconfirmed` → `RELEASE_UNCONFIRMED`, `CommitOutcomeUnknown` → `COMMIT_OUTCOME_UNKNOWN`, `RollbackUnconfirmed` → `ROLLBACK_UNCONFIRMED`, `HandoffUnconfirmed` → `HANDOFF_UNCONFIRMED`, `TransactionLost` → `TRANSACTION_LOST`, `HostDiscarded` → `HOST_DISCARDED` |
| `PageReadScopeEnum` | `NotAdmitted` → `NOT_ADMITTED`, `Owned` → `OWNED`, `HostManaged` → `HOST_MANAGED` |
| `PageReadConsistencyEnum` | `NotEstablished` → `NOT_ESTABLISHED`, `SingleSnapshot` → `SINGLE_SNAPSHOT`, `HostDefined` → `HOST_DEFINED` |
| `PageReadTransactionOutcomeEnum` | `NotStarted` → `NOT_STARTED`, `NotOwned` → `NOT_OWNED`, `Committed` → `COMMITTED`, `RolledBack` → `ROLLED_BACK`, `Unknown` → `UNKNOWN` |
| `PageReadConnectionObservationEnum` | `NotObserved` → `NOT_OBSERVED`, `IdleObserved` → `IDLE_OBSERVED`, `ActiveObserved` → `ACTIVE_OBSERVED`, `Unconfirmed` → `UNCONFIRMED` |
| `PageReadHostActionEnum` | `None` → `NONE`, `ResolveHostScope` → `RESOLVE_HOST_SCOPE`, `StopAndReconcileConnection` → `STOP_AND_RECONCILE_CONNECTION` |
| `PageReadFailureStageEnum` | `Admission` → `ADMISSION`, `Preflight` → `PREFLIGHT`, `SetIsolation` → `SET_ISOLATION`, `Start` → `START`, `ConfirmStart` → `CONFIRM_START`, `Read` → `READ`, `CursorRelease` → `CURSOR_RELEASE`, `ConfirmBeforeEnd` → `CONFIRM_BEFORE_END`, `Commit` → `COMMIT`, `Rollback` → `ROLLBACK`, `ConfirmAfterEnd` → `CONFIRM_AFTER_END`, `Lifecycle` → `LIFECYCLE` |
| `PageReadCleanupStatusEnum` | `NotNeeded` → `NOT_NEEDED`, `Confirmed` → `CONFIRMED`, `Unconfirmed` → `UNCONFIRMED` |
| `TransactionAttemptOwnershipEnum` | `NotAdmitted` → `NOT_ADMITTED`, `Owned` → `OWNED`, `HostSavepoint` → `HOST_SAVEPOINT` |
| `TransactionAttemptOperationOutcomeEnum` | `NotRun` → `NOT_RUN`, `PendingHost` → `PENDING_HOST`, `Committed` → `COMMITTED`, `RolledBack` → `ROLLED_BACK`, `LocalUndone` → `LOCAL_UNDONE`, `Unknown` → `UNKNOWN` |
| `TransactionAttemptTransactionOutcomeEnum` | `NotStarted` → `NOT_STARTED`, `NotOwnedPending` → `NOT_OWNED_PENDING`, `Committed` → `COMMITTED`, `RolledBack` → `ROLLED_BACK`, `Lost` → `LOST`, `Unknown` → `UNKNOWN` |
| `TransactionAttemptConnectionObservationEnum` | `NotObserved` → `NOT_OBSERVED`, `IdleObserved` → `IDLE_OBSERVED`, `ActiveObserved` → `ACTIVE_OBSERVED`, `Unconfirmed` → `UNCONFIRMED` |
| `TransactionAttemptHostActionEnum` | `None` → `NONE`, `ResolveHostScope` → `RESOLVE_HOST_SCOPE`, `StopAndReconcileConnection` → `STOP_AND_RECONCILE_CONNECTION` |
| `TransactionAttemptFailureStageEnum` | `Admission` → `ADMISSION`, `Preflight` → `PREFLIGHT`, `Begin` → `BEGIN`, `ConfirmStart` → `CONFIRM_START`, `OpenSavepoint` → `OPEN_SAVEPOINT`, `Callback` → `CALLBACK`, `Decision` → `DECISION`, `ConfirmBeforeEnd` → `CONFIRM_BEFORE_END`, `WitnessRelease` → `WITNESS_RELEASE`, `Commit` → `COMMIT`, `Rollback` → `ROLLBACK`, `RollbackToSavepoint` → `ROLLBACK_TO_SAVEPOINT`, `ReleaseSavepoint` → `RELEASE_SAVEPOINT`, `ConfirmAfterEnd` → `CONFIRM_AFTER_END`, `Lifecycle` → `LIFECYCLE` |
| `TransactionAttemptCleanupStatusEnum` | `NotNeeded` → `NOT_NEEDED`, `Confirmed` → `CONFIRMED`, `Unconfirmed` → `UNCONFIRMED` |

## 4. Ownership vocabulary

- **Caller-owned transaction** — a transaction under the caller's control. When a Transaction runner or Ordering operation joins an active caller transaction, the caller retains all final transaction control. A savepoint, where used, limits the effects of that individual operation. Ordinary and Keyset pagination read in the context supplied by the caller.
- **Host-owned transaction through B** — the Host keeps transaction and connection ownership while delegating exclusive use of its PDO to a source. The source issues transaction control under the shared reservation in response to explicit Host commands, including `beginRepeatableRead()`, `commit()`, and `rollBack()`. Page reads participate in that transaction. The Host decides how to resolve failures and when to end the transaction, request handoff, or discard the source. See [§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction).
- **Host-owned transaction through the protected write checkout** — the Host delegates exclusive PDO use for one write transaction. The checkout starts and ends that transaction under reservation in response to the Host's explicit `begin()`, `commit()`, or `rollBack()` calls. Registered commands and protected Ordering participate in the transaction. The Host directs handoff or discard and reconciles any unconfirmed outcome. See [§5.2.1](#521-optional-protected-host-write-transaction).
- **Package-owned transaction** — a transaction started and ended by the package under the admission and settlement rules of the particular API. The Transaction runners and raw `ScopedOrderingManager::moveWithinScope()` start their own transaction when PDO reports no active transaction (§5.1, §5.2, §5.4). C1 starts its read-only transaction on a qualified exclusively delegated connection (§5.3.1). The page read attempt and the transaction attempt admit a stable idle session with server autocommit for their Owned paths (§5.3.6, §5.2.4). Verified checkout `runOwned()` (C2, §5.2.2) and Safe Matched Mutation in `Owned` mode (§5.2.3) use their respective admission rules. A normal return does not always mean a commit: owned raw Ordering returns `false` only after acknowledged rollback and idle PDO state; Owned Safe Matched Mutation returns `false` after a successful empty locked read and confirmed rollback. C2 settles its verified Apply or Discard decision; the transaction attempt's `run()` commits its owned work on success, while `runWithDecision()` settles Apply or Discard. The transaction attempt and the bound root (added in `1.2.0`) use an owned-transaction witness savepoint before their explicit end, under their respective verified lifecycle. The bound Basic attempt uses the existing matched Owned window without a witness savepoint; a bound child uses an operation savepoint under its root and never ends the outer transaction. A false or null root callback payload is not a rollback command; the root does not retry or send blind cleanup ([bound matched identity mutation](#optional-bound-matched-identity-mutation)). In an active caller-owned transaction, `PdoTransactionRunner::run()` runs the callback in place without a savepoint; `PdoSavepointTransactionRunner::run()` opens an operation savepoint; raw Ordering opens one only for the mutation window, not for a missing target or no-op. Verified checkout's Host operation, Safe Matched Mutation's `JoinHost` path, the transaction attempt's Host path and a bound child under its package-owned root use operation savepoints under their own contracts (§7.2). Transaction runners and raw Ordering attempt best-effort rollback on the owned path after an original error when PDO reports the transaction active. C1 attempts rollback after a read failure only when cursor release and ownership of the active transaction on the same session are confirmed. A failed or unconfirmed end does not by itself prove the database outcome or authorize reuse. Follow each API's documented failure and settlement contract; where an API publishes a receipt, inspect it before reuse.

---

## 5. Behavior contracts

### 5.1 `PdoTransactionRunner::run()`

```text
Host Input (callback) → run($callback) → caller-owned: participate
                                        → no active transaction: owned begin/callback/commit
                                 → Result: $callback's return value, or the original Throwable
```

- **Active caller-owned transaction:** the callback runs in place (`return $callback();`). No `BEGIN`, `COMMIT`, `ROLLBACK`, retry, or savepoint is issued by this call.
- **No active transaction:** the package begins one, runs the callback, and commits.
  - `beginTransaction()` returning `false` throws `TransactionExecutionException` **before** the callback runs.
  - `commit()` returning `false` triggers a best-effort rollback, then throws `TransactionExecutionException`; the result is never reported as committed.
  - A `Throwable` from `commit()` triggers a best-effort rollback and propagates unchanged. A `Throwable` from `beginTransaction()` propagates before the callback runs.
  - **Transaction end on native `pdo_mysql`:** when the connection is exactly `PDO` or `Pdo\Mysql` with the `mysql` driver, the commit is sent as `COMMIT AND NO CHAIN NO RELEASE` and every package rollback as `ROLLBACK AND NO CHAIN NO RELEASE`. The rules above for a `false` result or a `Throwable` apply to these statements. When that statement is acknowledged, a session `completion_type` of `CHAIN` or `RELEASE`, including one the callback sets, does not start a follow-up transaction or release the session. A failed end or a lost reply confirms nothing about the session or the database outcome. The original `Throwable` and the precedence above are kept, cleanup remains best effort, and the failure is no evidence that the connection can be reused. The package does not read or change that setting. If PDO already reports no active transaction when the commit is due, `PDO::commit()` is called and its failure propagates. A `PDO` subclass keeps `commit()` and `rollBack()`, so its overrides still run and the session setting still applies to those calls. Other drivers also keep `commit()` and `rollBack()`. See [DEC-039](docs/decisions/DEC-039-owned-transaction-end-without-chain-or-release.md).
  - A `Throwable` from the callback triggers a best-effort rollback (if still active) and the **original** `Throwable` is rethrown unchanged; a rollback failure is swallowed and never replaces it.
- **Deadlock replay** (only on the owned path, only when `$maxDeadlockRetries > 0`): replay happens only when *all* of the following hold, otherwise the failure is handled exactly like a non-retrying owned transaction:
  1. the callback (not `BEGIN`/`COMMIT`) threw a `PDOException` whose `errorInfo` is SQLSTATE `40001` with driver code `1213`; an `errorInfo` that cannot be read (an extensible Host exception whose accessor throws) never establishes a deadlock: no probe and no replay, the usual best-effort rollback runs and the original `Throwable` is rethrown;
  2. a retry remains (up to 3 retries after the initial attempt, or up to 4 callback invocations);
  3. the driver still reports the transaction active right after the failure (otherwise the transaction had already ended for another reason and is not replayed);
  4. a no-op probe statement (`DO 0`) then succeeds and the driver reports **no** active transaction afterward (confirming the server rolled back the whole victim transaction).

  Neither check proves transaction identity; keeping the runner-owned transaction intact (never explicitly begun/committed/rolled back by the callback itself) is a precondition of correct replay. Delays before retries 1, 2, 3: none, a uniform 0–10 ms delay, a uniform 0–20 ms delay. Replay re-executes the **whole** callback; side effects outside this PDO connection (emails, HTTP calls, other connections, in-memory state) are **not** undone and would repeat — keep them outside the callback or make them idempotent. After the final attempt, the exact last `PDOException` is rethrown. Nothing else is ever retried: not lock-wait timeout (`1205`), not any other error, not a caller-owned transaction's failure.

### 5.2 `PdoSavepointTransactionRunner::run()`

- **No active transaction:** identical owned-transaction behavior to §5.1 (including optional deadlock replay and the explicit end on native `pdo_mysql`, with the limits of §5.1); no savepoint SQL is issued on this path.
- **Active caller-owned transaction:** opens an operation-local savepoint through `SavepointScope::begin()`. On success, releases it (`RELEASE SAVEPOINT`). If release fails, it attempts to undo the operation and throws the release failure. On a callback `Throwable`, attempts `ROLLBACK TO SAVEPOINT` if PDO reports an active transaction, then attempts `RELEASE SAVEPOINT` only after the rollback is acknowledged. This cleanup is best effort. A state check or cleanup failure leaves the **original** callback `Throwable` unchanged. It never commits, fully rolls back, or retries the caller-owned transaction or the savepoint itself, even on a deadlock. If the driver reports the transaction no longer active immediately after `SAVEPOINT` succeeds (the server already ended the caller's transaction, for example on an earlier swallowed error), `SavepointScope::begin()` throws `TransactionExecutionException` before the callback runs.

#### 5.2.1 Optional protected Host write transaction

The Host delegates a standard non-persistent pdo_mysql connection with exception error mode and the default PDOStatement class. The Host supplies it idle, with autocommit enabled, and transfers exclusive use at the successful return of `attachExclusive()`. Local attachment issues no SQL. `begin()` qualifies the server session under reservation before `START TRANSACTION READ WRITE`, then checks the start on the same session. The session's isolation policy remains Host-controlled. Until confirmation, workload and transaction completion are unavailable. Aliases, multiplexing, automatic reconnect and replay invalidate eligibility. The registration protects this path and does not detect enrollment of the same PDO in Pagination. MySQL and MariaDB deployments must route the guarded unit through this checkout.

The reservation spans registered commands, protected Ordering, finish and disposition. Re-entry is rejected. A successfully completed lease command checks the same session, released resources and the expected transaction state before handing out its result. A result that exceeds its row bound raises `ProtectedTransactionException`. The checkout remains active if the result is released and the same active transaction is confirmed. Engine failures fence the checkout and prevent further application SQL. If guarded savepoint control fails, the first failure escapes instead of a boolean result. Cursor cleanup cannot replace that failure. When raw Ordering already has an original failure, it retains best-effort savepoint cleanup to preserve that failure. See [§5.4](#54-scopedorderingmanager) for the separate requirements for a normal false result.

| Disposition JSON code | Reason JSON code and meaning for the Host |
|---|---|
| `UNCHANGED` | `CANCELLED_BEFORE_QUALIFICATION` when `returnForHost()` cancels a checkout before server work. The original connection is handed back. This conveys no server qualification. |
| `REUSABLE` | `COMMITTED` or `ROLLED_BACK` after the Host's explicit completion, verified on the same idle session with released resources. The Host may retrieve the same PDO once. |
| `DISCARD_REQUIRED` | `SERVER_QUALIFICATION_FAILED`, `START_UNCONFIRMED`, `TRANSACTION_LOST`, `OPERATION_UNCONFIRMED`, `COMMIT_OUTCOME_UNKNOWN`, `COMMIT_CONFIRMED_CONNECTION_UNSAFE`, `ROLLBACK_UNCONFIRMED`, or `HOST_DISCARDED`. Work, completion, and handoff are fenced. The Host chooses disposal and any reconciliation. |

`COMMIT_OUTCOME_UNKNOWN` includes loss of the commit response after dispatch. `COMMIT_CONFIRMED_CONNECTION_UNSAFE` preserves an acknowledged commit when connection handoff cannot be confirmed. `TRANSACTION_LOST` identifies loss of authority to use the transaction on a signalled MariaDB `HY000/1020`. The code alone cannot certify rollback, its exact source, or replay safety. No work is replayed. The checkout publishes the terminal DTO once, before releasing the reservation and after completion checks. `settlement()` is a local read and returns null before a terminal result. `discardForHost()` drops the library's references without issuing explicit SQL. Driver cleanup may roll back automatically, and diagnostic extensions may retain references independently of the library.

#### 5.2.2 Optional verified apply and discard

[DEC-036](docs/decisions/DEC-036-pascalcase-enums-and-stable-settlement-json.md) defines one exclusive delegation for one transaction. The Host supplies an exact PDO or Pdo\Mysql object from pdo_mysql with native prepares, exception mode, the default statement class, no persistence and autocommit enabled. Supply it idle, with no pending transaction settings or resources and multi-statements disabled at construction. Keep raw aliases out of use, including through pools, reconnect, multiplexing or simultaneous enrollment in another capability. The package reserves the PDO object between Verified and Protected Transaction checkouts. Pagination registries remain separate. A trusted plan must preserve the same session and transaction, including the effects of its routines and triggers. The API does not establish safety for an external alias, a non-transactional side effect or a transaction-changing command.

Attachment performs no SQL. A refusal leaves the Host in control. The first start qualifies the session under reservation and verifies the qualified generation before work. The existing Catalog and Plan are used for both modes. Registered commands bind the exact named scalar values. The interface exposes a count or bounded rows, never a statement or PDO. The scope is valid only in the invoking Fiber or root context and closes before finalization. Reentry, stale scopes and a second operation are rejected before SQL. The checkout does not replay callbacks.

| Mode | APPLY | DISCARD |
| --- | --- | --- |
| Owned | Starts once, commits, and confirms the same idle session before returning payload. | Starts once, rolls back, and confirms the same idle session before returning payload. |
| Host | Host starts and may issue registered commands before or after one operation. The operation releases its savepoint and confirms continuity, then returns payload with `PendingHost`. | Acknowledged ROLLBACK TO and RELEASE plus confirmed continuity permit payload and `LocalUndone`. The Host decides the outer end in either case. |

An escaping callback Throwable retains its identity, including after a caught driver failure or a cleanup failure. The receiver preserves the first safety failure for fencing and settlement. A normal return from the callback after a latched failure is suppressed and that failure is thrown. A healthy generation may be rolled back or undone after a clean callback error. A failed control or uncertainty fences the checkout, suppresses payload and prevents further queries and handoff. A lost end reply records `Unknown`. An acknowledged end remains `Committed` or `RolledBack` if the later handoff check fails. Acknowledged rollback to the savepoint remains `LocalUndone` even when release or continuity cannot be confirmed.

The immutable snapshot is a local read and publishes before release of the reservation. Operation facts survive a later Host end. Transaction outcome is null while active. Disposition null means the checkout holds the connection, `Unchanged` is an untouched cancellation without server qualification, and `Reusable` attests eligibility at confirmed completion. `DiscardRequired` bars handoff even when the database effect is known. Successful handoff returns the same object once, while discard releases library references without an explicit database command. Disposal and loss of the final PDO reference do not attest transaction outcome.

See the [runnable Owned, Host and exception examples](examples/verified_transaction_usage.php).

#### 5.2.3 Safe matched mutation

[DEC-037](docs/decisions/DEC-037-safe-matched-mutation.md) defines an opt-in UPDATE by one unique integer identity. The Host supplies a reviewed schema-qualified permanent InnoDB table, a single-column primary key or UNIQUE NOT NULL key, and the allowed writable columns. The Host validates column limits, business rules, and the absence of temporary shadows, non-transactional effects, or triggers or cascades that change target identity or expand effects outside the reviewed contract. Ordinary foreign-key and unique constraints can enforce the Host's write. Values are typed parameters.

The operation reserves the actual non-persistent `PDO` or `Pdo\Mysql` instance with native prepares, buffered results, the standard statement class, and multi-statements disabled at construction. Exception, Silent and Warning modes are supported. Supply a read-write RC or RR session with strict SQL mode, foreign-key and unique checks enabled, stable settings, and no pending overrides or open result resources. Prevent raw alias activity, reconnect and multiplexing during the attempt. Session probes and PDO transaction status are taken together. The Host attests ownership and effective settings. The reservation guards participating Transaction entry points; the Host controls raw aliases and other capabilities.

| Mode | Admission | Normal outcome |
| --- | --- | --- |
| Owned | Explicit authority to start on a confirmed idle session with autocommit enabled. | true after acknowledged COMMIT and verified idle session. False after acknowledged ROLLBACK and verified idle session. Explicit completion suppresses chaining and connection release. |
| JoinHost | An explicit, still-active transaction owned by the caller. Autocommit may be enabled or disabled. | true after savepoint release and confirmed continuity. False after local undo, release and confirmed continuity. The caller manages the outer end. |
| Unqualified | An ineligible connection, conflicting claim, or JoinHost without an eligible active transaction, including an idle autocommit-off session. | Exception. The ownership mode never changes automatically. |

The operation locks and validates the target by equality on the declared key. A successful empty read sends no UPDATE and returns false after verified settlement. Absence is evaluated at that read; a later insert can still succeed under RC. After locking one matching row, the operation executes one UPDATE using the same target and key. A successful UPDATE with a count of zero or one is matched, including unchanged values with either FOUND_ROWS setting. A second row, invalid identity, or unexpected count fails. The result is not evidence that a value changed or that a pending Host write became durable.

The first driver or Host throwable retains its identity. For a driver false return the attempt captures available diagnostics before cleanup. It distinguishes successful EOF from read failure. Local cleanup uses only the operation's savepoint on a confirmed same active transaction. An acknowledged local undo remains known if subsequent RELEASE or verification fails. An acknowledged COMMIT remains known if the idle probe fails. Loss of the commit reply after dispatch leaves an unknown outcome and permits no further control or replay.

| `MatchedMutationDispositionEnum` PHP case | Backed value and JSON code | Host action |
| --- | --- | --- |
| `IdleConfirmed` | `IDLE_CONFIRMED` | The same connection was verified idle following its acknowledged owned end. |
| `HostActiveConfirmed` | `HOST_ACTIVE_CONFIRMED` | The Host still owns the active transaction. End it or perform separately authorized work according to Host policy. |
| `NoAccess` | `NO_ACCESS` | This attempt grants no authority over the connection, including an already claimed or retired PDO. |
| `DiscardRequired` | `DISCARD_REQUIRED` | Stop using this PDO and its aliases, including outer rollback, named-lock release, retry or fallback. Isolate the connection and reconcile the database outcome. The claim remains until the object is destroyed. |

Inspect the receipt from `settlement()` after return or exception before any other SQL. Its `disposition` is the PHP enum case and its JSON projection uses the backed code. Raw outer runners do not consume it on the caller's behalf. Locks can survive local rollback until Host completion. Choose a separately authorized legacy path before entering an attempt. See the [walkthrough](docs/guides/USAGE_GUIDE.md#safe-matched-mutation), [example](examples/safe_matched_mutation_usage.php), and [decision transition table](https://github.com/Maatify-ltd/php-persistence/issues/109#issuecomment-7242726875).

**Identity-based entry point (Added in 1.1.0).** `runByIdentity()` applies the same window, receipt and rules to a complete unique identity of one or several columns, with an optional automatic ownership. Its contract is in [Safe Matched Mutation by complete unique identity](#safe-matched-mutation-by-complete-unique-identity). The published `run()` above is unchanged.

**Lifecycle profile, added in `1.2.0`:** a fresh attempt from `withLifecycleFailures()` refuses a repeated or reentrant call of either entry point with `TransactionLifecycleException` instead of the published `LogicException`; see [lifecycle refusals](#matched-mutation-lifecycle-refusals).

**Explicit opt-in, added in `1.2.0`:** only a fresh attempt from `withGuardedNonStrict()` can use `runByIdentity()` on an otherwise eligible non-strict session under the [guarded diagnostic-count contract](#guarded-non-strict-matched-identity-mutation). Default attempts and legacy `run()` keep the strict SQL prerequisite above; factory-selected strict calls keep the same SQL and behavior.

#### 5.2.4 Optional transaction attempt

**Added in `1.1.0`.** This capability is new in Stable `1.1.0` and is not part of `1.0.0`.

`PdoOneShotTransactionAttempt` (added in `1.2.0`; the deprecated `PdoTransactionAttempt` behaves identically except for its lifecycle refusal type) runs one Host callback in a transaction on the Host's own PDO and publishes a receipt. `run()` commits, or keeps pending in the Host transaction, and returns the callback result unchanged. `runWithDecision()` settles the returned `TransactionDecisionCommand` and returns its payload unchanged. Both entry points share one execution; the callback runs once and nothing is retried. The Host keeps ownership of the connection. There is no checkout, factory or exclusive delegation. See [DEC-048](docs/decisions/DEC-048-one-shot-transaction-attempt.md) (which supersedes [DEC-041](docs/decisions/DEC-041-transaction-attempt.md)) and the [runnable example](examples/transaction_attempt_usage.php).

**Host obligations.** The Host gives this call serialized use of the PDO: no alias activity, reconnect, multiplexing or interleaving Fiber, and no use of a PDO that another capability has claimed or retired. In the owned path the Host attests that no next-transaction setting or other pending session effect is present. Every database effect to be settled is transactional. The callback runs no DDL or other implicit commit, never ends the transaction or touches the attempt's savepoints, does not continue after swallowing a transaction loss, and leaves no open cursor. The library cannot enforce these obligations against a Host that breaks them.

**Admission and preflight.** Admission is the same as the page read attempt ([§5.3.6](#536-optional-page-read-attempt)): an exact native `PDO` or `Pdo\Mysql` object with the `mysql` driver, `PDO::ERRMODE_EXCEPTION`, the default `PDOStatement` class and a non-persistent connection, checked before any SQL; a refusal throws `InvalidTransactionConfigurationException`. The preflight samples `inTransaction()`, reads `CONNECTION_ID()` and `@@SESSION.autocommit` with a released cursor, and samples `inTransaction()` again.

| Observed state | Path |
| --- | --- |
| Stable idle, server autocommit=1 | Owned |
| Stable active | Host savepoint |
| Stable idle, server autocommit=0 | Refused before control (`InvalidTransactionConfigurationException`) |
| Changed during preflight, or unreadable | Refused before control; the callback never runs (`TransactionExecutionException`) |
| Ineligible PDO object | Refused before SQL |

**Owned path.** `START TRANSACTION READ WRITE`, confirmation of the same active session, a witness savepoint, the callback, confirmation of the same active session, release of the witness, then `COMMIT AND NO CHAIN NO RELEASE` (apply) or `ROLLBACK AND NO CHAIN NO RELEASE` (discard), then confirmation of the same idle session. The witness proves that the transaction the attempt began is still the one it ends. After a callback or decision failure the same proof precedes `ROLLBACK AND NO CHAIN NO RELEASE`. An unconfirmed begin, session or witness stops the attempt before any end statement. Once an end statement has been dispatched, an uncertain reply is never followed by a second or blind end: the attempt keeps what was acknowledged and reports the rest as unknown.

**Host savepoint path.** An operation savepoint, confirmation of the same active session, the callback, then `RELEASE SAVEPOINT` (apply) or `ROLLBACK TO SAVEPOINT` and `RELEASE SAVEPOINT` (discard or failure), then confirmation of the same active session. The attempt never begins, commits or rolls back the Host transaction. After an unacknowledged release on apply it sends no blind undo.

**Exceptions.** The original driver, callback or library throwable escapes unchanged. A failure the library detects, such as a control statement that returns `false`, a changed state, an unconfirmed session or a callback value that is not a command in `runWithDecision()`, throws `TransactionExecutionException`. A second or reentrant call of `PdoOneShotTransactionAttempt`, and an explicit serialization or restoration of it, throws `TransactionLifecycleException` before I/O. The deprecated `PdoTransactionAttempt` throws `LogicException` for the same cases. Neither refusal replaces an existing receipt. The only intentional change of an internal invariant is that an unreachable witness-savepoint guard now throws `TransactionExecutionException` instead of `LogicException`; it has no documented or reachable contract. A genuine external Throwable, including a `LogicException` thrown by the callback, keeps its exact type, object and precedence.

**Receipt.** `settlement()` describes this attempt only. An observation is never authority to reuse a pooled connection.

| Field | Meaning |
| --- | --- |
| `ownership` | `NotAdmitted`, `Owned` or `HostSavepoint`. `Owned` is recorded when the owned path is selected, before `BEGIN` is acknowledged. |
| `operationOutcome` | `NotRun` before the callback. `Committed`, `RolledBack` or `LocalUndone` only after the end or undo was acknowledged. `LocalUndone` proves the operation-local undo and nothing about the later fate of the Host transaction. `PendingHost` after an acknowledged release confirmed by the same active session. Otherwise `Unknown`. |
| `transactionOutcome` | `Committed` or `RolledBack` only after the owned end was acknowledged; a later failed check never erases it. `NotOwnedPending` when the savepoint settlement completed and the same active Host session was confirmed. A settlement step that failed or could not be confirmed leaves `Unknown`, even when the session was then observed active (see `connectionObservation`). `Lost` when the same session was confirmed without the transaction the attempt ran in, which does not say how it ended or whether earlier Host writes survived; never assume rollback or retention. `Unknown` when `BEGIN` was sent and no end was acknowledged, or the Host transaction could not be confirmed. |
| `connectionObservation` | `IdleObserved` or `ActiveObserved` when the attempt confirmed the same session in that state; `Unconfirmed` otherwise. |
| `hostAction` | `None`: no extra recovery. `ResolveHostScope`: the same session was observed after the failure, and the Host resolves its own transaction scope before any further SQL. `StopAndReconcileConnection`: no further SQL on that PDO; reconcile or retire it. |
| `failureStage`, `failureSqlState`, `failureDriverCode` | The first failure. The SQLSTATE and code come from the failed call only: a thrown driver error's own `errorInfo`, or the `errorInfo()` of the statement or PDO whose call returned `false`. A callback or decision failure that is not a driver error has none. |
| `cleanupStatus`, `cleanupFailureStage`, `cleanupSqlState`, `cleanupDriverCode` | Settlement cleanup of a failure, not the ordinary discard. `NotNeeded` when none was owed. `Confirmed` when the owed rollback or savepoint undo was acknowledged and confirmed. `Unconfirmed` when owed cleanup failed, could not be attempted or could not be authorized, including an owned transaction whose `BEGIN` or end was not acknowledged. The first cleanup command that failed is kept with its own facts. |

An attempt that ends without a terminal record, for example when a suspended Fiber is destroyed inside the callback, publishes a conservative receipt with `Unconfirmed` and `StopAndReconcileConnection`.

**Trace boundary.** With `zend.exception_ignore_args=0`, the attempt's own frames and the savepoint frames it uses carry a driver holder instead of the PDO, including on an early refusal and on a repeated or reentrant call. This boundary excludes Host frames, the callback's closure graph and arbitrary object introspection. The throwable's identity is never changed.

**Limits.** One operation per attempt. There is no automatic replay, no reuse certification, no recovery of a half-open connection, and no protection against non-transactional effects in the callback.

### 5.3 `PdoPaginator::paginate()`

```text
Host Input (PageRequest, PdoPaginationQueryDescriptor, PaginationConfig, mapper)
    → paginate(...)
        → normalize page/perPage/sort → two independent count statements
        → data statement (skipped when filtered = 0) → map rows
    → Result: PageResultDTO<TItem>
```

Never begins, commits, or changes a transaction; it runs whatever statements the caller's connection is already in, or not in.

- **`page` normalization:** `null`, non-integer text, text outside the `PHP_INT_MIN..PHP_INT_MAX` range, or a parsed integer below `1` → `1`. Accepted text is an optionally-signed run of decimal digits after trimming.
- **`perPage` normalization** (independent of `page`): `null`, non-integer text, or out-of-range text → `PaginationConfig::$defaultPerPage`; an in-range integer below `$minPerPage` → `$minPerPage`; above `$maxPerPage` → `$maxPerPage`; otherwise the value itself.
- **Sort resolution:** For a non-null `sortBy` from `PageRequest`, the paginator applies `trim()` before checking the key and looking up `$config->sortWhitelist`. A null, empty, invalid, or unlisted key selects `$config->defaultSortBy`. For example, the request value `"id\n"` selects `id` when `id` is whitelisted. An LF within the trimmed key makes it invalid. The paginator trims a non-null `sortDirection` and matches `ASC` or `DESC` case-insensitively, falling back to `$config->defaultSortDirection` for a null or unmatched value.
- **Counting:** `$query->totalSql` and `$query->filteredCountSql` are each executed independently and must return exactly one row with exactly one column. The value must be a non-negative PHP integer or a string matching `\A[0-9]+\z` whose numeric value is within `0..PHP_INT_MAX`. Leading zeroes are accepted. Count strings are validated as returned by PDO, so any whitespace, including a trailing LF, is invalid. Any invalid value throws `PaginationExecutionException`.
  - **The count statements and the optional data statement execute separately.** A caller that needs one snapshot must run the whole call using consistent, non-locking reads on transactional tables under a compatible isolation level such as InnoDB `REPEATABLE READ`. Autocommit and `READ COMMITTED` can observe a concurrent commit between statements, including when `READ COMMITTED` runs inside a transaction. `PdoPaginator` leaves transaction and isolation control to the caller.
- **Empty-result shortcut:** when `filtered === 0`, the method returns immediately with `page = 1`, `data = []`, `totalPages = 0`, `hasNext = hasPrevious = false`, **without running the data query at all**.
- **Page clamp:** when the normalized `page` exceeds the computed `totalPages`, it is reset to `1` (not clamped to the last page).
- **Data query:** `$query->dataSql` is wrapped with an `ORDER BY <resolved sort column> <direction>[, <tie-breaker column> <tie-breaker direction>]` (the tie-breaker clause is omitted when it resolves to the same quoted column as the primary sort) and a `LIMIT`/`OFFSET` bound through the reserved parameter names `__pagination_limit`/`__pagination_offset` as integers. Each fetched row must be a non-empty associative array with string keys; it is passed to `$mapper`, whose return value must be an `array` or `object`.
- **Long text sort keys:** the server can sort by only the first `max_sort_length` bytes (default 1024) of a value. Different long texts then compare as equal, and the order among them is undefined. If text alone provides uniqueness, pages can repeat some rows and omit others without any concurrent write. While the result set and the counts stay the same between pages, a unique numeric tie-breaker makes the order total, so each row appears once. Rows whose keys are cut to equal bytes then follow the number, not the text. The tie-breaker does not prevent drift between different snapshots. The setting can also affect `GROUP BY` and `DISTINCT`, so the Host checks its count SQL as well as its data SQL. The paginator neither detects truncation nor changes the setting. See [Sorting by long text](docs/guides/USAGE_GUIDE.md#sorting-by-long-text).
- **Result:** a `PageResultDTO` with `hasNext = page < totalPages` and `hasPrevious = page > 1 && totalPages > 0`.

#### 5.3.1 Optional C1 snapshot pagination

The Host grants one live PDO session exclusively for one page. The session must be clean, without an explicit or implicit transaction or pending next-transaction settings. It must use `pdo_mysql`, `PDO::ERRMODE_EXCEPTION`, server `autocommit=1` and effective `REPEATABLE READ`. The Host supplies the session provenance and the ability to keep the checkout out of circulation or discard it. C1 checks observable eligibility and verifies session continuity before relying on inspected server settings, including when those settings rule out C1. The Host delegates a session without automatic reconnect or replay. C1 performs no reconnect, reset, or retry. Session defaults and `PDO::inTransaction()` alone cannot certify a checkout or detect a pending one-shot override.

C1 takes an already built descriptor and begins one owned `READ ONLY` transaction. Its guarantee is one InnoDB read view for the eligible non-locking count and data reads, including qualified subqueries. The consumer owns the predicates, count semantics, filters and ordering. Use a mapper that only maps the returned row, without further I/O or reliance on the connection after settlement. An independent earlier read required to build the descriptor is outside the guarantee. Page-to-page stability across calls is outside this scope.

C1 closes its read resources and verifies the delegated transaction and session before and after its own `COMMIT` or `ROLLBACK`. It explicitly suppresses chaining and release on these commands. It preserves session settings and PDO attributes. Page output requires confirmed completion. A PDO or mapper throwable escapes unchanged. On failure, C1 attempts rollback only for a confirmed owned scope with confirmed resource cleanup. An unconfirmed start, cleanup or finish keeps the checkout out of circulation.

| Outcome JSON code | Meaning for the Host |
| --- | --- |
| `UNCHANGED` | Known ineligibility before starting the transaction. The original Host policy retains the connection. This outcome grants no clearance for a new checkout. |
| `REUSABLE` | Confirmed completion of the owned transaction on the same session with released resources. A read failure followed by confirmed cleanup can also produce this outcome. |
| `DISCARD` | Connection or completion is unconfirmed, including a failed commit. The Host retires the checkout. |

The Host settles the exact checkout after the outer invocation completes, even on exception. An attempt without a terminal outcome keeps the checkout out of circulation. The Host must hold it out of circulation by default and make it available only after successful settlement. It retains ownership of the connection, reset and disposal and rejects a stale or foreign outcome. A failed settlement must leave the checkout unavailable and must preserve any original page failure. See [the standalone example](examples/pagination_snapshot_usage.php) for a fresh non-persistent connection.

#### 5.3.2 Optional forward-only Keyset pagination

**Host integration.** At startup, register one trusted `KeysetQueryDescriptor` per query shape and construct a paginator from the Host's deployment keyring. Use an InnoDB table with a stable, unique integer `id` and values in `1..PHP_INT_MAX`. The table can be a single bare name or a schema-qualified name. Project a nonempty list of unqualified names. Identifiers match `[A-Za-z_][A-Za-z0-9_]*` as supplied. Duplicate projection names and the reserved `__ks_id` are rejected regardless of case. The query ID and revision are nonempty, and both predicates are nonblank.

The Host supplies side-effect-free predicates registered from trusted code. The predicates use the table alias `t` and named PDO placeholders only, each name used once across both predicates. The declaration is a list of distinct names matching the ASCII identifier pattern without a leading colon. Keyset reserves the prefix `__ks_` regardless of case. It rejects the literal text `:__ks_` anywhere in either predicate, including quotes and comments, regardless of case. Registration owns the correspondence between real SQL placeholders and the declarations. The package performs this bounded text check and validates the binding map before `prepare()`. PDO can accept some ineligible shapes under emulation, including a repeated marker.

Pass an eligible `pdo_mysql` connection, in `ERRMODE_EXCEPTION` and `CASE_NATURAL`. Native and emulated prepares are eligible. The Host authorizes every request and supplies a trusted, nonempty scope identifying the actual dataset, tenant, and effective authorization boundary. If two sources use the same SQL and bindings, the Host supplies distinct scopes. The operation issues one bounded SELECT in the current read view. The Host retains the connection attributes, isolation and all transaction commands, and decides how to handle the connection after failure.

**Read and resume.** With a null cursor, the paginator reads the first page. For a continuation, give the same registration, scope, bindings, and effective limit with the returned `nextCursor`. An omitted limit uses the default and a supplied limit must be in `1..maxLimit`. The read groups the scope and filter predicates individually. The continuation adds `t.id > :__ks_after`, bound as an integer. Both reads use `id ASC` and fetch up to `limit + 1`. Projected columns must match the registered names. Every raw ID, including the extra row, must be a positive in-range integer or its canonical ASCII decimal representation and must strictly increase. After confirmed statement release the mapper receives only displayed rows in order. The extra row determines `hasNext`, and the next cursor comes from the last displayed raw ID. The empty page result is `[]/false/null`. Each request reads its own view. Changes to membership between reads are visible according to the Host's transaction and isolation.

**Cursor v1.** Treat the returned cursor as opaque when forwarding it. Its signed position is readable, and it carries no time-to-live. Verification binds it to the query ID and revision, the trusted scope, both query texts, the effective limit, and the exact typed bindings. A change in that context invalidates it before the page query. During rotation retain the old ID and secret while accepting old cursors, issue with the new active ID, and remove the old ID to retire its cursors. Keep the same keyring across workers and never reuse a key ID for a different secret. The exact signing and context format is recorded in the [approved v1 design](https://github.com/Maatify-ltd/php-persistence/issues/35#issuecomment-7056253955).

**Failures.** Rejected cursors get a common `InvalidKeysetCursorException` message. The package distinguishes normal fetch completion from a PDO-reported failure, and preserves the primary failure if cleanup fails as well. A false return from PDO or invalid row and mapper results raise `PaginationExecutionException`. An unsuccessful close or cursor issuance prevents result delivery. A PDO or mapper throwable propagates unchanged. See the [runnable Composer example](examples/pagination_keyset_usage.php) for first-page and continuation calls.

### 5.3.3 Optional B pagination in a Host-owned transaction

**Ownership and eligibility.** The Host supplies its exclusively owned, non-persistent pdo_mysql PDO or Pdo\Mysql object with ERRMODE_EXCEPTION and the default PDOStatement class. The Host routes connection use through the source for the duration of delegation and retains it until handoff or discard. Shared references from before delegation, automatic reconnect or replay, and session multiplexing invalidate eligibility. B leaves connection attributes in the Host's control. It requires one stable session with autocommit enabled. One live source registration per PDO object is enforced in the process, including after handoff when that object still exists. The source permits one active checkout.

**Registration and transaction proof.** Register non-locking, side-effect-free InnoDB page plans and trusted Host commands. Each SQL statement declares its own unique names. The values are an exact named map of string, int, bool, or null. The Host is responsible for SQL semantics and template placeholder positions. Catalog lookups use PHP array-key semantics, including decimal string identifiers that PHP stores as integer keys. A bounded command must set a positive maxRows. If it exceeds the bound, it reports the row-limit failure after cleanup and scope confirmation. If confirmation fails, the source quarantines and still reports the row-limit failure. Its rows preserve the aliases and keys returned by PDO::FETCH_ASSOC, including numeric keys. Pagination data rows require string keys before mapping. A command declared `PreservesTransaction` must be incapable of changing the session or current transaction. The default effect invalidates the generation before the command is sent. Ambiguity quarantines the source. The Host requests beginRepeatableRead() on an idle checkout. Under the reservation, B sends SET TRANSACTION ISOLATION LEVEL REPEATABLE READ followed immediately by START TRANSACTION in the requested access mode. The confirmed same session and active transaction establish a new generation. An idle session with a pending next-transaction setting that B has not confirmed consumed is eligible for reconciliation, and becomes eligible for ordinary release after a qualified begin and confirmed end. The Host's explicit commit() and rollBack() use AND NO CHAIN NO RELEASE and confirm the same session without an active transaction. There is no retry or automatic completion on a page path.

**Page and settlement.** The Host authorizes a page on the proven generation, then creates an attempt before calling the paginator. A single reservation covers Host commands and page reads. Authorizations are consumed only on admission. A busy but otherwise eligible grant can be used in a fresh attempt. B completes and closes the count and data statements before calling the mapper. It checks the transaction again before publishing the terminal settlement and opening the reservation. Driver and mapper throwables propagate as the original objects. After a statement-level cardinality, data, or syntax/access-rule error in an eligible registered read, B still checks resource and transaction continuity. A driver failure that leaves the transaction effect uncertain quarantines the source. Ordinary exception arguments from B carry no PDO or statement, including through recoverable wrappers.

An attempt is `New`, `Running`, or `Terminal`. settlement() returns null before it is terminal and returns the same immutable, resource-free value afterward, including after a subsequent read, release, retirement, or discard. A repeat invocation of the same attempt rejects without changing its settlement.

| Disposition JSON code | Reason JSON codes and effect |
| --- | --- |
| NOT_ACCEPTED | SOURCE_UNAVAILABLE, STALE_CONTEXT, GRANT_CONSUMED, or BUSY, in that order when several apply. The attempt has performed no database I/O. |
| RETURNED_TO_HOST | PAGE_COMPLETED or READ_FAILED after confirmation of the resource and transaction scope. The source still holds the connection. |
| HOST_ACTION_REQUIRED | RESOURCE_RELEASE_UNCONFIRMED, SCOPE_UNCONFIRMED, or SETTLEMENT_UNCONFIRMED. B invalidates the generation and quarantines the source before relinquishing the reservation. In an accepted invocation that returns or throws, a terminal fallback remains available even if ordinary settlement cannot finish. |

**Release, retirement, and discard.** release() makes the source available to another checkout only after confirmed idle status and resolution of pending settings and resources. retireForHost() permanently invalidates the source and transfers the same PDO after confirmed resource release. `ReturnedIdle` certifies the known idle state. `ReturnedForReconciliation` asks the Host to resolve the connection before further circulation. An unresolved resource prevents transfer. The Host can call discardForHost() to permanently invalidate the source and drop the library's references. This call initiates zero explicit SQL, state probes, or transaction-end commands. PDO or its driver may automatically send ROLLBACK or perform other I/O or close the session when the last reference is released. The caller does not receive an acknowledgement of transaction outcome, timing, or server closure. A retirement or discard request while a reservation is held is rejected.

See the [Host Snapshot B example](examples/pagination_host_snapshot_usage.php) for a read-only page attempt, qualified rollback on read failure, and explicit connection disposition.

See [DEC-036](docs/decisions/DEC-036-pascalcase-enums-and-stable-settlement-json.md).

### 5.3.4 Optional static composite Offset pagination

The Host builds one `StaticSortPlan` for a query shape and can reuse it across requests and connections. `PdoPaginator::paginateWithStaticSort()` uses the same Offset bounds, counts, mapper, PDO error handling, and `PageResultDTO` as [§5.3](#53-pdopaginatorpaginate). The existing paginator entry point and the C1, B, and Keyset paths retain their own contracts.

- **Plan:** the keys of `profiles` are the keys available to this call. Each key must already exist in the config's `SortWhitelist`. Declare the default key explicitly and include at least one composite profile. Every entry is validated when constructing the plan. Invalid profiles raise `InvalidPaginationConfigurationException`.
- **Terms:** a composite profile holds one to three additional terms in order. Each term has an `identifier` string and may have a fixed `direction` of type `SortDirectionEnum`. Omitting `direction` uses the resolved primary direction. Each identifier uses the `SortWhitelist` path grammar. Composite profiles reject the same path twice, including the primary path, using ASCII case-insensitive comparison without changing SQL spelling. Different aliases or qualification can represent the same column. The Host checks these equivalences in its query.
- **Explicit legacy profile:** a `null` profile uses the standard primary/tie-breaker clause, including its identical-identifier rule. A composite profile instead supplies the entire order by adding its terms to the primary. It supplies its own tie-breaker.
- **Request:** §5.3 resolves the key and direction independently. A key missing from the underlying whitelist falls back to the default. A key in that whitelist that is excluded from the static plan raises `InvalidPaginationQueryException` before any SQL, even if there are no matching rows.
- **Result and ownership:** `sortBy` and `sortDirection` still identify the effective primary choice. The array and JSON shape remains `PageResultDTO`. The Host supplies trusted SQL and identifier paths and verifies a total order over the actual result, including joins, NULLs, collation, and the [`max_sort_length` limit](docs/guides/USAGE_GUIDE.md#sorting-by-long-text) on text terms. Use a qualified caller-managed transaction when the page needs one read view. Independent requests can see a different dataset. The method does not change PDO attributes or take transaction ownership.

See the [runnable example](examples/pagination_static_sort_usage.php) and [DEC-024](docs/decisions/DEC-024-optional-static-composite-offset-pagination.md).

### 5.3.5 Optional dynamic Offset sorting

`PdoPaginator::paginateWithDynamicSort()` uses the Offset count sequence, page and size normalization, overshoot reset, mapper, integer LIMIT/OFFSET bindings, and PDO failure behavior in [§5.3](#53-pdopaginatorpaginate). The Host supplies trusted SQL, identifiers through `SortWhitelist`, the connection and any shared read view.

1. The Host's default and tie identifiers are checked first. The request must carry null `PageRequest::$sortBy` and `$sortDirection`. `$sorts` must be a PHP list of zero to three terms with exactly two string fields, `key` and `direction`. Each key must match a whitelisted public label exactly. Directions accept ASCII `ASC`/`DESC` case-insensitively, with no trimming. Malformed or unauthorized requests fail before query preparation. An empty list means use the configured default and its direction. Only an empty list selects the default automatically.
2. For identifier comparison, qualifier segments must match exactly and the final segment compares case-insensitively in ASCII. If all segments would match after folding but a qualifier differs in case, the combination fails with `InvalidPaginationConfigurationException` before SQL. This check applies to default versus tie, requested terms versus one another, and requested terms versus the tie. The emitted spelling is the Host's original mapped spelling. The Host establishes equivalence for different paths such as `id` and `o.id` or two projection aliases.
3. An explicit request cannot repeat a public key or its equivalent SQL path. The canonical tie key is reserved unless the Host enables `allowTieBreakerSelection`. Deliberately whitelisted aliases to the same tie path can be selected under either setting. If a selected term resolves to the tie, it must be last or alone. Its requested label and direction are kept. The Host reserves the physical column by withholding its selectable aliases and reserving the canonical key.
4. The effective SQL order is the selection, or the default for an empty selection, with the configured tie appended when its path is absent. A default that already uses the tie path keeps its own label and direction. The Host chooses a tie unique on the actual result rows under JOIN, NULL and collation behavior. A long text tie is also subject to the [`max_sort_length` limit](docs/guides/USAGE_GUIDE.md#sorting-by-long-text). A three-term request can produce four SQL terms. The term limit bounds the input shape. Query cost depends on the query, indexes and data. Different snapshots can produce Offset drift even with a total order.
5. The returned `MultiSortPageResultDTO` exposes the `PageResultDTO` plus the normalized selected list and exact effective order, including when filtered count is zero or the page resets to one. An automatically appended tie appears only as the last term with `key: null` and its actual direction, regardless of the selection policy. An explicitly selected or configured default label may appear. The result carries public labels and directions. SQL identifiers stay in the validated execution order.

Existing `paginate()`, static sort, C1, B, and Keyset calls keep their own result contracts. See [DEC-025](docs/decisions/DEC-025-optional-dynamic-offset-sort-contract.md) and the [runnable dynamic example](examples/pagination_dynamic_sort_usage.php).

### 5.3.6 Optional page read attempt

**Added in `1.1.0`.** This capability is new in Stable `1.1.0` and is not part of `1.0.0`.

`PdoOneShotPageReadAttempt::run()` (added in `1.2.0`; the deprecated `PdoPageReadAttempt` behaves identically except for its lifecycle refusal type) reads one page on the Host's own PDO. It uses the page engine of [§5.3](#53-pdopaginatorpaginate), so normalization, counts, the empty-result shortcut, page reset, sorting, mapper validation and `PageResultDTO` are the same as `paginate()`. The Host keeps ownership of the connection. There is no checkout, factory or exclusive delegation. See [DEC-050](docs/decisions/DEC-050-one-shot-page-read-attempt.md), which supersedes [DEC-040](docs/decisions/DEC-040-page-read-attempt.md), and the [runnable example](examples/pagination_page_read_usage.php).

**Host obligations.** The Host gives this call serialized use of the PDO: no alias activity, reconnect, multiplexing or interleaving Fiber, and no use of a PDO that another capability has claimed or retired. In the owned path the Host attests that no next-transaction setting or other pending session effect is present. The attempt overrides and consumes a pending isolation setting, which cannot be detected. Queries are trusted, single-statement, non-locking InnoDB reads without side effects that are compatible with a snapshot. The descriptor rejects `;` but is not a parser. The mapper only maps the row and does not use the same PDO. The library cannot enforce these obligations against a Host that breaks them.

**Admission.** Before any SQL, the attempt requires an exact native `PDO` or `Pdo\Mysql` object with the `mysql` driver, `PDO::ERRMODE_EXCEPTION`, the default `PDOStatement` class and a non-persistent connection. It does not change PDO attributes or session defaults. Native and emulated prepares and buffered and unbuffered queries are supported. A refusal throws `InvalidPaginationQueryException`.

**Preflight.** It samples `inTransaction()`, reads `CONNECTION_ID()` and `@@SESSION.autocommit` with a tracked and released cursor, and samples `inTransaction()` again. A changed state, for example a stale report refreshed by the read, is never an idle admission.

| Observed state | `SnapshotRequired` (default) | `SnapshotOrHostTransaction` |
| --- | --- | --- |
| Stable idle, server autocommit=1 | Owned | Owned |
| Stable active | Refused before control | Host-managed |
| Stable idle, server autocommit=0 | Refused before control | Host-managed; the read can begin an implicit transaction for the Host |
| Changed during preflight, or unreadable | Refused, no control or data SQL | Same |
| Ineligible PDO object | Refused before SQL | Same |

**Owned path.** `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` for the next transaction only, then `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`, then confirmation of the same active session. The page is read with tracked cursors. Release and the same active session are confirmed, then `COMMIT AND NO CHAIN NO RELEASE`, then the same idle session. The page is returned only after that confirmation. After a read or mapper failure, the attempt releases the cursor once, confirms the same active session, sends `ROLLBACK AND NO CHAIN NO RELEASE` and confirms the same idle session. An unconfirmed release, start or session, or a lost reply, stops the attempt without any end statement. Nothing is retried, and the mapper is never called again.

**Host-managed path.** The page runs in the Host's transaction state without `SET`, `START`, `COMMIT` or `ROLLBACK`, including on failure. Consistency is whatever the Host transaction provides. Under `READ COMMITTED` the counts and data can see different commits. After the cursor is confirmed released, the attempt inspects the same session with a tracked and released `SELECT CONNECTION_ID()`, which reads no table, and with the driver state that reply refreshes. A page is returned only with that confirmed observation. An admitted active scope that ended during the read is a failure, not a completion; an admitted idle session with server autocommit off may become active through the read itself. After a read failure, an unconfirmed cursor release stops without that probe. Otherwise only a confirmed same-session observation yields `ResolveHostScope`; any other result yields `Unconfirmed` and `StopAndReconcileConnection`. A released cursor alone is never evidence that the session remains.

**Exceptions.** The original driver, mapper or library throwable escapes unchanged. A failure the library detects, such as a statement that returns `false`, a changed state or an unconfirmed session, throws `PaginationExecutionException`. A second or reentrant call, an explicit serialization and an explicit restoration throw `PaginationLifecycleException` from `PdoOneShotPageReadAttempt` (`LogicException` from the deprecated class), before I/O and without replacing the receipt. A genuine external Throwable, including one of either refusal type thrown by the mapper, escapes unchanged: provenance is the origin of the throw, not the caught type. The receipt and its Host action belong only to the first attempted read and its PDO; a refused repeat or reentry, possibly with another PDO, is never covered by it and grants no recovery or reuse authority for that PDO. This is a documented boundary, not an enforceable sandbox.

**Receipt.** `settlement()` describes this attempt only. An observation is never authority to reuse a pooled connection.

| Field | Meaning |
| --- | --- |
| `scope` | `NotAdmitted`, `Owned` or `HostManaged`. `Owned` is recorded when the owned path is selected, before `START` is acknowledged; `transactionOutcome` says whether it started and ended. |
| `consistency` | `SingleSnapshot` only for a returned owned page. `HostDefined` only for a returned Host-managed page. Otherwise `NotEstablished`. |
| `transactionOutcome` | `Committed` or `RolledBack` only after the end was acknowledged; a later failed check never erases it. `Unknown` when `START` was sent and no end was acknowledged. `NotOwned` for the Host-managed path. |
| `connectionObservation` | `IdleObserved` or `ActiveObserved` when the attempt confirmed or sampled that state; `Unconfirmed` otherwise. |
| `hostAction` | `None`: no extra recovery. `ResolveHostScope`: the same session was observed after the failure with its cursor released, and the Host resolves its own transaction scope before any further SQL. `StopAndReconcileConnection`: no further SQL on that PDO; reconcile or retire it. |
| `failureStage`, `failureSqlState`, `failureDriverCode` | The first failure. A failed tracked cursor release is `CursorRelease` wherever it occurs; the Host-managed observation is `Read`. The SQLSTATE and code come from the failed call only: a thrown driver error's own `errorInfo`, or the `errorInfo()` of the statement or PDO whose call returned `false`. For a failure that did not come from the Host mapper, reading a thrown error's own `errorInfo` is best effort: if the accessor throws, the first `Throwable` is kept, cleanup continues and the recorded facts come from the failed call or stay `null`, with no invented code. A Throwable thrown by the Host mapper is external, even a `PDOException` with a readable valid `errorInfo` or one raised by another resource the mapper uses: it is latched at the mapper invocation boundary as a `Read` failure with no driver facts, its diagnostics are never read to decide its origin, and the exact object is rethrown. That boundary does not retype what the mapper returns: an invalid result is refused by the existing validator with its package exception. A validation or continuity failure also has none, and an earlier diagnostic on the PDO is never used. |
| `cleanupStatus`, `cleanupFailureStage`, `cleanupSqlState`, `cleanupDriverCode` | `NotNeeded` only when no cursor release or owned end was owed. `Confirmed` when every owed release, and any owed rollback, was confirmed. `Unconfirmed` when owed cleanup failed, could not be attempted, or could not be authorized, including an owned transaction whose `START` or end was not acknowledged. The first cleanup command that failed is kept with its own facts; the stage is null when no cleanup command failed. A failed release is never attempted again and no second error is invented. No rollback is owed after an acknowledged end. |

An attempt that ends without a terminal record, for example when a suspended Fiber is destroyed inside the mapper, publishes a conservative receipt with `Unconfirmed` and `StopAndReconcileConnection`.

**Trace boundary.** With `zend.exception_ignore_args=0`, the attempt's own frames and the page engine frames it uses carry driver holders instead of the PDO or its statements, including on an early refusal. This boundary excludes Host frames, the caller's closure graph and arbitrary object introspection. The throwable's identity is never changed.

**Limits.** One page only. There is no consistency across pages, no reuse certification, no recovery of a half-open connection, and no protection against SQL with side effects.

### 5.4 `ScopedOrderingManager`

The host owns the table schema. The locking and rollback behavior described below requires a transactional storage engine that provides row locks and savepoints. Integration tests use InnoDB on MySQL and MariaDB. On a nontransactional table, a failed move can leave earlier shifts in place.

`$updatedAtValue` must be null if and only if `updatedAtColumn` is null. When configured, raw and protected moves require a valid Gregorian date and 24-hour time in `YYYY-MM-DD HH:MM:SS` format, with an optional decimal point and 1–6 fractional-second digits. Invalid values raise `InvalidOrderingOperationException` before Ordering SQL. The accepted string is bound unchanged and is written only to the target row when it actually moves. Format the value in the intended Host timezone and choose precision supported by the underlying column. [DEC-033](docs/decisions/DEC-033-validate-ordering-mutation-timestamps.md) records this change from RC.2, which passed a supplied string through to the driver.

All four methods first validate scope usage (`$scopeValue` consistent with `$config->scopeColumn`/`$config->nullableScope`); `getNextPosition`, `getNextPositionForUpdate`, and `moveWithinScope` throw `InvalidOrderingOperationException` on misuse, while `rowExistsInScope` additionally just returns `false` for `$id <= 0` without throwing (`moveWithinScope` throws `InvalidOrderingOperationException` for `$id <= 0` or `$newOrder <= 0`).

The host selects the PDO error mode. Ordering uses it as configured, including `ERRMODE_EXCEPTION`, `ERRMODE_SILENT`, and `ERRMODE_WARNING`. A statement failure reported through a return value raises `OrderingExecutionException`. In warning mode, PDO can also emit its usual warning. Any throwable from PDO or the host's warning handler propagates unchanged. A successful empty scope or missing row keeps the result documented below.

Returned order values must be integers in the running PHP process's `PHP_INT_MIN..PHP_INT_MAX` range. The manager validates decimal strings returned by PDO before conversion. A non-integer or out-of-range value raises `OrderingExecutionException`. Both next-position methods raise that exception when the maximum is `PHP_INT_MAX`. A move rejects an out-of-range order encountered in its locking reads before writing any rows. See [DEC-017](docs/decisions/DEC-017-ordering-integer-boundaries.md).

#### `getNextPosition()`

Returns `MAX(orderColumn) + 1` (or `1` for an empty scope) with a **plain, non-locking read**, excluding soft-deleted rows when `deletedAtColumn` is configured. It does not start a transaction and does not lock anything; concurrent inserts into the same scope must be serialized by the caller (for example a lock on a parent row). Under `REPEATABLE READ`, this read uses the transaction's existing consistent-read snapshot — a locking read taken afterward does **not** refresh it, so this value can be stale inside a long-running caller transaction unless no older snapshot exists yet (outside a transaction, under `READ COMMITTED`, or when the caller's own serialization lock was already taken before this read).

#### `getNextPositionForUpdate()`

Requires an **active caller-owned PDO transaction**. The optional fourth argument `$maxTailReads` defaults to **64** and accepts **2–512** inclusive. Invalid limits, scopes or transaction state raise `InvalidOrderingOperationException` before SQL. The limit counts locking reads from the first `SELECT … ORDER BY orderColumn DESC, idColumn DESC LIMIT 1 FOR UPDATE`. An allocation succeeds after two consecutive matching tail values, including a match on the last allowed read. An empty scope still requires two reads and returns `1`.

If the tail remains unstable, the call closes the final cursor and raises `OrderingExecutionException` with `getMeta()['reason'] === 'TAIL_READ_LIMIT_EXCEEDED'` and integer `getMeta()['maxTailReads']`. Driver, fetch and cursor-close errors retain priority. The limit bounds the number of reads. Each read can still wait according to server policy. The Host owns earlier writes and acquired locks and decides when to commit, roll back or retry.

A successful current read can see new commits and the transaction's own writes. Concurrent first inserts into an empty scope need caller coordination. The row scan and lock can cover more than the active scope without a suitable `(scope, order)` index. Under `REPEATABLE READ` the lock can also cover the gap above the last scanned row. Lock timeouts and deadlocks follow the error-mode policy above. See §7.3 for MariaDB `1020`.

Existing positional and named calls keep their argument names, defaults and `int` return type. Reflection exposes the optional fourth argument. Compared with RC.2, a call that would stabilize only after 64 reads can now fail unless given a larger valid budget. [DEC-021](docs/decisions/DEC-021-bound-ordering-tail-reads.md) records this approved behavior change.

#### `moveWithinScope()`

Never trusts a caller-supplied "current order"; it first locks the active ordering scope and derives its maximum from that locking read. It then reads the target’s current order through a separate locking query. A positive `$newOrder` is limited to `min($newOrder, max(1, $lockedMaximum))`. Starts and owns a transaction if none is active. Otherwise the caller retains transaction control.

The range shift runs while the target row still occupies its original position. A uniqueness constraint on the order column or on the scope and order columns can reject an intermediate update, even when the intended final order would satisfy the constraint. For general reordering, use a schema that permits these intermediate positions. If the Host requires unique dense positions, see the [protected B1 profile](#541-protected-unique-safe-ordering-b1).

- Returns `true` on a successful move, and `true` (as a no-op, no SQL mutation issued beyond the scope lock and the read) when the row is already at the requested/clamped position.
- Returns `false` for a missing target or a zero-row target update once the required settlement below succeeds. The caller-owned path detects a missing target before opening a savepoint.
- **Participating in a caller-owned transaction:** only once the row is confirmed to exist *and* its clamped target order actually differs from its current order (the no-op and missing-row cases above never reach this point) does it open an operation-local savepoint (`SavepointScope::begin()`), immediately before the first mutating statement. A `Throwable` from the range-shift or target-write statements triggers best-effort `cleanupAfterFailure()`. The cleanup attempts `ROLLBACK TO` only if PDO reports an active transaction, and attempts `RELEASE` only after the rollback is acknowledged. The original `Throwable` is rethrown unchanged. When the shifts succeed and the target update reports zero affected rows, both `ROLLBACK TO SAVEPOINT` and the subsequent `RELEASE SAVEPOINT` must succeed before returning `false`. If rollback fails, its error propagates and release is skipped. If release fails after rollback, its error propagates. If releasing the savepoint after a successful update fails, the method attempts to undo the operation and throws the release failure. The caller owns the surrounding transaction and its earlier work while that transaction remains active.
- **Owned path (no active caller transaction):** the method uses no savepoint. A missing target or zero-row target update requires PDO to report the owned transaction active, acknowledge the rollback, and report an idle transaction state before the method returns `false`. A statement or commit error keeps precedence over best-effort rollback. On a native `pdo_mysql` connection, this owned commit and rollback use `AND NO CHAIN NO RELEASE` as described in §5.1. The `false` result still requires the acknowledged rollback and idle state above. A failed or unacknowledged rollback throws and never returns `false`.
- **Settlement failure without a prior error:** a failed control return or an unconfirmed owned rollback raises the existing `TransactionExecutionException`. A thrown driver failure propagates unchanged. The Host checks and resolves the surrounding transaction and connection state before reuse. RC.2 could return ordinary `false` after a failed owned rollback or a failed savepoint release. [DEC-034](docs/decisions/DEC-034-raw-ordering-settlement-failures.md) records this approved behavior change.
- A deadlock (`1213`), the MariaDB `1020` hazard (§7.3), or a lock-wait timeout with `innodb_rollback_on_timeout=ON` can end the **caller's whole transaction** on the server. If PDO throws, that exception propagates unchanged. If PDO reports the statement failure by return value, the method raises `OrderingExecutionException`. This method does not retry either failure.

#### `rowExistsInScope()`

A scope-aware existence check using a plain read. It excludes soft-deleted rows when configured. After validating the scope it returns `false` immediately for `$id <= 0`.

---

#### 5.4.1 Protected UNIQUE-safe Ordering B1

B1 is an opt-in contract. It applies to the three B1 methods on an active `PdoProtectedTransactionCheckout`. Existing raw and protected Ordering methods retain their contracts. The [B1 decision](docs/decisions/DEC-026-protected-unique-ordering-b1.md) assigns the generic ordering operations to the package and business authorization, insert payload, schema, and transaction completion to the Host.

**Eligible profile.** Use two distinct permanent, non-partitioned InnoDB tables named as `schema.table` in trusted configuration. Items have a single-column `PRIMARY KEY (id)` and exactly one additional full-column BTREE unique key. A global list uses `UNIQUE (pos)` and a fixed seeded positive `globalAnchorId`. A scoped list uses `UNIQUE (scope_id, pos)` and a positive, non-null scope ID that identifies its existing anchor row. The anchor has a single-column primary key and no other unique key. An optional single-column foreign key from the scope to that primary key must have matching INT signedness, share the schema, and use `RESTRICT` or `NO ACTION` for both operations. Other inbound and outbound foreign keys are outside B1. If the runtime account can see the scope-to-anchor key but cannot verify either referential action, B1 reports `SCHEMA_UNVERIFIED` before ordering writes. The deployment attestation does not substitute for these required metadata fields.

ID, scope, position, and anchor key columns must be `NOT NULL INT`. The allowed values are positive. Signed INT is capped at 2,147,483,647. Unsigned INT requires 64-bit PHP and is capped at 4,294,967,295. Payload columns and ordinary non-unique full-column BTREE indexes are allowed within these conditions. Exclusions include nullable scopes, soft deletes, invisible or generated columns, CHECK constraints, additional unique keys, triggers, automatic changes on UPDATE, temporary shadows, and scope transfers. The Host provisions an anchor at migration or scope creation and keeps its identity stable.

**Deployment receipt.** Pass a reviewed, immutable map from the deployment artifact into `schemaAttestation`. Supply `activeSchemaRevision` independently from the active deployment configuration. These are the fields for receipt version 1.

| Field | Required value |
| --- | --- |
| `formatVersion` | Integer `1` |
| `schemaRevision` | Non-empty identifier of the reviewed deployment, migrations and writer review, equal to `activeSchemaRevision` |
| `serverVersion` | Exact string returned by `SELECT VERSION()` on the reviewed server |
| `itemsTable`, `anchorTable` | Exact qualified identifiers from the trusted configuration |
| `itemsFingerprint`, `anchorFingerprint` | Lowercase SHA-256 of each `SHOW CREATE TABLE` definition. Keep its bytes, including line breaks, and remove only the table-option ` AUTO_INCREMENT=<digits>` immediately after `) ENGINE=InnoDB`. |
| `dependenciesReviewed` | Boolean `true` after reviewing dependent triggers and foreign keys with sufficient privileges |
| `writersReviewed` | Boolean `true` after verifying the shared anchor protocol, the trusted catalog, session settings and absence of temporary shadows |
| `anchorProvisioned` | Boolean `true` after verifying the anchor provisioning and lifecycle |

The package validates the active transaction and session, requires `unique_checks=1` and `foreign_key_checks=1`, reads definitions before and after acquiring metadata locks on both tables, compares structural fingerprints, and validates metadata visible to the runtime account. Use the reviewed runtime SQL mode, quoted SHOW CREATE output and natural PDO column names. Receiving a matching receipt is conditional on the Host routing to the reviewed deployment and rotating the revision at DDL, engine, dependency or writer changes. Runtime inspection cannot prove the absence of dependencies hidden by grants or detect every out-of-protocol writer. Generate the receipt from reviewed deployment metadata, outside the request path.

**Writer protocol and results.** Every writer locks the same anchor first in the transaction, including imports and repairs. Once the anchor is locked, the package reads and checks current positions `1..N` against `maxScopeRows` and `maxPosition`. The Host acquires anchors in a consistent order when doing multiple scopes and keeps each allocation and its registered INSERT on the same checkout. The anchor lock is held until Host completion.

| Operation | Contract |
| --- | --- |
| `getNextUniquePositionForAppend()` | Returns `N+1` for immediate use in the Host's registered INSERT. Requires room for the new row and one free staging position. Use one allocation for each inserted row. |
| `moveUniqueWithinScope()` | Returns `true` after a locally verified move or a verified no-op. Non-no-op moves park the target at `N+1`, shift up by incrementing in descending position order or down by decrementing in ascending order, then finalize and verify before releasing the savepoint. |
| `deleteUniqueWithinScope()` | Executes one registered DELETE on the reserved checkout and compacts higher positions in ascending order. Returns `true` after count, final ordering and savepoint release are confirmed. Deletion can reclaim capacity without a staging position. |
| Absent row | Move and delete return `false` for an eligible, dense scope with no matching row. Neither operation then performs DML. |

The registered DELETE has `maxRows: null` and the exact form below, using the configured quoted identifiers. The global form omits the `scope_id` predicate and binding. The package supplies the ID, scope, and locked position. The catalog rejects a missing command or incompatible binding list. Authorize and check lifecycle state in the Host transaction with a compatible lock order. Use B1 only if that authorization can remain valid through the registered DELETE. Domain rules requiring additional predicates, related deletes, or membership changes need a separate contract.

```sql
DELETE FROM `app`.`playlist_items` WHERE `id` = :id AND `scope_id` = :scope_id AND `pos` = :position
```

Invalid identifiers, bounds, or target positions raise the corresponding Ordering configuration or operation exception. `OrderingExecutionException::getMeta()['reason']` reports `SCHEMA_UNVERIFIED`, `INELIGIBLE_SCHEMA`, `ANCHOR_MISSING`, `SCOPE_NOT_DENSE`, `SCOPE_ROW_LIMIT`, `NO_STAGING_POSITION`, `MOVE_INVARIANT_FAILED` or `DELETE_INVARIANT_FAILED`. A positive move order beyond `N` is invalid when the target exists. A failed count or local verification cannot return a success result.

For confirmed local failures after mutation, the package undoes and releases the local savepoint only while it can verify continuity. A driver, cursor, savepoint, or continuity failure can fence the whole checkout. The original failure is propagated. Follow `settlement()` and discard on `DiscardRequired` without any further SQL. Preserve earlier Host writes only if continuity and local undo were confirmed. The Host controls commit and rollback, and the library does not retry. See the [Basic and Professional workflows](docs/guides/USAGE_GUIDE.md#protected-unique-safe-ordering-b1).

## 6. Exceptions reference

Every package-defined exception listed below is `final`, extends a `maatify/exceptions` base class, and implements `PhpPersistenceExceptionInterface`. The exceptions inherit `getMessage()`, `getCode()`, `getPrevious()`, and the `ApiAwareExceptionInterface` accessors (`getErrorCode()`, `getCategory()`, `getHttpStatus()`, `isSafe()`, `getMeta()`, `isRetryable()`) from `maatify/exceptions ^1.0`. All except `MatchedMutationExecutionException` inherit this constructor:

```php
__construct(
    string $message = '',
    int $code = 0,
    ?Throwable $previous = null,
    ?ErrorCodeInterface $errorCodeOverride = null,
    ?int $httpStatusOverride = null,
    ?bool $isSafeOverride = null,
    ?bool $isRetryableOverride = null,
    array $meta = [],
    ?ErrorPolicyInterface $policy = null,
    ?EscalationPolicyInterface $escalationPolicy = null,
)
```

`maatify/exceptions` defines the inherited constructor and accessor API. For the constructor of `MatchedMutationExecutionException`, see [§6.1](#61-transaction).

External `\PDOException` or callback/mapper `Throwable` generally propagates unchanged. Cleanup failures may be suppressed to preserve the primary failure, and an eligible owned deadlock can be consumed by successful replay. Catch `\Throwable` if you need to catch both package-defined and external errors; `instanceof PhpPersistenceExceptionInterface` identifies the exception family, not the origin of a throw: an external object of a package type, such as a `TransactionLifecycleException` thrown by a Host handler inside a call, is still an external failure and keeps its identity.

### 6.1 Transaction

| Exception | Base | Thrown when |
|---|---|---|
| `InvalidTransactionConfigurationException` | `SystemMaatifyException` | A transaction-runner constructor receives `$maxDeadlockRetries` outside `[0, 3]`, or a Safe Matched Mutation plan, identity, input, connection or ownership is ineligible; **Added in `1.2.0`:** the [bound matched identity attempt](#optional-bound-matched-identity-mutation) also uses it for a foreign PDO (in every context), an explicit `JoinHost` outside a root, an explicit `Owned` inside an authentic root callback, and a connection that is registered to another owner, claimed, leased or retired, all decided in memory before any driver call, and for a raw active Host transaction, which the admission reads detect before any transaction control or write; the bound root transaction uses it for its own known refusals, a collected PDO, an unavailable, busy or stopped lease, or a known ineligible admission after the admission reads (its `run(callable)` accepts no PDO or ownership argument); the owner's resource scope methods (S1-U4, **Added in `1.2.0`**) use it for a collected connection, a subordinate `scope()` or a `hostWork()` on a stopped or retired resource, a Basic `scope()` (its valid entry outside every scope and root of the owner) whose exclusive lease is unavailable because the connection is claimed, leased, retired or stopped, and a Basic scope admission that is a known ineligible connection after its admission reads (only the scope's own lease is then handed back); or the transaction attempt receives an ineligible PDO object or an idle session with server autocommit off (§5.2.4, added in 1.1.0). |
| `TransactionExecutionException` | `SystemMaatifyException` | A PDO transaction-control statement (`BEGIN`, `COMMIT`, `SAVEPOINT`, `RELEASE SAVEPOINT`, `ROLLBACK TO SAVEPOINT`, or the required raw Ordering `ROLLBACK`) returns `false` instead of throwing. It is also raised when the package cannot confirm the required owned rollback and idle PDO state, or when the shared helper observes that a caller-owned transaction is no longer active immediately after `SAVEPOINT`. The transaction attempt also raises it when it cannot confirm a session, savepoint, transaction state or control operation, when the preflight state changes, or when `runWithDecision()` receives a value that is not a `TransactionDecisionCommand` (§5.2.4, added in 1.1.0). The bound matched identity attempt (**Added in `1.2.0`**) also uses it when its normal engine result has no authentic handoff because its lease was lost or stale, and for a terminal end that is not the required disposition (idle for a Basic attempt, a confirmed active Host transaction for a child), only when no earlier first Throwable exists; the terminal record holds that same exact object. The bound root transaction (**Added in `1.2.0`**) uses it, with no new class, when its admission probe, a transaction control, the same-session or witness proof or its terminal handoff cannot be confirmed (a library-detected or driver-returned admission failure leaves as it, with the matched exception as its previous), when its authority was lost, and as the fallback when a callback swallowed a stop and no recorded stop cause is alive; an exact external first Throwable keeps precedence and escapes unchanged. The owner's resource scopes and `hostWork` (S1-U4, **Added in `1.2.0`**) use it, with no new class: for a same-session continuity proof of a scope handback or a `hostWork` boundary that cannot be confirmed (only a library-detected or driver-returned failure of a proof read is attached as its previous; a session or state mismatch and a gate lost during the proof have none; an external Throwable of a driver or Host call escapes unchanged); when a bound operation in a scope cannot read the scope's verified session, or fails the eligibility predicate under the already qualified frame; and as the fallback of a scope callback that returned after a stop when no recorded cause is alive. A Throwable that actually escapes a callback keeps precedence on that escaping path; the recorded first cause is what a swallowed stop names. |
| `TransactionLifecycleException` | `SystemMaatifyException` | **Added in `1.2.0`.** `PdoOneShotTransactionAttempt` refuses a repeated or reentrant call, an explicit serialization or an explicit restoration, before any I/O and without replacing the receipt. `PdoSafeMatchedMutationAttempt` created by `withLifecycleFailures()` or `withGuardedNonStrict()` refuses a repeated or reentrant call of either entry point the same way (the default instance keeps `LogicException`). `PdoMatchedMutationOwner` is reusable: it refuses only an object no factory issued and an explicit serialization or restoration. Its resource scope methods (S1-U4) use it in memory and before any driver access: `hostWork()` and `stopAfterCompositeFailure()` outside the authentic current scope or root callback of this owner, and while an operation, `hostWork`, cleanup or boundary proof is pending (for `hostWork()` this is checked before a stop, which is `InvalidTransactionConfigurationException`); `scope()` when it would nest inside another scope, when it is called in a phase of the owner that is not a working scope or root callback, and when a subordinate scope would overlap pending work of its root. A `scope()` outside every scope and root is the valid Basic entry, not a lifecycle misuse. `PdoBoundMatchedMutationAttempt` and `PdoBoundMatchedMutationTransaction` are one-shot and use it for a repeated or reentrant call, an object no owner issued, and an explicit serialization or restoration. A lifecycle misuse is neither a database failure nor a validation conflict. It is never used for a genuine external Throwable, which always escapes unchanged. Default code `MAATIFY_ERROR`, category `SYSTEM`, not safe to expose. |
| `ProtectedTransactionException` | `SystemMaatifyException` | The optional [Protected](#521-optional-protected-host-write-transaction) and [Verified](#522-optional-verified-apply-and-discard) paths reject a connection, lifecycle action, command registration, lookup, bindings or row bound, or cannot confirm a resource, session or control operation when the driver does not throw. Verified also rejects an invalid callback decision, an unavailable command grant and an unsafe PDO handoff. Propagated driver and callback throwables retain their identity under the precedence rules in §5.2.1 and §5.2.2. |
| `MatchedMutationExecutionException` | `SystemMaatifyException` | Safe matched mutation received a failed driver return, invalid row evidence, or an unconfirmed settlement. **Added in `1.2.0`:** the [guarded non-strict identity path](#guarded-non-strict-matched-identity-mutation) also rejects a nonzero/malformed diagnostic count or an unacknowledged diagnostic return at `Update`; an acknowledged UPDATE with a conclusive nonzero count can be refused even after confirmed undo. Legitimate counted diagnostics can fail. A count alone fabricates neither SQLSTATE nor driver code. A first genuine driver or Host Throwable keeps its identity and is never replaced by later cleanup; zero counted diagnostics proves neither lossless storage nor strict equivalence. Admission and one-shot failures are detailed in [§3.2](#32-transaction-capability--maatifyphppersistencetransaction). |

`MatchedMutationExecutionException` declares its own public constructor.

```php
public function __construct(
    string $message,
    MatchedMutationFailureStageEnum $failureStage,
    ?string $sqlState = null,
    ?int $driverCode = null,
)
```

The required `message` is a library explanation without SQL, bound values or driver text. `failureStage` identifies the first failed stage. `sqlState` and `driverCode` contain the captured SQLSTATE and numeric driver code when established. Each defaults to `null`. The last three arguments are exposed as readonly properties.

### 6.2 Pagination

| Exception | Base | Thrown when |
|---|---|---|
| `InvalidPaginationConfigurationException` | `SystemMaatifyException` | Invalid `PaginationConfig` or `StaticSortPlan` construction; an empty or malformed `SortWhitelist`; `SortWhitelist::quotedIdentifierFor()` called with a key outside the whitelist; ambiguous qualifier casing in dynamic sorting (§5.3.5); invalid Keyset limit policy or signing keyring (see §3.3). |
| `InvalidPaginationQueryException` | `SystemMaatifyException` | Invalid `PdoPaginationQueryDescriptor` construction (blank/`;`-containing/reserved-placeholder SQL, or an invalid parameter key/value); a whitelisted request key excluded from a static sort plan (§5.3.4); invalid or forbidden dynamic sort input (§5.3.5); an invalid Keyset registration, request or binding map, or an ineligible Keyset connection (see §5.3.2); an ineligible PDO object or observed state for the page read attempt (§5.3.6, added in 1.1.0). |
| `PaginationExecutionException` | `SystemMaatifyException` | Offset execution failure in the standard, static or dynamic path (§5.3); an invalid `PageResultDTO`, inconsistent dynamic result metadata, or attempted native restoration of a dynamic result (§3.3); an invalid Keyset result, a failed Keyset execution or unsupported paginator serialization or restoration (§3.3/§5.3.2); rejected B page results such as invalid counts, data rows, or mapper return values (§5.3.3); a page read attempt failure the library detects, such as an unconfirmed session, cursor release, transaction control or Host scope (§5.3.6, added in 1.1.0). |
| `PaginationLifecycleException` | `SystemMaatifyException` | **Added in `1.2.0`.** `PdoOneShotPageReadAttempt` refuses a repeated or reentrant call, an explicit serialization or an explicit restoration, before any I/O and without replacing the receipt (§5.3.6). A lifecycle misuse is neither a database failure nor an ineligible-query report. It is never used for a genuine external Throwable, which always escapes unchanged, including an external object of this same type. Default code `MAATIFY_ERROR`, category `SYSTEM`, not safe to expose. |
| `SnapshotPaginationException` | `SystemMaatifyException` | C1 rejects the delegated connection or operation state, cannot confirm resources or owned transaction control, or is given an invalid discard outcome. Driver and mapper throwables retain their identities. |
| `InvalidKeysetCursorException` | `ValidationMaatifyException` | A supplied Keyset cursor is malformed, out of range, unauthentic, uses an unavailable key, or does not match the authorized query context. |
| `HostSnapshotPaginationException` | `SystemMaatifyException` | B reports invalid registration or bindings, an ineligible connection, an unavailable checkout or attempt, a rejected retirement, blocked serialization or restoration, a registered command exceeding its row bound, or a driver return value or observation that prevents confirmation of resources, session, or transaction state. External driver or mapper throwables retain their identities under the failure rules in [§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction). |

### 6.3 Ordering

| Exception | Base | Thrown when |
|---|---|---|
| `InvalidOrderingConfigurationException` | `SystemMaatifyException` | Invalid `ScopedOrderingConfig` construction (bad table/column identifier, or `nullableScope` without a `scopeColumn`). |
| `InvalidOrderingOperationException` | `ValidationMaatifyException` | Invalid runtime arguments or an unmet precondition on a `ScopedOrderingManager` call: inconsistent scope usage, an invalid row id or target order in `moveWithinScope()`, an updated-at value/column mismatch, an out-of-range locking tail-read limit, or a locking next-position read requested without an active PDO transaction. |
| `OrderingExecutionException` | `SystemMaatifyException` | Preparing, executing, fetching, or closing an Ordering statement fails without throwing, the next-position aggregate query returns no row, an ordering value is not a representable integer, the next position exceeds `PHP_INT_MAX`, or the tail-read budget ends without a stable tail. Only the last case sets the exhaustion metadata described in §5.4. A fetch with SQLSTATE `00000` and no row is ordinary end of results for reads that allow no row. |

---

## 7. Concurrency, transaction, and isolation limits

### 7.1 Transaction ownership summary

| Situation | Package behavior |
|---|---|
| Transaction runner or Ordering operation that owns transaction control, with no active transaction | Begin, run the operation, commit. On failure, roll back (best effort) and rethrow the original `Throwable`. A `false` from `beginTransaction()`/`commit()` fails closed with `TransactionExecutionException`. On a native `PDO` or `Pdo\Mysql` connection with the `mysql` driver, the commit and rollback use `AND NO CHAIN NO RELEASE`. An acknowledged end neither chains a new transaction nor releases the session, whatever its `completion_type`. A failed or lost end confirms nothing about the session. A `PDO` subclass keeps its `commit()` and `rollBack()` overrides (§5.1). |
| Transaction runner or Ordering operation joins an active caller transaction | The caller retains final transaction control. A savepoint, when used, limits only the effects of this operation. |
| Verified checkout (C2, §5.2.2) | `runOwned()` starts one transaction on the eligible delegated PDO. Apply commits and Discard rolls back, and the payload is returned only after the confirmed end and an idle session. `beginHost()` with `runInHost()` works in a Host-directed transaction behind one operation savepoint, and the outer end remains the Host's decision. For an uncertain outcome follow the settlement. |
| Safe Matched Mutation (§5.2.3, identity entry point) | `Owned` on a confirmed eligible idle session with server autocommit: `true` after the accepted matched UPDATE and a confirmed commit, `false` after a successful empty locked read and a confirmed rollback. `JoinHost`: `true` stays pending for the outer end, `false` after a confirmed local undo and release. Only `runByIdentity()` selects the ownership at admission, and only when it is omitted (the integer `run()` keeps its own order). |
| Raw Ordering reports a missing target or zero-row target update | A caller-owned missing target requires no savepoint. Otherwise `false` requires the appropriate rollback, including release of a caller-local savepoint or idle PDO state after owned rollback. Failed settlement throws. See [§5.4](#54-scopedorderingmanager). |
| Callback/operation throws | The original `Throwable` is rethrown unchanged. A cleanup (rollback/savepoint-undo) failure never replaces it. |
| Deadlock (`40001`/`1213`) in a package-owned transaction | Replayed only under the exact conditions of §5.1, default off (`$maxDeadlockRetries = 0`). |
| Deadlock or any error in a caller-owned transaction | Never replayed by this package; it propagates to the caller, which decides. |
| Transaction attempt (added in 1.1.0, §5.2.4) | On a stable idle session with server autocommit it owns the transaction and ends it explicitly without chain or release after confirming its witness savepoint and the same session. On a stable active session it works behind an operation savepoint and never ends the Host transaction. An unconfirmed step stops without a blind end, and the receipt names the Host action. |
| Bound matched attempt and root, added in `1.2.0` ([bound section](#optional-bound-matched-identity-mutation)) | Basic Owned attempt: owns the matched transaction on an eligible idle session with server autocommit, no witness savepoint, and an explicit end; `true` after a confirmed commit, `false` after a confirmed no-match rollback. Root: owns its transaction using the shared witness. Child: an operation savepoint inside the root's transaction with a pending result, the outer end belonging to the root. A false or null root payload is not a rollback command; no retry and no blind cleanup. |
| Engine ends the transaction on the server (e.g. MariaDB `1020`, §7.3) | A thrown error propagates unchanged. Ordering reports a return-value failure as described in §5.4. The package never retries the caller's work and never changes a setting to work around it. |

Ordinary and Keyset pagination use the transaction context supplied by the Host ([§5.3](#53-pdopaginatorpaginate) and [§5.3.2](#532-optional-forward-only-keyset-pagination)). C1 manages the read transaction it starts on an eligible delegated connection and reports a terminal outcome to the Host ([§5.3.1](#531-optional-c1-snapshot-pagination)). The page read attempt owns one read-only transaction only on a stable idle session with server autocommit, reads a Host-managed state without control under its opt-in policy, and reports a receipt ([§5.3.6](#536-optional-page-read-attempt)). In B, the Host directs transaction control through explicit commands and keeps ownership throughout the checkout. The source serializes those commands with page attempts, and the Host decides remediation, handoff, or discard ([§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction)).

The protected write checkout executes explicit Host transaction commands and refuses further work after the transaction becomes unsafe (§5.2.1).

### 7.2 Savepoint ownership

Two kinds of savepoint exist. An **operation savepoint** is used only inside a Host-owned (caller-owned) transaction, or for a bound child under its package-owned root (the approved DEC-053 composition, no new savepoint kind), and only to limit one operation's own failure without ending that transaction; `PdoSavepointTransactionRunner`, the movement operations of both Ordering managers, Safe Matched Mutation's `JoinHost` path, the verified checkout's Host operation (`runInHost()`), the transaction attempt's Host path and the bound child use it. A **witness savepoint** is opened and released only by the generic transaction attempt and the bound root, each in its verified Owned lifecycle (the bound Basic attempt uses none), inside the transaction it owns, before the explicit end, to prove that the transaction it began is still the one it ends (§5.2.4; governed today for the generic attempt by [DEC-048](docs/decisions/DEC-048-one-shot-transaction-attempt.md) item 6, which carries forward item 3 of the superseded [DEC-041](docs/decisions/DEC-041-transaction-attempt.md), and for the bound root by [DEC-053](docs/decisions/DEC-053-bound-matched-root-child-transaction.md)); it is not a local undo. All of these use the same `@internal` helper, `SavepointScope`, owned by the Transaction capability per [DEC-011](docs/decisions/DEC-011-responsibility-placement-and-savepoint-helper.md). The protected checkout suppresses further savepoint SQL after a driver failure fences execution (§5.2.1). Savepoint names follow `maatify_persistence_sp_<32 lowercase hex characters>` (a 128-bit random suffix), chosen so that this package and `maatify/persistence` can coexist on the same connection without colliding ([DEC-005](docs/decisions/DEC-005-coexistence-with-legacy-package.md) item 4). An operation savepoint limits one operation's mutation window within a transaction the server still considers active (§7.3); the witness attests the continuity of the transaction the attempt owns and is not a local undo.

### 7.3 MariaDB `innodb_snapshot_isolation` hazard

This is a documented engine hazard. [DEC-009](docs/decisions/DEC-009-proposed-version-matrix-and-mariadb-snapshot-isolation.md) activates the opt-in protected checkout. [DEC-013](docs/decisions/DEC-013-test-only-database-version-boundary.md) specifies test versions. Neither record advertises unconditional support.

The raw Ordering entry points have the following verified behavior on real MariaDB cells (`ScopedOrderingManagerMariaDbSnapshotIsolationHazardTest`, `ScopedOrderingManagerStaleSnapshotTest`, and `ScopedOrderingManagerMoveStaleSnapshotTest`):

- With `innodb_snapshot_isolation=ON` (the MariaDB 11.8+ default), a locking read inside `getNextPositionForUpdate()` or the scope lock inside `moveWithinScope()`, taken after an older `REPEATABLE READ` snapshot and touching a row changed since that snapshot, fails with driver code `1020`. In the tested exception mode, the driver's `PDOException` propagates unchanged. A failure reported by return value follows the error-mode policy in §5.4. No savepoint is attempted, no retry happens, and no setting is overridden.
- In the covered scenarios the server rolled back the caller’s whole transaction, including an earlier write, while `PDO::inTransaction()` could still report `true`. Continuing to use the connection as if the transaction were alive risks later statements running under an unintended implicit/autocommit transaction.
- With the setting `OFF` (several ratified test cells default to `OFF`; see [docs/architecture/CI_AND_INTEGRATION.md](docs/architecture/CI_AND_INTEGRATION.md) §3), the ordinary "locking read sees the latest committed state" guarantee holds, matching MySQL 8.0/8.4 behavior.
- Ordering leaves `innodb_snapshot_isolation`, the isolation level, and connection attributes under Host control, including when it propagates error `1020`. Separately, when the Host explicitly calls B’s `beginRepeatableRead()`, B sets `REPEATABLE READ` for the next transaction on the delegated connection as described in [§5.3.3](#533-optional-b-pagination-in-a-host-owned-transaction). This transaction-scoped setting leaves the session defaults and `innodb_snapshot_isolation` unchanged.

The connection owner must account for the observed difference between the server’s transaction state and PDO’s report. The protected write checkout (§5.2.1) fences further work after loss of transaction authority, preserves the original failure, and leaves reconciliation to the Host. `ProtectedScopedOrderingManagerIntegrationTest` exercises a real MariaDB `1020` before a savepoint and during an update after a savepoint.

### 7.4 Deadlock replay bounds

Deadlock replay (§5.1) is **opt-in** (`$maxDeadlockRetries` defaults to `0`), bounded to at most 3 retries after the initial attempt, applies **only** to a package-owned transaction (never a caller-owned one), and only for the specific SQLSTATE `40001` / driver code `1213` signature confirmed to have actually ended the runner-owned transaction. It is not a generic "retry on any database error" mechanism.

---

## 8. Database engine support

Per [docs/architecture/DATABASE_SUPPORT_AND_TEST_POLICY.md](docs/architecture/DATABASE_SUPPORT_AND_TEST_POLICY.md) §1, **"version tested" and "range verified" are different claims.** This document, like the README, makes only the narrower claim that is actually proven today.

- **No supported version range is declared for MySQL or MariaDB.** Both remain design targets ([DEC-008](docs/decisions/DEC-008-database-engine-targets-and-verification-policy.md)).
- The Transaction, Pagination, and Ordering capabilities **themselves** (not just infrastructure-level checks) have passing real-database Integration evidence, including genuine deadlocks, a deterministic concurrent-writer snapshot test (§5.3/B-08a), and real stale-snapshot concurrency, on the following **named, individually tested** versions ([DEC-013](docs/decisions/DEC-013-test-only-database-version-boundary.md)):

  | Engine | Versions tested |
  |---|---|
  | MySQL | `8.0.16`, `8.4.13`, `9.7.4` |
  | MariaDB | `10.11.19`, `11.4.13`, `11.8.9`, `12.3.3` |

- `mysql-26.10.0` (the MySQL Innovation release) is **exploratory only**: it runs only on manual CI dispatch, is never required, and is excluded from every claim above.
- "Version tested" here means exactly that: these named versions pass the capability's own Integration suite. It is **not** a "range verified" claim under DEC-008's endpoint rule, and it does not imply that an untested intermediate or later version behaves identically — in particular, do not infer MariaDB behavior for a version not listed above, since the `innodb_snapshot_isolation` default itself differs between the listed MariaDB versions (§7.3).
- The package implements no retry, session setting change, or recovery for MariaDB `1020`; see §7.3.

---

## 9. Verification evidence

For the guarded non-strict identity addition (D1), added in `1.2.0`, and its lifecycle refusals (U2), the [verification inventory](docs/architecture/GUARDED_NON_STRICT_MATCHED_MUTATION_VERIFICATION.md) maps the existing D1 and U2 evidence (continuing public contracts, negative controls, lifecycle refusals and example lifecycle evidence) without duplicating it here.

This section exists so that every behavioral claim above can be checked directly rather than taken on faith. It is not a duplicate of [docs/architecture/BEHAVIOR_CONTRACT.md](docs/architecture/BEHAVIOR_CONTRACT.md); it names the currently-passing tests this reference's claims were checked against while writing it.

| Capability | Reflection/regression evidence (public API shape) | Representative behavior evidence |
|---|---|---|
| Transaction | `tests/Regression/TransactionPublicApiRegressionTest.php`, `tests/Regression/Exception/*ContractTest.php` | `tests/Unit/Transaction/Repository/{PdoTransactionRunnerTest,PdoSavepointTransactionRunnerTest,PdoSavepointTransactionRunnerRetryTest,OwnedTransactionExecutorTest,OwnedTransactionSubclassEndTest,DeadlockRetryFailClosedTest,SavepointScopeTest}.php`; `tests/Integration/Transaction/{PdoTransactionRunnerIntegrationTest,PdoSavepointTransactionRunnerIntegrationTest,DeadlockRetryIntegrationTest,OwnedTransactionCompletionTypeIntegrationTest,TransactionOutcomeIntegrationTest}.php` (genuine deadlocks via a real partner process; owned end under each session `completion_type`; lost or unacknowledged explicit end) |
| Pagination | `tests/Regression/Pagination/{PaginationPublicApiRegressionTest,PaginationSqlContractRegressionTest}.php` | `tests/Unit/Pagination/*.php`; `tests/Integration/Pagination/{PdoPaginatorQuerySemanticsTest,PdoPaginatorFailureContractTest,PdoPaginatorSnapshotConsistencyTest,PdoPaginatorTransactionTest}.php` (caller-controlled pagination); `tests/Integration/Pagination/{PdoSnapshotPaginatorTest,PdoSnapshotPaginatorFailureTest}.php` (C1 snapshot, session continuity, and Host disposition) |
| Optional Keyset | `harness/keyset-api.php` and the installed Composer example via `composer test:consumer` | `tests/Unit/Pagination/{KeysetContractTest,PdoKeysetPaginatorTest}.php` (registration, JSON, SQL/wire golden, diagnostics and failure); `tests/Integration/Pagination/PdoKeysetPaginatorIntegrationTest.php` (PDO, native/emulated, Host transaction, scope, and bounds) |
| Optional B | `harness/host-snapshot-api.php` from Consumer Verification | `tests/Integration/Pagination/PdoHostSnapshot*Test.php` (source, isolation, commands, settlement, handoff and discard) |
| Optional static composite Offset | `tests/Unit/Pagination/StaticSortPaginationTest.php` (Reflection, SQL/DTO golden, validation and failure) | `tests/Integration/Pagination/StaticSortPaginationIntegrationTest.php` (Product-like window parity, I18n-like Unicode grid, Host transaction and cursor); the installed example via `composer test:consumer` |
| Long text sort keys (`max_sort_length`) | — | `tests/Integration/Pagination/LongTextSortPaginationIntegrationTest.php` (truncated order with a numeric tie, statement-level setting on MySQL and MariaDB) |
| Optional protected write checkout | `tests/Regression/SettlementJsonContractTest.php`, `tests/Regression/Ordering/OrderingPublicApiRegressionTest.php`, `harness/protected-transaction-api.php` from Consumer Verification | `tests/Integration/Transaction/{PdoProtectedTransactionCheckoutTest,ProtectedTransactionDeadlockIntegrationTest}.php` (an unqualified or unstarted checkout sends no SQL, the Host chooses the end and receives the same connection, writes stay uncommitted until the explicit commit, a statement or lock failure keeps the original driver error and fences further commands without replay, a lost connection, no clone, serialization or driver-bridge access, and a genuine deadlock victim) |
| Optional verified checkout (C2) | `tests/Regression/VerifiedTransactionPublicApiTest.php`, `tests/Regression/SettlementJsonContractTest.php`, `harness/verified-apply-discard/` and the installed example via `composer test:consumer` | `tests/Unit/Transaction/Repository/VerifiedTransactionDriverFailureTest.php`; `tests/Integration/Transaction/{VerifiedTransactionIntegrationTest,VerifiedTransactionDeadlockIntegrationTest}.php` (observed effects and snapshot history, a callback failure keeps its identity and its undo, a driver or cleanup fault never replaces the escaping error, the end acknowledgement is independent of the handoff, claims shared across both checkouts, retirement, an unbuffered overflow, a MariaDB snapshot loss fenced against a MySQL control, and a genuine deadlock) |
| Optional safe matched mutation (single positive integer key) | `tests/Regression/SafeMatchedMutationPublicApiTest.php`, `harness/safe-matched-mutation-api.php` and `harness/safe-matched-mutation-contention.php` from Consumer Verification | `tests/Unit/Transaction/Repository/{MatchedMutationExecutionTest,PdoSafeMatchedMutationAttemptAdmissionTest,PdoSafeMatchedMutationAttemptLifecycleTest}.php` (the lifecycle profiles added in `1.2.0`, including actual `1.0.0`/`1.1.0` serialized payloads); `tests/Integration/Transaction/{PdoSafeMatchedMutationIntegrationTest,SafeMatchedMutationAdmissionIntegrationTest,SafeMatchedMutationDeadlockIntegrationTest}.php` (an arrival between absence and settlement is never a false match, the locking read excludes a writer, changed and unchanged rows across driver counts, a real lock wait, Owned and JoinHost admission, an ineligible session never starts, duplicate-key diagnostics, a warning handler that throws, two matching rows refused, a failed commit, and an older snapshot that cannot yield a false success) |
| Protected scoped Ordering (traditional) | `tests/Regression/Ordering/OrderingPublicApiRegressionTest.php`, `harness/protected-transaction-api.php` from Consumer Verification | `tests/Integration/Ordering/ProtectedScopedOrderingManagerIntegrationTest.php` (a guarded move fenced against the snapshot hazard, an invalid timestamp leaves the active checkout untouched, a release failure after a successful undo suppresses a false result, a driver error after the savepoint fences cleanup, and tail-read exhaustion leaves the Host in control) and the runnable example `examples/ordering_protected_usage.php` through `composer examples:smoke` |
| Optional protected UNIQUE-safe Ordering (B1) | `tests/Regression/Ordering/OrderingPublicApiRegressionTest.php`, `harness/unique-ordering/` | `tests/Unit/Ordering/{UniqueOrderingConfigTest,UniqueOrderingSqlFailureTest}.php`; `tests/Integration/Ordering/{ProtectedUniqueOrderingTest,B1CheckoutLifecycle,UniqueOrderingContender}.php` (the dense lifecycle, staging and capacity limits with the Host rollback, receipt and fingerprint checks before any write, a locked anchor that serializes cooperating writers, current-state or fenced reads on MariaDB, a registered DELETE that rejects arbitrary predicates, a driver failure at each DML phase, a confirmed local undo, an unconfirmed cursor close that keeps the first Throwable, and a real anchor deadlock) and the runnable example `examples/ordering_unique_usage.php` for the Global and the Scoped list through `composer examples:smoke` |
| Runnable examples | `scripts/examples-smoke.php` (every standalone example, on the two named engine cells in CI), `tests/Regression/Examples/*.php` (the failure handling of the matched identity, transaction attempt and page read examples; for the shared disposal helpers, behavioral controls of the failure precedence with and without a first failure and of the receipt-based decision, and only a structural check that no handoff in an example or Usage Guide snippet is left bare) | `composer test:consumer` runs the installed copies of the examples and, for the Host Snapshot B example that needs application objects, `harness/host-snapshot-example.php` executes its function against a real database and asserts the exact rethrown mapper Throwable, the refusal of the discarded source and the idle retirement of the source |
| Optional transaction attempt | `tests/Regression/TransactionAttemptPublicApiRegressionTest.php`, `tests/Regression/SettlementJsonContractTest.php`, `tests/Regression/Examples/TransactionAttemptExampleRecoveryTest.php`, `harness/transaction-attempt-api.php` from Consumer Verification | `tests/Unit/Transaction/PdoTransactionAttemptTest.php`; `tests/Integration/Transaction/{PdoTransactionAttemptIntegrationTest,PdoTransactionAttemptDeadlockTest}.php` (owned commit with every payload, `completion_type` 0/1/2 for apply, discard and the callback-failure rollback, apply and discard, a deterministic two-session check-then-insert idempotency race with exact duplicate-key throwable identity, a non-command decision on both paths, all four native/emulated by buffered/unbuffered driver modes with prepared work on both paths, an open unbuffered cursor left by the callback (a Host contract violation) that is never settled as success, Host savepoint apply and local undo keeping earlier Host writes, autocommit-off refusal, `PDO::connect()` admission and native ineligible attributes refused before SQL, an owned transaction ended or replaced by the callback, a Host transaction ended in the callback, a Host-path command ledger with a negative control, lost owned and Host control replies with exact relay phases including an unforwarded owned `ROLLBACK`, a callback failure followed by an acknowledged owned `ROLLBACK` and a lost post-check, a callback failure followed by an acknowledged local undo and a failed `RELEASE` on the same active Host session, a normal apply whose `RELEASE` fails on that session without a blind undo, unacknowledged `BEGIN`/`SAVEPOINT` on a retained server session, genuine deadlocks inside the callback and a stale preflight state, trace frames for both entry points, lifecycle and a destroyed Fiber) **Replacement `PdoOneShotTransactionAttempt`, added in `1.2.0` (candidate evidence, not part of the published `1.1.0` evidence):** `tests/Regression/OneShotTransactionAttemptPublicApiRegressionTest.php` (the same public surface under the distinct FQCN, and `@deprecated` on the legacy class only), `tests/Unit/Transaction/PdoOneShotTransactionAttemptTest.php` (the `TransactionLifecycleException` contract and its type matrix against the legacy `LogicException`, repeated refusal of both entries before any driver call and with an unchanged receipt, serialization and crafted or constructor-less restoration, a repeated explicit constructor call, shared-engine wiring and bounded checks of listed native-exception constructions and direct imports) and `tests/Integration/Transaction/PdoOneShotTransactionAttemptIntegrationTest.php` (real Owned and Host savepoint behavior, payload and decision semantics, original Throwable and driver-error identity, and reentry from a running callback with a repeat and serialization, observing that the work ran once, the exception types and an unchanged receipt). The legacy suites above are preserved unchanged and cover the deprecated class; they are not duplicated scenario by scenario for the replacement. |
| Optional matched mutation by identity | `tests/Regression/SafeMatchedIdentityPublicApiTest.php`, `tests/Regression/Examples/MatchedIdentityExampleFailureHandlingTest.php` (the example keeps the first Throwable and sends no blind cleanup), `tests/Regression/SafeMatchedMutationPublicApiTest.php` (the published path is unchanged), `harness/safe-matched-identity-api.php` from Consumer Verification | `tests/Unit/Transaction/{ValueObject/MatchedMutationIdentityDomainTest,Criteria/SafeMatchedIdentityMutationPlanTest,Repository/MatchedMutationIdentityExecutionTest,Repository/MatchedMutationIdentityFailureTest,Repository/MatchedMutationIdentitySecrecyTest,Repository/PdoSafeMatchedMutationAttemptIdentityTest}.php` (canonical integers and exact range comparison, plan and identity shape, predicate and lossless bindings, row proof and the limits of what a fetch can show, automatic and explicit admission stability, the published admission order, the shared failure evidence in both modes, and the absence of identity values from library trace arguments); `tests/Integration/Transaction/{PdoSafeMatchedIdentityMutationIntegrationTest,SafeMatchedIdentityDeadlockIntegrationTest}.php` and the `identity-arrival` stage of `tests/Integration/Support/SnapshotEndResponseProxy.php` (a competing insert inside the absence window, a real deadlock victim, a real warning-handler reentry, sticky retirement after a transport loss, the four driver modes with the three error modes, exact BIGINT and unsigned boundary neighbours, case-sensitive and case-insensitive text, numeric-looking text, NUL and non-text binary bytes, mixed composites and the Eligibility-shaped four-column binary key, all four native/emulated by buffered/unbuffered modes with both FOUND_ROWS settings and every ownership path, unchanged session settings, a domain contradiction that the locked read can show refused before any UPDATE and the `ATTR_STRINGIFY_FETCHES` boundary of that proof pinned, two matching rows refused, absence under READ COMMITTED and REPEATABLE READ, real lock-wait windows with delete, update and replace, a real lock-wait timeout, `completion_type` 0/1/2 on a successful Owned end and on a real Owned constraint failure, the engine's SQLSTATE and code, an unbuffered cursor negative control) |
| Optional bound matched identity mutation, added in `1.2.0` | `harness/bound-matched-identity-api.php` from Consumer Verification (installed public surface, lifecycle refusals, Owned-only refusals, `failureOf` shape, positive and negative verified duplicate) | `tests/Unit/Transaction/Repository/PdoBoundMatchedMutationAuthorityTest.php` (exact public shape, in-memory refusals against a PDO whose every driver access fails, registry isolation from the legacy claim trio, sticky retirement, weak lifetime, clone and serialization, and the handoff-only failure evidence); `tests/Unit/Transaction/Repository/{PdoBoundMatchedMutationFailureEvidenceTest,MatchedMutationFailureEvidenceTest,MatchedMutationFailureProofContinuityTest}.php` (the public `failureOf` rules with no I/O and an actually collected PDO, every site and source against the scripted driver, the E1 matrix, authority continuity around the mode read and proof capture, emitting-handle selection and what a false fetch proves); `tests/Regression/Examples/BoundMatchedIdentityExampleLifecycleTest.php` (the example's cleanup follows only its own receipt); `tests/Integration/Transaction/PdoBoundMatchedMutationFailureEvidenceIntegrationTest.php` (a real duplicate across both PDO classes, prepare modes and error modes, non-duplicate failures, handler traps and library refusals); `tests/Integration/Transaction/PdoBoundMatchedMutationIntegrationTest.php` (changed, no-op and missing in the strict and guarded profiles across driver modes, acknowledged failure, active Host transaction and `JoinHost` refusal, reentry from an error handler, a lost connection); `tests/Unit/Transaction/Repository/PdoBoundMatchedMutationTransactionAuthorityTest.php` (exact root shape, in-memory refusals, the child-lease relation of the claim registry and the gate of the holder against a PDO whose every driver access fails); `tests/Integration/Transaction/PdoBoundMatchedMutationTransactionIntegrationTest.php` (a real root with sequential children across both PDO classes, prepare and error modes and both profiles, persisted state read from another connection, rollback with the exact first Throwable, a handled child failure with E1, ownership rules, repeat and reentry, a raw active transaction and a legacy claim, a lost transaction and a real server-side KILL); `examples/bound_matched_transaction_usage.php` and `harness/bound-matched-transaction-api.php` (the installed root and child surface, positive and negative). Root proof, simulated (a scripted driver seam, constructorless PDO and the real registry, no real server): `tests/Unit/Transaction/Repository/RootAdmissionAdapterTest.php` (the admission adapter), `TransactionAttemptConnectionDiagnosticsTest.php` (the holder's diagnostics and gate), `TransactionRootDiagnosticPrecedenceTest.php` (first Throwable and cleanup precedence, a simulated Fiber order), `TransactionRootDispatchAndEndProofTest.php` (START refused before dispatch versus dispatched but unacknowledged; no blind end, unacknowledged and acknowledged ends with a failed confirmation, malformed session proof, the closed-gate and zero-I/O ledgers; simulated driver outcomes, not a native lost COMMIT) and `RootFixtureCleanupTest.php`, `RootFixtureTeardownTest.php`, `RootHarnessCleanupTest.php` and `RootHarnessScriptExitTest.php` (the fixture cleanup, teardown and harness exit paths); `tests/Regression/Examples/BoundMatchedTransactionExampleLifecycleTest.php` (the example's cleanup follows only its own receipt). Root proof, native (a real server, the second connection as observer): the integration cases of `PdoBoundMatchedMutationTransactionIntegrationTest.php` for the exact live cause or the distinct fallback of a swallowed stop and the weak lifetime of the historical reads, a destroyed suspended root and an unfinished child, the representative unbuffered and error-mode combinations, and a real `KILL`. A real lost COMMIT reply is not reproduced natively. Integer lookup (STOP-2, DEC-055): `tests/Unit/Transaction/Repository/PdoBoundMatchedIntegerLookupTest.php` (in-memory refusals; a repeat call on either entry point *after* the first invocation already settled — not in-flight reentry — keeps the first receipt and evidence unchanged and is itself refused with `TransactionLifecycleException`; the canonical-integer and BIGINT-envelope admission rules; the computed outside-declared-range window and its read-only refusal of any returned row); `tests/Integration/Transaction/PdoBoundMatchedIntegerLookupIntegrationTest.php` (a real in-range and outside-range locked read across both PDO classes, prepare and error modes and both profiles, the ordinary absence receipt, and the returned-row refusal with `MatchedMutationExecutionException` at `Read`/`TargetReadValidation`); `tests/Unit/Transaction/Repository/PdoBoundMatchedMutationAuthorityTest.php` and `PdoBoundMatchedMutationFailureEvidenceTest.php` (extended to the exact `runByIntegerLookup()` public shape); `tests/Integration/Transaction/PdoBoundMatchedMutationIntegrationTest.php` (extended with the actual in-flight reentry matrix on a real server: a genuine duplicate-key `UPDATE` raises a native PHP warning during the running operation's own driver call, caught by an installed `PDO::ERRMODE_WARNING` error handler that reenters in three directions — identity reentered by identity, identity reentered by lookup, and lookup reentered by identity; the running attempt's own reentry is refused with `TransactionLifecycleException` before touching its terminal record, while a fresh second attempt invoked in the same window is refused as busy with `InvalidTransactionConfigurationException` and settles its own `NoAccess` receipt, since both entry points share one invocation). Binding, empty-read, end and handoff fault boundaries are recorded by scripted-fault tests in `tests/Unit/Transaction/Repository/PdoBoundMatchedIntegerLookupTest.php` (a fresh invocation invalidating an earlier candidate but not a repeat, refusal while an operation is pending, a lost frame qualification, and admission precedence against a busy connection); the scope/root controls around this attempt are recorded natively in `tests/Integration/Transaction/PdoBoundMatchedIntegerLookupIntegrationTest.php` (a Basic scope owning and settling the outside absence by its own end, and a root child and a subordinate scope each leaving the Host transaction active). Supplemental evidence: 1008 raw rows (504 per engine, a 24×21 matrix) were captured on PHP 8.4.28 i686 for this focused public API surface only, not a whole-suite or wire-protocol claim, and not a full Cartesian matrix (accepted in the [Lead comment on PR #144](https://github.com/Maatify-ltd/php-persistence/pull/144#issuecomment-7570585586)). |
| Optional resource scopes and composite stop, added in `1.2.0` | `harness/composite-resource-scope-api.php` from Consumer Verification (installed signatures of `scope`, `hostWork` and `stopAfterCompositeFailure`, refusals outside a scope, Basic success under a trusted named lock, one qualified cleanup then a sticky stop (consumed only with the tracked first, same receipt, verified duplicate (E1), confirmed rollback and idle end and one completed affirmative release; otherwise the exact Throwable is rethrown), a Professional scope joining its root, a `hostWork` failure with zero cleanup); `tests/Unit/Transaction/Repository/PdoBoundMatchedMutationAuthorityTest.php` (exact owner surface) | Simulated (constructor-less PDO, real registry, no server): `tests/Unit/Transaction/Repository/PdoMatchedMutationCompositeAuthorityTest.php` (in-memory refusals, the Basic and root frame relations including the proof phase and the subordinate handback, one-use exact cleanup candidate bound to its operation lease and frame and invalidated by later work or any fresh invocation, a frame close that never erases a pending `hostWork`, cleanup or proof, CleanupOnly gates, weak lifetime of frames and Throwables, legacy claim isolation, with a counted control that a real invocation is seen); `tests/Unit/Transaction/Repository/PdoMatchedMutationCompositeLifecycleTest.php` (scripted driver through the real owner methods: the exact boundary-proof ledger with reentry refused during the proof, gate loss at and after the last proof read, library-detected versus external proof failures, a Fiber destroyed during the proof, a subordinate scope kept current until its handback, unfinished `hostWork`, cleanup or operation fenced with no driver call and no late restoration (the earlier operation and candidate there are seeded through the registry, not a real native child dispatch), candidate invalidation by a fresh refused invocation but not by issuance, a repeat or another owner, the first cause of a retired operation preserved, an operation on a session other than the scope's verified one refused before any transaction control; and, for Lead R2: the same snapshot with contradicted expected activity through the actual engine for Basic and root frames with a standalone `NoAccess` control, a failed eligibility predicate under a qualified frame stopping it with the next `hostWork` and cleanup refused, a fresh invocation while an earlier operation is pending ending that operation's eligibility at its actual terminal handoff, trusted acquisition and release failures (non-affirmative, unacknowledged, thrown, failed cursor close) through the actual `hostWork` and a qualified cleanup with a scripted emitting statement, `DiscardRequired`, next-scope and current-frame zero-cleanup controls, interrupted Basic admission (through the owner's private lifecycle as an internal test seam) and interrupted subordinate handback proof, and the no-live-cause fallback on an actual exiting scope; and, for Lead R3: a `hostWork` proof that failed by a false read, a detected mismatch or an external Throwable reported from the still-current scope with zero cleanup and its exact first rethrown, also through an actual subordinate scope, with an abandoned-proof control that stays pending; and a distinct trusted read-only decision before any matched operation under the held resource, normal with its cursor released, and failing at its fetch or cursor close as the exact primary with zero cleanup and no later driver call or root end; and, for Lead R8 (seeded frames, actual owner, registry and attempt methods, a test Throwable whose destruction runs Host code): an unqualified report with and without a cleanup that records its primary and stop while the held candidate's destruction would throw, a hostWork entry during which no destruction can start participating work, a fresh invocation whose throwing release is its exact first with its `NoAccess` terminal record, a retained secondary released at an actual subordinate scope's end without replacing the escaping primary, and a normal handback that releases a held candidate only after the handback, with a release that throws first escaping itself; for Lead R10: a fresh attempt during a pending hostWork callback or proof is refused before any lease without releasing anything, the phase completing with its own result and a later idle invocation releasing the held reference, an invocation whose frame was closed during its release refused without binding elsewhere (control: already refused by the parent gate on the previous head), and Fibers abandoned inside a scope release after its handback and inside a hostWork proof (control) letting go of the rest and the withheld result under control; for Lead R11, a Fiber abandoned inside a fenced scope's failure release still letting go of the rest and of the withheld payload, the stop staying; and, for Lead R9: participating access refused in memory during a fresh attempt's release with the operation bound to its own starting invocation (1 of 2), a late cleanup and a late `hostWork` result of an ended frame let go of under control without replacing the escaping cause); `tests/Unit/Transaction/Repository/CompositeHarnessCleanupTest.php` and `tests/Regression/Examples/CompositeResourceScopeExampleTeardownTest.php` (the shipped never-throw fixture cleanup, strict session registration and the real harness and example teardown tails in a subprocess, with their exit status and the example's success line only after the verified drop); `tests/Regression/Examples/CompositeResourceScopeExampleClassificationTest.php` and the harness cases of `CompositeHarnessCleanupTest.php` (the actual trusted lock call, qualified release closure and catch block of the example and harness executed under focused doubles: only the exact tracked first with its same receipt, verified duplicate (E1), confirmed rollback and idle end, stopped owner, affirmative acquisition and exactly one completed affirmative release is consumed; every other case rethrows the exact escaping Throwable). Native (a real server, a second connection as observer): `tests/Integration/Transaction/PdoMatchedMutationCompositeScopeIntegrationTest.php` (Basic scopes across both PDO classes, prepare, error and buffering modes and both profiles; a root with a joined scope; one qualified cleanup in each error mode and inside a root with `Unknown` outcome and `StopAndReconcileConnection`; seven unqualified reports with zero cleanup; a `hostWork` failure with zero release; CleanupOnly refusals and a secondary cleanup failure; a committed Basic write after a failed release; a swallowed stop inside a root scope; a raw active transaction; an abandoned Fiber; a `Questions` ledger with a control of the boundary proof; raw session drift that retires the next operation, a raw alias that opens a transaction in a Basic scope or ends the root transaction under its scope, detected at the next operation's admission and stopping the scope with zero callback and no further statement, a `hostWork` that changes a setting or opens a transaction, a `hostWork` suspended when its scope returns, a non-affirmative acquisition with zero cleanup, for Lead R11, a root abandoned while it lets go of its withheld payload after a release that threw a known Throwable first (settlement() and failureOf($known) read directly as null during the release, the payload release and the suspension, then one Committed receipt mapping that Throwable), and a stopped root (actual composite stop with a known primary; the engine sends neither COMMIT nor ROLLBACK, so the outcome is Unknown, live during the release and the suspension and on the receipt, with host action StopAndReconcileConnection and the write unsettled, unseen by another connection when measured) whose failure cleanup lets go of the rest and of the payload before its one receipt both when it continues (control) and when its first suspension is in that cleanup and it is abandoned; the R9 root witness now reads failureOf($known) directly during the release; for Lead R10, a root that withholds its receipt while it lets go of a withheld object payload after a release that threw first, and a root Fiber abandoned inside its frame release after a confirmed COMMIT that still lets go of the rest and the payload before publishing one Committed receipt with no invented first (seeded held references and payloads, actual commit); a root whose frame release (a seeded held reference) runs after its confirmed COMMIT with the receipt withheld and the outcome `Committed` during it, then one receipt that maps the exact first when that release threw, the commit standing; a Basic scope and a root whose frame-held primary's destruction throws while the Host's translation escapes (the translation escapes unchanged, the stop stays), a consumer-shaped no-match operation with a normal release, a trusted pre-operation read with a missing result, its cursor released, a normal release and handback and no matched attempt, a `hostWork` proof failure (a changed setting or an open transaction) reported from the scope with zero cleanup, no lifecycle refusal and no later statement, and the E1 and unchanged historical receipt of the qualified Basic and root child failures); `examples/composite_resource_scope_usage.php` (the expected failure consumed only with its exact tracked first, same receipt, verified duplicate (E1), confirmed rollback and idle end, stopped owner, affirmative acquisition and one completed affirmative release; the fixture is dropped only after a proven Host session end, and the success line follows that teardown). |
| Optional page read attempt | `tests/Regression/Pagination/PageReadPublicApiRegressionTest.php`, `harness/page-read-api.php` from Consumer Verification | `tests/Unit/Pagination/{PdoPageReadAttemptTest,PdoOneShotPageReadAttemptTest}.php` (the second is split into structural assertions of exact public shape, hierarchy and marker, and runtime scenarios without a database: repeat before driver I/O with the original receipt, serialization and crafted or constructor-less restoration refused for both facades, private clone, repeated constructor call and policy immutability); `tests/Integration/Pagination/{PdoPageReadAttemptIntegrationTest,PdoPageReadAttemptStaleStateTest,PdoOneShotPageReadAttemptIntegrationTest}.php` (the third runs representative Owned and Host-managed scenarios, mapped payload, order, metadata and receipt parity, mapper failure with a same-type external Throwable, reentry and repeat through both facades with library frames shown live at creation and carrying no driver, and a constructor-less object read idle (policy never read) and refused with the engine `Error` on an active or autocommit-off session, against a real server; the others keep their scenarios and assertions, and the legacy integration file only retargets its reflection seams to the engine: relay barrier for one snapshot under RR and RC defaults and a soft delete, Product-like soft-delete parity, Host scopes, Host mapper failure on a live session with a command ledger and negative control, Host connection kill and lost post-read confirmation, an ended Host scope, `PDO::connect()` admission and native ineligible attributes refused before SQL, lost control replies with exact relay phases, unacknowledged `SET`/`START` on a retained server session, real interrupted reads, engine and cleanup cursor-release seams, recursive trace frames for repeat and reentry, lifecycle and a genuine stale deadlock state) |
| Optional dynamic Offset | `tests/Unit/Pagination/DynamicSortPaginationTest.php` (Reflection, SQL/bindings, request and alias preflight, result invariants, failure precedence) | `tests/Integration/Pagination/DynamicSortPaginationIntegrationTest.php` (mixed-direction joined grid, Unicode/NULLs, snapshot drift, PDO modes and cursor release); the installed example via `composer test:consumer` |
| Caller-owned PDO composition | `tests/Integration/Pagination/PaginationOrderingSavepointTest.php` | An unbuffered mapper fails inside an operation savepoint. The original exception escapes, only the local write is undone, and the Host can allocate an Ordering position and finish the outer transaction on the same PDO. |
| Ordering | `tests/Regression/Ordering/OrderingPublicApiRegressionTest.php` | `tests/Unit/Ordering/{Config/ScopedOrderingConfigTest,Repository/ScopedOrderingManagerSavepointWiringTest,Repository/ScopedOrderingManagerExecutionFailureTest}.php`; `tests/Integration/Ordering/{ScopedOrderingManagerReadOperationsTest,ScopedOrderingManagerStaleSnapshotTest,ScopedOrderingManagerMoveStaleSnapshotTest,ScopedOrderingManagerLazySavepointTest,ScopedOrderingManagerMariaDbSnapshotIsolationHazardTest,ScopedOrderingManagerGlobalMoveTest,ScopedOrderingManagerScopedMoveTest,ScopedOrderingManagerSoftDeleteMoveTest,ScopedOrderingManagerTransactionTest,ScopedOrderingManagerRollbackTest,ScopedOrderingManagerSettlementTest}.php` (real stale-snapshot concurrency, a genuine deadlock while acquiring the scope lock, and the mandatory owned rollback after a real range shift on native and subclass connections) |

A detailed, dated per-behavior mapping (the B-01 to B-16 rows, each with its legacy-vs-current delta) remains available in [docs/architecture/BEHAVIOR_CONTRACT.md](docs/architecture/BEHAVIOR_CONTRACT.md) as a framed historical/evidence record; this section and §§5–8 above are the current normative restatement for a consumer.

---

## 10. Related documentation

- [README.md](README.md) — quick overview, installation/access status, requirements.
- [docs/guides/USAGE_GUIDE.md](docs/guides/USAGE_GUIDE.md) — capability map, walkthroughs, and the boundaries of each capability before its examples.
- [examples/](examples/) — standalone and Host-dependent examples using only the Public API across all three capabilities.
- [llms.txt](llms.txt) — AI consumer navigation map.
- [DEPRECATIONS.md](DEPRECATIONS.md) — retirement obligations for deprecated contracts.
- [docs/architecture/ARCHITECTURE.md](docs/architecture/ARCHITECTURE.md), [CONTRACT_MATRIX.md](docs/architecture/CONTRACT_MATRIX.md), [BEHAVIOR_CONTRACT.md](docs/architecture/BEHAVIOR_CONTRACT.md), [DATABASE_SUPPORT_AND_TEST_POLICY.md](docs/architecture/DATABASE_SUPPORT_AND_TEST_POLICY.md), [CI_AND_INTEGRATION.md](docs/architecture/CI_AND_INTEGRATION.md) — design, legacy-mapping, and test-matrix detail, dated and framed as historical/evidence records rather than a second current contract.
- [docs/decisions/DECISIONS_INDEX.md](docs/decisions/DECISIONS_INDEX.md) — durable decisions this reference applies.
