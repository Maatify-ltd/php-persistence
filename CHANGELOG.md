# Changelog

All notable changes to this project are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.2.0]

### Added

- `Transaction\Repository\PdoOneShotTransactionAttempt`, the compliant replacement of `PdoTransactionAttempt`, with the same constructor, `run()`, `runWithDecision()` and `settlement()` signatures, callback and decision semantics, admission, owned and Host savepoint paths, and receipt. A repeated or reentrant call, serialization and restoration throw the new `Transaction\Exception\TransactionLifecycleException` (a `SystemMaatifyException` with the package marker) before any I/O and never replace the receipt; restoration is refused without reading any serialized field. Both classes are thin facades over one internal engine, `TransactionAttemptExecution`.
- `Pagination\Repository\PdoOneShotPageReadAttempt`, the compliant replacement of `PdoPageReadAttempt`, with the same constructor (`PageReadPolicyEnum $policy = SnapshotRequired`), `run()` and `settlement()` signatures, policy, admission, owned and Host-managed paths and receipt. A repeated or reentrant call, serialization and restoration throw the new `Pagination\Exception\PaginationLifecycleException` (a `SystemMaatifyException` with the package marker) before any I/O and never replace the receipt; restoration is refused without reading any serialized field. Both classes are thin facades over one internal engine, `PageReadAttemptExecution`, which runs the unchanged page engine. See [DEC-050](docs/decisions/DEC-050-one-shot-page-read-attempt.md), which supersedes [DEC-040](docs/decisions/DEC-040-page-read-attempt.md). This addition is not in `1.1.0`.
- `PdoSafeMatchedMutationAttempt::withLifecycleFailures(): self`, a strict-policy attempt whose repeated or reentrant call, through `run()` or `runByIdentity()`, throws the existing `Transaction\Exception\TransactionLifecycleException` before any validation, claim or I/O and keeps the first receipt. Default instances, objects restored from published `1.0.0` and `1.1.0` payloads and constructor-less objects keep the native `LogicException`. This addition is not in `1.1.0`. See [DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md).
- Opt-in `PdoSafeMatchedMutationAttempt::withGuardedNonStrict(): self` for `runByIdentity()` on otherwise eligible non-strict sessions. It keeps the original SQL mode and accepts a matched UPDATE only after an immediate, fully consumed zero diagnostic count and confirmed settlement. Counted warnings or notes fail at Update, including legitimate counted rounding; hidden notes are not detected. Default attempts, the legacy `run()` and strict-session execution and admission stay unchanged; only the lifecycle refusal of this unpublished factory changes, as below. It also uses the `TransactionLifecycleException` refusal for both entry points. See [DEC-049](docs/decisions/DEC-049-matched-mutation-lifecycle-refusals.md), which supersedes [DEC-047](docs/decisions/DEC-047-guarded-non-strict-matched-mutation.md). This addition is not in `1.1.0`.

