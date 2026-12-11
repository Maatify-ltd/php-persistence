<div align="center">

# PHP Persistence

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status: Stable](https://img.shields.io/badge/Status-Stable-blue)](CHANGELOG.md)
[![Packagist version](https://img.shields.io/packagist/v/maatify/php-persistence)](https://packagist.org/packages/maatify/php-persistence)
[![PHP](https://img.shields.io/badge/PHP-8.4%20minimum-8892BF)](composer.json)
[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-Level%20Max-brightgreen)](README.md#quality-status)

[![Registry](https://img.shields.io/badge/Registry-Packagist-F28D1A)](https://packagist.org/packages/maatify/php-persistence)
[![Monthly downloads](https://img.shields.io/packagist/dm/maatify/php-persistence)](https://packagist.org/packages/maatify/php-persistence/stats)
[![Total downloads](https://img.shields.io/packagist/dt/maatify/php-persistence)](https://packagist.org/packages/maatify/php-persistence/stats)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)
[![Install with Composer](https://img.shields.io/badge/Install-Composer-885630)](#installation)

[![Usage Guide](https://img.shields.io/badge/Docs-Usage_Guide-blue)](docs/guides/USAGE_GUIDE.md)
[![Examples](https://img.shields.io/badge/Docs-Examples-blue)](examples/)
[![Package Reference](https://img.shields.io/badge/Docs-Package_Reference-blue)](PHP_PERSISTENCE_PACKAGE_REFERENCE.md)
[![Changelog](https://img.shields.io/badge/Docs-Changelog-blue)](CHANGELOG.md)
[![Security Policy](https://img.shields.io/badge/Docs-Security_Policy-blue)](SECURITY.md)
[![Contributing Guide](https://img.shields.io/badge/Docs-Contributing_Guide-blue)](CONTRIBUTING.md)

Direct-PDO Transaction, Pagination, and Ordering utilities for MySQL and MariaDB.

</div>

---

## Overview

`maatify/php-persistence` is a small, direct-PDO toolkit with three independent capabilities over a **caller-supplied** `PDO` connection: running callbacks inside a transaction or a caller's savepoint (with optional bounded deadlock replay), parameterized whitelist-sorted bounded pagination, and locking next-position/move operations for integer display-order columns. It is developed as a separate package from the earlier, published `maatify/persistence` ([coexistence rules](docs/decisions/DEC-005-coexistence-with-legacy-package.md)), not a drop-in replacement.

## Release artifact

Stable `1.2.0` is available on [Packagist](https://packagist.org/packages/maatify/php-persistence#v1.2.0). It was published on 2026-12-11. See the [GitHub release](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0) for release notes and the tagged source.

## Key Features

- **Transaction** — `PdoTransactionRunner` / `PdoSavepointTransactionRunner`: participate in a caller's active transaction (using a savepoint when one is needed) or own a new transaction; fail-closed on a `BEGIN`/`COMMIT` that returns `false` instead of throwing; optional bounded (0–3) deadlock replay for a package-owned transaction, off by default.
- **Pagination** — `PdoPaginator::paginate()`: normalizes untrusted `page`/`perPage`/sort input, runs two independent count queries plus a bounded, sorted data query, and returns a validated `PageResultDTO` (array/JSON-serializable).
- **Ordering** — `ScopedOrderingManager`: global, scoped, or nullable-scoped integer ordering with a plain next-position read, a locking next-position read for inserts, and a locked, clamped, savepoint-protected `moveWithinScope()`.
- Host-agnostic: no connection factory, no schema ownership, no ORM, no HTTP/host logic. The host owns the `PDO` connection, the tables, and their meaning.

## Requirements

The artifact declares its runtime requirements in [`composer.json`](composer.json).

- PHP `^8.4` for this artifact (`1.2.0`). Stable `1.0.0` declares `>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0` and keeps it.
- `ext-pdo`, `ext-pdo_mysql`
- `maatify/exceptions ^1.0`

The Composer constraint permits forward installation within PHP 8. The [CI matrix](docs/architecture/CI_AND_INTEGRATION.md#3-test-matrix) exercises PHP 8.4, 8.5, and 8.6. See [Database support](#database-support) for database version evidence.

## Installation

Install Stable `1.2.0` from Packagist.

```bash
composer require maatify/php-persistence:1.2.0
```

Use the [installed 1.2.0 examples](docs/guides/USAGE_GUIDE.md#run-the-examples-from-a-120-install) after installation. For a source checkout, [consumer verification](docs/guides/USAGE_GUIDE.md#verify-an-exact-source-checkout-in-a-clean-consumer) installs an exact Git candidate in separate Composer roots.

See the [changelog](CHANGELOG.md) and [security policy](SECURITY.md) for release and support details.

## Usage

Every capability takes a `PDO` connection the host already created and owns. A minimal Transaction example:

```php
<?php

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;

$runner = new PdoTransactionRunner($pdo); // $maxDeadlockRetries defaults to 0 (no replay)

$orderId = $runner->run(function () use ($pdo): int {
    $statement = $pdo->prepare('INSERT INTO orders (customer_id) VALUES (:customer_id)');
    if ($statement === false || !$statement->execute(['customer_id' => 42])) {
        throw new RuntimeException('Could not insert the order.');
    }

    $id = $pdo->lastInsertId();
    if ($id === false) {
        throw new RuntimeException('Could not read the new order ID.');
    }

    return (int) $id;
});
```

See [docs/guides/USAGE_GUIDE.md](docs/guides/USAGE_GUIDE.md) for a capability map covering Transaction, Pagination, and Ordering, each with its own `Input → Public Call → Result → Boundary` walkthrough, and [examples/](examples/) for standalone scripts and the Host Snapshot B integration example.

## Public Runtime API

The public surface is three independent capability namespaces under `Maatify\PhpPersistence\`:

- `Transaction\Repository\{TransactionRunnerInterface, SavepointTransactionRunnerInterface, PdoTransactionRunner, PdoSavepointTransactionRunner}` and `Transaction\Exception\{InvalidTransactionConfigurationException, TransactionExecutionException}`. **Added in `1.2.0`:** `Transaction\Exception\TransactionLifecycleException`.
- `Pagination\{Criteria\PageRequest, Config\PaginationConfig, ValueObject\SortWhitelist, Criteria\PdoPaginationQueryDescriptor, Repository\PdoPaginator, DTO\PageResultDTO, Enum\SortDirectionEnum}` and `Pagination\Exception\{InvalidPaginationConfigurationException, InvalidPaginationQueryException, PaginationExecutionException}`. **Added in `1.2.0`:** `Pagination\Exception\PaginationLifecycleException`. The optional C1 surface adds `Pagination\{Repository\PdoSnapshotPaginator, DTO\SnapshotConnectionOutcomeDTO, Enum\SnapshotConnectionDispositionEnum, Exception\SnapshotPaginationException}`.
- **Added in `1.1.0`** — optional transaction attempt: `Transaction\Repository\PdoTransactionAttempt` runs one callback on the Host's own PDO in an owned transaction, or behind an operation savepoint inside an active Host transaction, with `run()` or an explicit `Command\TransactionDecisionCommand` through `runWithDecision()`, and a `DTO\TransactionAttemptSettlementDTO` receipt. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#524-optional-transaction-attempt) · [Runnable example](examples/transaction_attempt_usage.php) **Added in `1.2.0`:** `Transaction\Repository\PdoOneShotTransactionAttempt` is the current entry point with the same behavior, and refuses a repeated, reentrant, serialized or restored use with `Transaction\Exception\TransactionLifecycleException` (a package exception) instead of `LogicException`; `PdoTransactionAttempt` is deprecated and unchanged ([DEPRECATIONS.md](DEPRECATIONS.md)).
- **Added in `1.1.0`** — optional page read attempt: `Pagination\Repository\PdoPageReadAttempt` reads one page on the Host's own PDO, with one owned read-only snapshot on an eligible idle connection or an explicit Host-managed read, and a `DTO\PageReadSettlementDTO` receipt. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#536-optional-page-read-attempt) · [Runnable example](examples/pagination_page_read_usage.php) **Added in `1.2.0`:** `Pagination\Repository\PdoOneShotPageReadAttempt` is the current entry point with the same behavior, and refuses a repeated, reentrant, serialized or restored use with `Pagination\Exception\PaginationLifecycleException` (a package exception) instead of `LogicException`; `PdoPageReadAttempt` is deprecated and unchanged ([DEPRECATIONS.md](DEPRECATIONS.md)).
- Optional forward-only Keyset pagination runs on the Host’s PDO through `Pagination\{Repository\PdoKeysetPaginator, Criteria\KeysetQueryDescriptor, DTO\KeysetPageResultDTO, Exception\InvalidKeysetCursorException}`. [Keyset contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#532-optional-forward-only-keyset-pagination) · [Runnable example](examples/pagination_keyset_usage.php)
- Optional static composite Offset pagination uses `Pagination\Config\StaticSortPlan` with `PdoPaginator::paginateWithStaticSort()`. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#534-optional-static-composite-offset-pagination) · [Runnable example](examples/pagination_static_sort_usage.php)
- Optional dynamic Offset sorting uses `PdoPaginator::paginateWithDynamicSort()` for up to three independently directed public sort keys. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#535-optional-dynamic-offset-sorting) · [Runnable example](examples/pagination_dynamic_sort_usage.php)
- Optional B pagination uses a dedicated PdoHostSnapshotSource and PdoHostSnapshotPaginator on the Host's transaction, with per-attempt settlements and explicit Host handoff or discard. [B contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#533-optional-b-pagination-in-a-host-owned-transaction)
- `Ordering\{Config\ScopedOrderingConfig, Repository\ScopedOrderingManager}` and `Ordering\Exception\{InvalidOrderingConfigurationException, InvalidOrderingOperationException, OrderingExecutionException}`.
- [Protected UNIQUE-safe Ordering B1](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#541-protected-unique-safe-ordering-b1) applies to eligible dense InnoDB scopes. It coordinates append allocation, move and delete with a shared anchor, under a Host-owned transaction.
- Optional protected write checkout uses `PdoProtectedTransactionCheckout` and `ProtectedScopedOrderingManager` on an exclusively delegated Host connection. The Host directs transaction completion and uses the settlement to decide handoff or discard. [Protected transaction contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#521-optional-protected-host-write-transaction)
- **Optional verified checkout (C2).** `PdoVerifiedTransactionCheckout` runs an explicit Apply or Discard decision on an exclusively delegated PDO connection. It verifies the required transaction or savepoint control before returning the payload and reports the database outcome and connection disposition separately. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#522-optional-verified-apply-and-discard) · [Walkthrough](docs/guides/USAGE_GUIDE.md#optional-verified-checkout-c2) · [Runnable example](examples/verified_transaction_usage.php)
- **Safe matched mutation.** `PdoSafeMatchedMutationAttempt` updates one matching key on eligible PDO with explicit Owned or JoinHost control and a per-attempt receipt. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#523-safe-matched-mutation) · [Runnable example](examples/safe_matched_mutation_usage.php)
- **Added in `1.1.0` — matched mutation by complete unique identity.** `PdoSafeMatchedMutationAttempt::runByIdentity()` updates one row identified by a unique key of one or several columns (integer up to the unsigned BIGINT range, text or binary, mixed in one key), with automatic Owned or JoinHost selection from the proven transaction state or an explicit choice. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#safe-matched-mutation-by-complete-unique-identity) · [Runnable example](examples/safe_matched_identity_usage.php)
- **Added in `1.2.0` — matched mutation lifecycle refusals.** `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` creates a fresh strict attempt whose repeated or reentrant call, through either entry point, throws `TransactionLifecycleException` instead of the published `LogicException`. `new PdoSafeMatchedMutationAttempt()` keeps its published behavior and its default construction is deprecated ([DEP-002](DEPRECATIONS.md)). [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#matched-mutation-lifecycle-refusals)
- **Added in `1.2.0` — resource scopes and composite stop.** `PdoMatchedMutationOwner::scope($work)` holds one resource lease (never a transaction) across trusted `hostWork()` calls and bound operations, Owned in Basic use and joined to the root inside `newTransaction()->run()`; `stopAfterCompositeFailure($first, $cleanup)` runs a trusted release at most once, only for a library-proven qualified failure, then stops the connection for good. A Throwable that escapes a callback escapes itself; a callback that swallowed a stop gets the earliest recorded cause, or a library fallback, never a payload. No new public type. See the [Package Reference](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#optional-bound-matched-identity-mutation) and [examples/composite_resource_scope_usage.php](examples/composite_resource_scope_usage.php).
- **Added in `1.2.0` — bound matched root transaction (Professional).** `PdoMatchedMutationOwner::newTransaction()->run($work)` runs several bound matched mutations of the same owner as sequential children of one root transaction: a child `true` is pending until the root's single commit, which is sent only while the root's authority is current, no child is pending and every proof holds, a callback failure requests a rollback (sent under the same conditions, never guaranteed) and keeps the exact first Throwable, and `settlement()`, `transactionOutcome()` and `failureOf()` report the root. See the [Package Reference](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#optional-bound-matched-identity-mutation) and [examples/bound_matched_transaction_usage.php](examples/bound_matched_transaction_usage.php).
- **Added in `1.2.0` — bound matched identity mutation (Basic, Owned outside a root).** `PdoMatchedMutationOwner::strictIdentity($pdo)` (or `guardedNonStrictIdentity()`) registers one owner per exact PDO, memory only, and `newAttempt()` creates a fresh `PdoBoundMatchedMutationAttempt` per operation whose `runByIdentity()` has the result and receipt of the unbound identity entry point. It refuses a foreign PDO in every context, and outside a root also `JoinHost` and an active Host transaction (inside the same owner's root callback it is a sequential child, see the entry above), checks its authority in memory before every driver interaction (standalone, the owner's exclusive lease; under a Basic resource scope, a sequential operation lease while it stays Owned and its handback leaves the scope holding the connection; under a root or subordinate scope, a JoinHost child lease), and settles exactly its own lease, and a recorded stop refuses driver clearance even for the current token holder and makes the finalization fail closed. With its current lease and no stop: a standalone attempt's confirmed idle connection (under a Basic scope, the scope keeps holding it), a child's confirmed active Host transaction (which releases only its own child lease), or its own known refusal that sent nothing to settle, hands the lease back; any other outcome retires the connection while the PDO object lives. A lost or stale handoff, or a stop already recorded, records a sticky stop, publishes `DiscardRequired` and never a normal result, keeping the acknowledged effects and inventing no failure stage or SQLSTATE. `failureOf($attempt, $failure)` returns exact, historical failure evidence (source, site, verified target-execute duplicate, same settlement) only for the attempt's own first Throwable, with no I/O and no authority ([DEC-052](docs/decisions/DEC-052-matched-mutation-failure-evidence.md)). `runByIntegerLookup()` is the same window for a one-column integer plan that also accepts a canonical integer outside the declared range and returns `false` only after the same locked read is actually empty and every existing proof and handoff succeeds, refusing any row returned there as an observed contradiction (no schema certification) ([DEC-055](docs/decisions/DEC-055-bound-matched-integer-lookup.md)). Not in `1.1.0`. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#optional-bound-matched-identity-mutation). [DEC-051](docs/decisions/DEC-051-bound-matched-identity-attempt.md).
- **Added in `1.2.0` — guarded non-strict identity mutation.** `PdoSafeMatchedMutationAttempt::withGuardedNonStrict()` creates a fresh opt-in attempt for `runByIdentity()`, with the same lifecycle refusal. It preserves the session mode and requires zero counted diagnostics before settlement. Counted legitimate warnings or notes fail too; hidden notes are not detected. Default and strict execution and admission paths are unchanged; only its lifecycle refusal differs from the default, as above. [Contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#guarded-non-strict-matched-identity-mutation) · [Basic and Professional example](examples/guarded_non_strict_matched_identity_usage.php)
- One package-wide exception marker: `Exception\PhpPersistenceExceptionInterface`.

The package uses internal helpers in the capability repositories. The [Package Reference](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#35-internal-types-excluded-from-the-public-contract) identifies them and their contract status.

The complete, verified inventory — every constructor, named parameter, default, return type, thrown exception, and behavioral guarantee — is the canonical [PHP_PERSISTENCE_PACKAGE_REFERENCE.md](PHP_PERSISTENCE_PACKAGE_REFERENCE.md). This section is an overview only and is not repeated there in full.

## Critical Runtime Behavior

- **Caller-owned vs. package-owned transactions:** every runner and `moveWithinScope()` participates in an already-active transaction without ever beginning, committing, or finally rolling it back; it owns a transaction only when none was already active. The two transaction runners can opt into replay on that path. Ordering does not enable replay. See [Package Reference §4 and §7](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#4-ownership-vocabulary).
- **Pagination runs the counts and optional data query separately.** With `PdoPaginator`, the caller controls snapshot consistency through its transaction, isolation, and SQL read semantics. A `READ COMMITTED` transaction can observe concurrent commits between statements. In the optional C1 path, the Host delegates one eligible read connection for a single snapshot page and receives its terminal disposition. The optional page read attempt, added in `1.1.0` and not in `1.0.0`, gives one snapshot page on the Host's own eligible PDO without delegation ([§5.3.6](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#536-optional-page-read-attempt)). See [Package Reference §5.3](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#53-pdopaginatorpaginate) and [§5.3.1](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#531-optional-c1-snapshot-pagination).
- **MariaDB `innodb_snapshot_isolation=ON`** can make a raw locking Ordering read fail with driver error `1020` after the server has already rolled back the caller's whole transaction. The Host handles the raw transaction failure. The [optional protected path](docs/guides/USAGE_GUIDE.md#protected-ordering-and-domain-constraints) fences a lost transaction. See [Package Reference §7.3](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#73-mariadb-innodb_snapshot_isolation-hazard).
- Deadlock replay is opt-in, bounded to 3 retries after the initial attempt, and applies only to a package-owned transaction under the exact SQLSTATE `40001`/driver-code `1213` signature.

## Exception and Error Propagation

Every exception the package defines implements `Exception\PhpPersistenceExceptionInterface`, so a consumer can catch all of them with one type. This does not cover every package-owned failure: the deprecated `PdoTransactionAttempt` and `PdoPageReadAttempt` (`DEP-001`, `DEP-003`) keep throwing, for a repeated, reentrant, serialized or restored use, the native `LogicException` they published as those classes' own unconditional behavior; `new PdoSafeMatchedMutationAttempt()`'s narrower default-construction lifecycle refusal (`DEC-048`–`DEC-050`; `DEP-002`) is the same native `LogicException`. Neither is part of the marker's family, and neither is a PHP engine `Error`. `instanceof PhpPersistenceExceptionInterface` identifies the exception family by the thrown object's type, never the origin of a throw: an external `Throwable` that propagates through the package unchanged generally does not implement the marker, but an external object that happens to be of one of the package's own exception types — for example a `TransactionLifecycleException` a Host handler throws from inside a callback — is still an external failure that keeps its identity, including the marker its type carries. A consumer who needs to catch every failure type, package-owned or not, should catch plain `Throwable`. A PDO or callback failure that propagates retains the original exception. Cleanup can suppress secondary failures and an eligible owned deadlock may be recovered by replay. See [Package Reference §6](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#6-exceptions-reference) for the full exception table and the inherited `maatify/exceptions` constructor shape.

## Security and Trust Boundaries

Table and column identifiers passed to `ScopedOrderingConfig` and sort-key identifier paths passed to `SortWhitelist` are validated and quoted, but they are **not** bound as PDO parameters (SQL does not allow binding identifiers) — they must be trusted application constants, never raw user input. Ordering values and pagination filter parameters are bound. Pagination sort keys select validated identifiers from a whitelist and sort directions resolve to enum values. The caller supplies trusted pagination SQL.

## Examples

Runnable [examples](examples/) cover Transaction, Pagination and Ordering on a real MySQL/MariaDB connection. The [opt-in Snapshot example](examples/pagination_snapshot_usage.php) shows a single page with Host-owned connection settlement. See the [C1 contract](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#531-optional-c1-snapshot-pagination) for eligibility and usage. The [Host Snapshot B example](examples/pagination_host_snapshot_usage.php) requires an application-owned PDO and page-plan catalog. The links point to the current source checkout; for how that differs from the installed `1.2.0` package and its `v1.2.0` tag (comment text only), see the [Usage Guide](docs/guides/USAGE_GUIDE.md#published-120-examples-and-the-source-checkout); the comparison with the installed `1.1.0` package and its `v1.1.0` tag is in the [Usage Guide](docs/guides/USAGE_GUIDE.md#published-110-examples-and-the-source-checkout).

## Documentation

- [PHP_PERSISTENCE_PACKAGE_REFERENCE.md](PHP_PERSISTENCE_PACKAGE_REFERENCE.md) — canonical Public Runtime API, behavior, and exception contract.
- [docs/guides/USAGE_GUIDE.md](docs/guides/USAGE_GUIDE.md) — capability map and walkthroughs.
- [examples/](examples/) — standalone and Host-dependent examples.
- [CHANGELOG.md](CHANGELOG.md) · [DEPRECATIONS.md](DEPRECATIONS.md) · [SECURITY.md](SECURITY.md) · [CONTRIBUTING.md](CONTRIBUTING.md)
- [llms.txt](llms.txt) — AI consumer navigation map.
- [docs/architecture/ARCHITECTURE.md](docs/architecture/ARCHITECTURE.md) — design and topology (dated design record).

## Database support

Neither MySQL nor MariaDB has a declared "supported range" today; both are design targets. The Transaction, Pagination, and Ordering capabilities' own tests (not just infrastructure checks) pass against specific named versions — MySQL `8.0.16`, `8.4.13`, `9.7.4`, and MariaDB `10.11.19`, `11.4.13`, `11.8.9`, `12.3.3` — which is "version tested" evidence, narrower than a declared "range verified" claim. See [docs/architecture/DATABASE_SUPPORT_AND_TEST_POLICY.md](docs/architecture/DATABASE_SUPPORT_AND_TEST_POLICY.md) §1 for what each term means and [PHP_PERSISTENCE_PACKAGE_REFERENCE.md §8](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#8-database-engine-support) for the current, verified claim.

## Quality Status

CI requires PHPStan at level `max` with zero errors, PER Coding Style 3.1 checks, Unit and Regression suites on PHP 8.4, 8.5 and 8.6 with latest and lowest compatible dependencies, and real-database Integration, example smoke and consumer verification checks. PHP CS Fixer runs on PHP 8.4 and 8.5; on PHP 8.6 the PER-CS 3.1 verifier is required instead, because the formatter does not support that minor yet. Integration exercises genuine deadlocks, a deterministic concurrent-writer snapshot test, and stale-snapshot concurrency. See [GitHub Actions](https://github.com/Maatify-ltd/php-persistence/actions/workflows/ci.yml) for results by commit and [CI and Integration](docs/architecture/CI_AND_INTEGRATION.md) for the matrix.

## Development and Testing

```bash
composer analyse        # PHPStan level max
composer format:check   # PER-CS 3.1, non-mutating
composer test:unit      # no Docker needed
composer test:regression
composer test:integration   # needs Docker; starts a disposable MySQL/MariaDB service
composer examples:smoke     # needs Docker; runs standalone examples against a real engine
```

See [docs/architecture/QUALITY_TOOLING.md](docs/architecture/QUALITY_TOOLING.md), [docs/architecture/CI_AND_INTEGRATION.md](docs/architecture/CI_AND_INTEGRATION.md), and [CONTRIBUTING.md](CONTRIBUTING.md) for the full local-verification contract.

## License

This package is proprietary. Under the terms on this branch, obtain written
authorization from Maatify Ltd. before use, subject to the exceptions in
[LICENSE](LICENSE). Request a free written license from [support@maatify.dev](mailto:support@maatify.dev).
Include your organization name, if applicable, and an email address for
security advisories and critical update notices. Maatify Ltd. uses these details
to administer licenses and send those notices. Published versions carry their
own license file.

## 👤 Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