- `Transaction\Repository\PdoMatchedMutationOwner` and `Transaction\Repository\PdoBoundMatchedMutationAttempt`, the Basic bound matched identity mutation (S1-U1 of #132, DEC-051), Owned only when used outside a root; the later root unit (S1-U3, DEC-053) lets the same attempt run as a sequential child inside its owner's root callback. Register one owner per exact PDO (`strictIdentity()` or `guardedNonStrictIdentity()`, memory only, no SQL and no setting change), then create a fresh attempt per operation and call `runByIdentity()` with the same plan, result and receipt as the unbound identity entry point. The attempt refuses a foreign PDO in every context, and outside a root also `JoinHost` and an active Host transaction, without a join or fallback; inside the same owner's root callback it is a sequential child (see the root entry below). Standalone it takes the owner's exclusive lease (since S1-U4, under a Basic resource scope it takes a sequential operation lease instead and stays Owned, and its handback leaves the scope holding the connection; under a root or subordinate scope it is a JoinHost child), checked in memory before every driver interaction, and settles exactly its own lease with an explicit, authenticated handoff before it returns or throws: with its current lease and no stop, a standalone confirmed idle connection (for a child, a confirmed active Host transaction, which releases only its child lease), or its own known refusal that sent nothing to settle, hands it back and any other outcome retires the connection while the PDO object lives; a missing, stale or stopped handoff records a sticky stop, publishes `DiscardRequired` with the acknowledged effects kept and no invented failure stage, and is never a normal success. Repeat, reentry, unissued objects, serialization and restoration use the existing `TransactionLifecycleException`; clone is refused by the engine. The internal `TransactionConnectionClaim` registry gains registration, lease, retirement and sticky-stop records (a stop refuses driver clearance even for the current token holder and fails a finalization closed without seizing another participant's token) while its legacy `exists`, `acquire` and `release` keep their meaning. Root transactions, child leases, resource scopes, failure evidence and duplicate-key classification are not part of this historical S1-U1 entry; they are the entries below.
- `PdoMatchedMutationOwner::newTransaction()` and `Transaction\Repository\PdoBoundMatchedMutationTransaction`, the Professional bound root transaction with sequential children (S1-U3 of #132, DEC-053). `run()` takes the owner's exclusive lease, proves an idle same-session connection under error mode EXCEPTION, WARNING or SILENT, runs one explicit READ WRITE transaction on the verified Owned lifecycle and, only while its authority is current, no child is pending and its proofs hold, commits once after the callback returns (a callback failure requests a rollback under the same conditions, never guaranteed); attempts issued by the same owner and invoked inside the callback are sequential children whose `true` is pending in the root, never committed. `settlement()`, the read-only `transactionOutcome()` and `failureOf()` report the one `TransactionAttemptSettlementDTO` of the root and its exact first Throwable. No new DTO, enum, exception or dependency; absent from 1.1.0.
- `PdoMatchedMutationOwner::scope()`, `hostWork()` and `stopAfterCompositeFailure()` (S1-U4 of #132, DEC-054): a Basic resource scope (one exclusive lease proven on a qualified idle connection, no transaction control, Owned operations inside) or a subordinate scope inside the owner's root (operations join the root); trusted Host work with the exact PDO and a same-session boundary proof; and a bounded composite stop that runs a trusted cleanup at most once, only for the exact first failure of the scope's latest operation with a confirmed usable handback, then stops the connection for good while keeping the primary. The single internal registry gains a weakly held frame, an operation binding and the hostWork, CleanupOnly, boundary-proof and subordinate scope phases (internal types only); genuinely unfinished work (the library's own proof and handback included) is fenced and never counts as a normal handback, while a completed failure (a callback or a boundary proof that threw) ends its own phase after the stop is recorded, without clearance, and a terminal retirement may discard phase bookkeeping without reopening anything; the earliest cause is the recorded cause, while a Throwable that actually escapes a callback escapes itself and a swallowed stop names the recorded cause or the library fallback; an operation that observes another session or a contradicting transaction state under its scope stops that scope instead of being a `NoAccess` refusal; no authority transition lets go of a retained Host Throwable (its destruction can run Host code): that happens only when a fresh operation finds its frame idle (with all participating access refused, its eligibility bound to its own invocation), when an unreturned `hostWork` result is withheld, or when the frame ends, never in front of an escaping Throwable or an abandoned Fiber's unwinding; each release step, and the withheld payload, is the pending `finally` of the one before, so a Fiber abandoned inside one still runs the rest; a root's receipt becomes public only after those releases, from a `finally` that runs no Host code, when its call completes or unwinds, and maps exactly its first Throwable. No new public type, DTO, enum, exception or dependency; absent from 1.1.0.
- `PdoMatchedMutationOwner::failureOf()` with `Transaction\DTO\MatchedMutationFailureEvidenceDTO`, `MatchedMutationFailureSourceEnum` and `MatchedMutationFailureSiteEnum` (S1-U2 of #132, DEC-052): exact, historical, no-I/O failure evidence for the first Throwable of a bound attempt, including the verified target-execute duplicate key fact (`23000`/`1062` with pre-call `ERRMODE_EXCEPTION` or a false return). Any other Throwable or attempt yields `null`. Evidence grants no authority. Additive, `NON_BREAKING` target; the unbound attempt is unchanged.
- `PdoBoundMatchedMutationAttempt::runByIntegerLookup()` (STOP-2 of #132, DEC-055): the same one-shot matched window and parameters as `runByIdentity()`, sharing the attempt's one invocation with it, for a plan with exactly one integer identity column. A canonical integer inside the BIGINT envelope but outside the plan's declared range is not refused: the same locking read is sent with the same predicate and lossless binding, only an actually empty read with every existing proof, settlement and handoff succeeding returns `false` with the ordinary absence receipt and no UPDATE (any failure on the way stays that failure), and any returned row, an observed contradiction rather than a schema certification, is refused before any UPDATE with `MatchedMutationExecutionException` at `Read` (`LibraryDetected`, `TargetReadValidation`). The declared range, `runByIdentity()` and every published type are unchanged. This addition is not in `1.1.0`.

### Deprecated

- `PdoTransactionAttempt` is deprecated in favor of `PdoOneShotTransactionAttempt`. Its FQCN, signatures, behavior and messages are unchanged and it still throws `LogicException` for a repeated or reentrant call, serialization and restoration, because `MaatifyException` extends `RuntimeException` and the published native refusal cannot be replaced in place. There is no runtime deprecation warning and no removal in a minor or patch release. See [DEPRECATIONS.md](DEPRECATIONS.md).
- `PdoPageReadAttempt` is deprecated in favor of `PdoOneShotPageReadAttempt` (`DEP-003`). Its FQCN, constructor, signatures, behavior and messages are unchanged and it still throws `LogicException` for a repeated or reentrant call, serialization and restoration; a repeated explicit constructor call stays a PHP engine `Error`. There is no runtime deprecation warning and no removal in a minor or patch release. See [DEPRECATIONS.md](DEPRECATIONS.md).
- The default construction of `PdoSafeMatchedMutationAttempt` (`new PdoSafeMatchedMutationAttempt()`) and its native `LogicException` lifecycle refusal are deprecated in favor of `withLifecycleFailures()` (`DEP-002`). Behavior, class identity, signatures and messages are unchanged, `run()`, `runByIdentity()` and `settlement()` are not deprecated, there is no runtime deprecation warning and no removal in a minor or patch release. See [DEPRECATIONS.md](DEPRECATIONS.md).

### Changed

- An unreachable internal invariant of the transaction attempt (the witness savepoint not being opened) now throws `TransactionExecutionException` instead of `LogicException`. It was undocumented and cannot be reached through the supported lifecycle.

### Fixed

- This `1.2.0` target fixes the shared matched-mutation driver's best-effort `PDOException::errorInfo` capture so a secondary failure no longer replaces the first Throwable (F141-09, DEC-052). This restores the original-Throwable precedence already promised by DEC-037 and DEC-051 for every caller of the shared driver, including the retained legacy, unbound `PdoSafeMatchedMutationAttempt` contract; it adds no precise failure evidence there.

## [1.1.0] - 2026-12-02

### Added

- Optional transaction attempt `PdoTransactionAttempt` for one callback on the Host's own PDO. On an eligible idle session with server autocommit it owns the transaction, protects it with a witness savepoint, and ends it explicitly without chain or release. Inside an active Host transaction it works behind an operation savepoint and never ends the Host transaction. `run()` returns the callback result unchanged; `runWithDecision()` settles an explicit `TransactionDecisionCommand` and returns its payload. Every attempt publishes a `TransactionAttemptSettlementDTO` receipt with a Host action, and nothing is retried. Existing APIs are unchanged. See [DEC-041](docs/decisions/DEC-041-transaction-attempt.md).
- Optional page read attempt `PdoPageReadAttempt` for one page on the Host's own PDO. On an eligible idle session with server autocommit it owns one read-only `REPEATABLE READ` snapshot for total, filtered count and data, ends it explicitly without chain or release, and returns the same `PageResultDTO` as `PdoPaginator`. Inside a Host transaction it refuses by default or reads without transaction control under `PageReadPolicyEnum::SnapshotOrHostTransaction`. Every attempt publishes a `PageReadSettlementDTO` receipt with a Host action; a Host-managed page is returned, and `RESOLVE_HOST_SCOPE` given, only after the same session is observed with the cursor released. Existing APIs are unchanged. See [DEC-040](docs/decisions/DEC-040-page-read-attempt.md).
- Matched mutation by complete unique identity, `PdoSafeMatchedMutationAttempt::runByIdentity()` with a reusable `SafeMatchedIdentityMutationPlan` and `MatchedMutationIdentityDomain` (`integer`, `text`, `binary`). It updates one row identified by a unique key of one or several columns, including integers up to the unsigned BIGINT range, case-sensitive or case-insensitive text, binary keys and mixed composites, with one predicate for the locking read and the UPDATE. Omitting the ownership selects Owned on an idle autocommit session and JoinHost on an active Host transaction from the proven state; an explicit mode that does not match is refused, never retried. It admits every native or emulated and buffered or unbuffered PDO combination. The published `run()` with a positive integer key, its enum, receipt and requirements are unchanged.

### Changed

- The Composer PHP requirement of this source version is the technical range `^8.4` with the minimum platform `8.4.0`. Published `1.0.0` declared `>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0` and keeps it. This widens eligibility to every PHP 8.4 and 8.5 patch and forward within PHP 8, and every version `1.0.0` admits stays admitted. CI verifies PHP 8.4, 8.5 and 8.6 on security-qualified interpreters only. Security patch levels are enforced by CI and by the Host runtime, not by this constraint.

### Fixed

- `PdoHostSnapshotSource::attachExclusive()` rejections no longer expose the Host PDO in B's exception trace arguments when `zend.exception_ignore_args` is disabled.
- On a native `PDO` or `Pdo\Mysql` connection with the `mysql` driver, package-owned transactions in `PdoTransactionRunner`, `PdoSavepointTransactionRunner` and raw Ordering end with `COMMIT AND NO CHAIN NO RELEASE` or `ROLLBACK AND NO CHAIN NO RELEASE`. After an acknowledged commit or rollback, a session `completion_type` of `CHAIN` or `RELEASE` no longer leaves a chained transaction open or releases the session. A failed or lost end still confirms nothing about the session. The session setting is not changed. A `PDO` subclass keeps its `commit()` and `rollBack()` overrides and their 1.0.0 behavior. See [DEC-039](docs/decisions/DEC-039-owned-transaction-end-without-chain-or-release.md).

## [1.0.0] - 2026-11-28

First Stable release, published on [Packagist](https://packagist.org/packages/maatify/php-persistence#v1.0.0).

### Added

- Safe matched UPDATE on a qualified PDO, with explicit Owned or JoinHost ownership, a per-attempt settlement, and matched results that include an unchanged row.
- Optional consistent pagination for one page on a qualified Host-delegated read connection (C1). The Host receives a terminal connection disposition independently of the page or exception.
- Optional pagination within a qualified Host-owned transaction (B). Registered pages share the confirmed read view, can see earlier writes in that transaction, and report per-attempt settlements.
- Forward-only Keyset pagination for a qualified unique integer key, with a signed continuation bound to the query and Host scope.
- Static composite and dynamic Offset sorting through separate entry points. Static plans define fixed trailing terms. Dynamic sorting accepts up to three allowlisted request sort keys with independent directions.
- Protected Host write checkouts with registered commands and guarded Ordering. The Host directs transaction completion and uses the settlement to choose handoff or discard.
- Verified Apply/Discard (C2) for package-owned and Host-owned transactions. It returns the decision payload after confirming the required control and reports the database outcome and connection disposition separately.
- JSON projections for C1, B, Protected and Verified settlement DTOs. Enum fields use stable uppercase codes and absent fields remain null. B's live PDO handoff uses `HostSnapshotRetirement`, and Verified callbacks return `VerifiedTransactionDecisionCommand`.
- Protected UNIQUE-safe Ordering (B1) for eligible dense InnoDB lists. Hosts can allocate an append position, move rows, or run a registered delete with compaction under one scope anchor.

### Changed

- Raised the Composer PHP patch floors from RC.2's `^8.4`. PHP 8.4.0–8.4.26 and 8.5.0–8.5.11 can no longer resolve this version. The admitted ranges start at 8.4.27 for PHP 8.4 and 8.5.12 for PHP 8.5, with forward eligibility within PHP 8.
- Raw Ordering allocation through `ScopedOrderingManager::getNextPositionForUpdate()` stops after 64 locking tail reads by default. The optional `maxTailReads` argument accepts 2–512. A tail that would have stabilized later under RC.2 can now raise the existing `OrderingExecutionException` with `TAIL_READ_LIMIT_EXCEEDED` metadata. Existing positional and named calls remain valid. The Host retains control of transaction completion and acquired locks.
- Raw and protected `moveWithinScope()` validate `updatedAtValue` before issuing SQL. When `updatedAtColumn` is configured, provide a valid `YYYY-MM-DD HH:MM:SS` value with an optional 1–6 digit fraction. This narrows RC.2's driver-dependent acceptance. Convert other formats in the Host before calling the manager.
- Raw `moveWithinScope()` now throws when settlement of an otherwise ordinary `false` result fails. This changes RC.2 behavior for an unconfirmed package-owned rollback or failed local savepoint release. Handle the existing `TransactionExecutionException` or the original driver throwable and resolve connection state before reuse. Normal results and Host transaction ownership continue to follow the [Ordering contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#54-scopedorderingmanager).
- **Breaking from RC.2:** Constructors reject a trailing LF in direct `PageResultDTO` sort keys, `SortWhitelist` keys and SQL identifier paths, pagination binding keys, and `ScopedOrderingConfig` table and column names. RC.2 could accept these inputs under its published patterns. Supply canonical names at the call site and match binding keys to the SQL placeholders. See the [migration guidance](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#15-rc2-constructor-input-migration).
- **Breaking from RC.2:** `SortDirectionEnum` declares `Asc` and `Desc`. The `ASC` and `DESC` aliases still resolve to the same direction values. Enum name reads, `cases()`, Reflection and native PHP serialized payloads now use PascalCase. Decode older persisted payloads with RC.2 before upgrading, or rebuild caches. Backing strings, SQL and pagination JSON retain `ASC` and `DESC`. See the [migration guidance](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#16-rc2-sort-direction-migration).

### Fixed

- Preserve the original transaction or savepoint failure when the cleanup state check also fails.
- Attempt to release count and data cursors after pagination read, validation, or mapper failures while preserving the original error.
- Reject trailing LF in COUNT strings so they contain only decimal digits, as required by the RC.2 contract.

## [1.0.0-rc.2] - 2026-11-18

Second release candidate, published on [Packagist](https://packagist.org/packages/maatify/php-persistence#v1.0.0-rc.2).

### Changed

- Documented free written licenses and registration for security advisories and critical update notices.

- Recorded Maatify Ltd. as the copyright holder and licensor.

### Fixed

- Ordering reports PDO statement failures as exceptions across error modes. Failed reads cannot report an empty scope or a missing row, and a failed range shift or target update enters the transaction rollback path.
- Ordering rejects unrepresentable stored positions and next-position overflow with `OrderingExecutionException`.

## [1.0.0-rc.1] - 2026-11-12

First release candidate, published on [Packagist](https://packagist.org/packages/maatify/php-persistence).

### Added

- Package-wide exception marker `Maatify\PhpPersistence\Exception\PhpPersistenceExceptionInterface`.
- Transaction capability: `PdoTransactionRunner` and `PdoSavepointTransactionRunner`, their exceptions, and optional bounded (0–3) deadlock replay for a package-owned transaction.
- Pagination capability: `PdoPaginator`, returning a validated `PageResultDTO`, with whitelist-sorted, bounded, parameterized pagination and a documented non-single-snapshot caveat for its count queries.
- Ordering capability: `ScopedOrderingManager` and `ScopedOrderingConfig`, with global/scoped/nullable-scoped integer ordering, a plain next-position read, a locking next-position read, and a locked, clamped, savepoint-protected move.
- `PHP_PERSISTENCE_PACKAGE_REFERENCE.md` as the canonical Public Runtime API, behavior, and exception reference; `docs/guides/USAGE_GUIDE.md`; runnable, Public-API-only `examples/`; and `llms.txt`.
- External Composer consumer verification and legacy coexistence checks on real MySQL, including snapshot, savepoint, and deadlock replay evidence.
- Release Artifact Verification for the exact Git and Composer archives of this target.
- Composer manifest, PHPStan at level `max`, PER-CS 3.1 code-style verification, and a real MySQL/MariaDB Integration test infrastructure (`scripts/integration.php`, `compose.integration.yaml`, `docker/integration-matrix.json`).

No database version range is declared as supported; see [PHP_PERSISTENCE_PACKAGE_REFERENCE.md §8](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#8-database-engine-support). Durable decisions governing the changes above are indexed in [docs/decisions/DECISIONS_INDEX.md](docs/decisions/DECISIONS_INDEX.md).

[Unreleased]: https://github.com/Maatify-ltd/php-persistence/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.1.0
[1.0.0]: https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0
[1.0.0-rc.2]: https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0-rc.1
