# Usage Guide

Consumer-facing integration guidance for `maatify/php-persistence`. This guide explains how to use the three capabilities; it does not define a technical contract of its own — every normative rule here is a presentation of what [PHP_PERSISTENCE_PACKAGE_REFERENCE.md](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md) already defines. Where the two disagree, the Package Reference governs.

This guide covers Stable `1.2.0`, published on 2026-12-11. [Install the exact version](../../README.md#installation) or [verify an exact source checkout](#verify-an-exact-source-checkout-in-a-clean-consumer). Entries marked **Added in 1.2.0** are not in `1.1.0`; for `1.1.0` use the [published 1.1.0 reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.1.0/PHP_PERSISTENCE_PACKAGE_REFERENCE.md). The [RC.2 quickstart](#run-the-published-rc2-examples-from-a-clean-install) applies to that earlier version.

## Before you start

- You create and own the `PDO` connection and control its attributes and session and server defaults. Optional B applies an isolation setting for the next transaction when you explicitly start it through the checkout.
- Every capability is independent to use: you may use only Transaction, only Pagination, or only Ordering. Internally, `Ordering → Transaction` (Ordering reuses the Transaction capability's runner and savepoint helper); `Pagination` depends on neither.
- **Non-goals:** no connection factory, no schema/migration tool, no ORM, no HTTP/host logic, no operational reporting API (see [Package Reference §1](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#1-purpose-and-boundaries)). Do not look in `tests/` or `src/` for usage guidance — this guide and [examples/](../../examples/) are the supported consumer path.
- Every database version claim in this guide is the same narrow claim the README and Package Reference make: "version tested" on named MySQL/MariaDB versions, not a declared supported range.

## Capability map

| Capability | Primary call | Walkthrough | Example |
|---|---|---|---|
| Transaction | `PdoTransactionRunner::run()` / `PdoSavepointTransactionRunner::run()` | [§1](#1-transaction) | [examples/transaction_basic_usage.php](../../examples/transaction_basic_usage.php) |
| Transaction · Optional protected Host write checkout | `PdoProtectedTransactionCheckout::attachExclusive()` then `begin()` and `runRegisteredCommand()` | [Protected Host write checkout](#optional-protected-host-write-checkout) | [examples/ordering_protected_usage.php](../../examples/ordering_protected_usage.php) |
| Transaction · Optional verified checkout | `PdoVerifiedTransactionCheckout::attachExclusive()` then `runOwned()` or `beginHost()` and `runInHost()` | [Verified checkout](#optional-verified-checkout-c2) | [examples/verified_transaction_usage.php](../../examples/verified_transaction_usage.php) |
| Transaction · Optional transaction attempt (**Added in 1.1.0**; replacement class **Added in 1.2.0**) | `new PdoOneShotTransactionAttempt()` then `run()` or `runWithDecision()` | [Transaction attempt](#optional-transaction-attempt) | [examples/transaction_attempt_usage.php](../../examples/transaction_attempt_usage.php) |
| Transaction · Safe matched mutation | `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` (**Added in 1.2.0**; `new PdoSafeMatchedMutationAttempt()` is the published default) then `run()` with explicit ownership | [Safe matched mutation](#safe-matched-mutation) | [examples/safe_matched_mutation_usage.php](../../examples/safe_matched_mutation_usage.php) |
| Transaction · Matched mutation by identity (**Added in 1.1.0**; the factory used in the current example is **Added in 1.2.0**) | `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` then `runByIdentity()` with a reusable `SafeMatchedIdentityMutationPlan` | [Matched mutation by identity](#matched-mutation-by-identity) | [examples/safe_matched_identity_usage.php](../../examples/safe_matched_identity_usage.php) |
| Transaction · Guarded non-strict identity (**Added in 1.2.0**) | `PdoSafeMatchedMutationAttempt::withGuardedNonStrict()` then `runByIdentity()` | [Guarded non-strict](#guarded-non-strict-matched-identity) | [Basic and Professional example](../../examples/guarded_non_strict_matched_identity_usage.php) |
| Transaction · Bound matched identity, Basic (**Added in 1.2.0**) | `PdoMatchedMutationOwner::strictIdentity($pdo)` once, then `newAttempt()->runByIdentity()` (or `runByIntegerLookup()` for an untrusted integer id) per operation | [Bound matched identity](#bound-matched-identity-basic) | [examples/bound_matched_identity_usage.php](../../examples/bound_matched_identity_usage.php) |
| Transaction · Resource scopes and composite stop (**Added in 1.2.0**) | `$owner->scope(...)` with `hostWork()` and `stopAfterCompositeFailure()` inside | [Resource scopes](#holding-a-host-resource-across-operations-resource-scopes) | [examples/composite_resource_scope_usage.php](../../examples/composite_resource_scope_usage.php) |
| Transaction · Bound matched root with children (**Added in 1.2.0**) | `$owner->newTransaction()->run(...)` with `newAttempt()` children inside | [Root and children](#several-mutations-in-one-transaction-root-and-children) | [examples/bound_matched_transaction_usage.php](../../examples/bound_matched_transaction_usage.php) |
| Pagination | `PdoPaginator::paginate()` | [§2](#2-pagination) | [examples/pagination_basic_usage.php](../../examples/pagination_basic_usage.php) |
| Pagination · Optional static composite sort | `PdoPaginator::paginateWithStaticSort()` | [Static composite sorting](#optional-static-composite-sorting) | [examples/pagination_static_sort_usage.php](../../examples/pagination_static_sort_usage.php) |
| Pagination · Optional dynamic sort | `PdoPaginator::paginateWithDynamicSort()` | [Dynamic sorting](#optional-dynamic-sorting) | [examples/pagination_dynamic_sort_usage.php](../../examples/pagination_dynamic_sort_usage.php) |
| Pagination · Optional page read attempt (**Added in 1.1.0**; replacement class **Added in 1.2.0**) | `new PdoOneShotPageReadAttempt()` then `run()` | [Page read attempt](#optional-page-read-attempt) | [examples/pagination_page_read_usage.php](../../examples/pagination_page_read_usage.php) |
| Pagination · Optional delegated snapshot (C1) | `PdoSnapshotPaginator::forExclusiveRead()` then `paginate()` | [C1 snapshot pagination](#optional-c1-snapshot-pagination) | [examples/pagination_snapshot_usage.php](../../examples/pagination_snapshot_usage.php) |
| Pagination · Optional Host transaction snapshot (B) | `PdoHostSnapshotSource::attachExclusive()` then `PdoHostSnapshotPaginator::paginate()` with an authorized page attempt | [B pagination in a Host transaction](#optional-b-pagination-in-a-host-transaction) | [Host integration example](../../examples/pagination_host_snapshot_usage.php) |
| Pagination · Optional forward-only Keyset | `PdoKeysetPaginator::paginate()` | [Forward-only Keyset pagination](#optional-forward-only-keyset-pagination) | [examples/pagination_keyset_usage.php](../../examples/pagination_keyset_usage.php) |
| Ordering | `ScopedOrderingManager::moveWithinScope()` (and the next-position reads) | [§3](#3-ordering) | [examples/ordering_basic_usage.php](../../examples/ordering_basic_usage.php) |
| Ordering · Protected scope lock and next position | `ProtectedScopedOrderingManager::getNextPositionForUpdate()` and `moveWithinScope()` on a protected checkout | [Protected Ordering and domain constraints](#protected-ordering-and-domain-constraints) | [examples/ordering_protected_usage.php](../../examples/ordering_protected_usage.php) (not in `1.1.0`; in the `1.2.0` artifact) |
| Ordering · Optional protected UNIQUE-safe lists (B1) | `ProtectedScopedOrderingManager::getNextUniquePositionForAppend()`, `moveUniqueWithinScope()`, or `deleteUniqueWithinScope()` | [Protected UNIQUE-safe Ordering B1](#protected-unique-safe-ordering-b1) | [examples/ordering_unique_usage.php](../../examples/ordering_unique_usage.php) |

The example links in this map are to the **current source checkout**. They are not all the bytes of the published `1.1.0` package: `transaction_attempt_usage.php`, `pagination_page_read_usage.php`, `safe_matched_identity_usage.php` and `safe_matched_mutation_usage.php` were changed to use the one-shot facades and `withLifecycleFailures()`, runtime APIs added in `1.2.0` and not in `1.1.0`; the guarded non-strict and bound-matched-family examples are new in `1.2.0` and do not exist in `1.1.0` at all; the other changed example files were improved after the tag without changing the runtime API they use, and the Host Snapshot B example file is unchanged. See [Published `1.1.0` examples and the source checkout](#published-110-examples-and-the-source-checkout). Against the published `1.2.0` package the difference is only comment text, described in [Published 1.2.0 examples and the source checkout](#published-120-examples-and-the-source-checkout).

## Published 1.1.0 examples and the source checkout

The immutable tag [`v1.1.0`](https://github.com/Maatify-ltd/php-persistence/tree/v1.1.0/examples) and the installed `1.1.0` package contain the examples as they were released. Compared with that tag, the current source checkout:

- adds `examples/ordering_protected_usage.php` (traditional protected Ordering with a registered parent lock). It does not exist in `1.1.0`;
- extends `ordering_basic_usage.php` (preview and existence reads), `ordering_unique_usage.php` (a Scoped playlist flow beside the Global list) and `verified_transaction_usage.php` without changing the runtime API they use, which is unchanged from `1.1.0`;
- changes `transaction_attempt_usage.php`, `pagination_page_read_usage.php`, `safe_matched_identity_usage.php` (binary and unsigned identities) and `safe_matched_mutation_usage.php` to use the one-shot facades and `PdoSafeMatchedMutationAttempt::withLifecycleFailures()`, runtime APIs added in `1.2.0` and not in `1.1.0`;
- changes how the updated standalone examples clean up their fixtures and dispose of a checkout, so that a secondary failure never replaces the first one, and the shared `_bootstrap.php` with it. The Host Snapshot B example file is unchanged and is verified separately, loaded by a Consumer Verification harness scenario.

The `guarded_non_strict_matched_identity_usage.php`, `bound_matched_identity_usage.php`, `bound_matched_transaction_usage.php` and `composite_resource_scope_usage.php` examples are new in `1.2.0`; none of the four exists in `1.1.0` at all. To follow the published bytes, use the files of the installed `1.1.0` package or of the `v1.1.0` tag; to follow the current examples, use the source checkout. Copy an example together with the `_bootstrap.php` of the same version, never one from the other.

## Published 1.2.0 examples and the source checkout

The immutable tag [`v1.2.0`](https://github.com/Maatify-ltd/php-persistence/tree/v1.2.0/examples) and the installed `1.2.0` package contain the examples and the shared `_bootstrap.php` as they were released, and were the examples of the qualified source tree. After publication, the post-publication reconciliation changed only the DocBlock text of `safe_matched_identity_usage.php` and `safe_matched_mutation_usage.php`, which no longer describe the `1.2.0` package as pending publication. It changed no executable line of any example, and the other example files and `_bootstrap.php` have the bytes of the tag. A later change to the source checkout is visible by comparing it with the tag.

## Run the examples from a 1.2.0 install

After [installing the exact version](../../README.md#installation), choose a standalone example that exists in the installed package: every example of the capability map except the Host-dependent [Host Snapshot B example](#load-the-host-snapshot-b-example-from-a-120-install) below. `ordering_protected_usage.php` is in the `1.2.0` package though it was never in `1.1.0`. The page read, transaction attempt and matched identity examples are **Added in 1.1.0**; the guarded non-strict identity, bound matched identity, resource scopes and bound matched root examples are **Added in 1.2.0**. None are in `1.0.0`. Create an `examples/` directory in your Composer project and copy that file and `_bootstrap.php` from `vendor/maatify/php-persistence/examples/`. Run the copied file with PHP from your project root so it loads your Composer autoloader. Use a disposable InnoDB database with the connection variables and privileges in the example setup below. The B1 example also requires `DELETE`.

### Load the Host Snapshot B example from a 1.2.0 install

Load the [Host Snapshot B example](../../examples/pagination_host_snapshot_usage.php) within an application that has loaded its production Composer autoloader. Use the [Host B walkthrough](#optional-b-pagination-in-a-host-transaction) to attach an eligible idle `pdo_mysql` connection exclusively to a source with a registered InnoDB page plan. Call `Maatify\PhpPersistence\Examples\readHostSnapshotPage()` with that source, the registered plan ID, its bindings, and a page request. The example depends on those application objects and is outside standalone smoke execution; the Consumer Verification Harness loads this exact file inside a Composer consumer and runs it against a real database. The Host accesses the delegated connection only through its source and checkout. The example discards the source when a normal commit leaves reuse unconfirmed. On failure it attempts to discard the source and rethrows the original failure. After discard or a thrown failure, drop all retained references to the original PDO and keep it out of circulation even if discard could not complete. A returned page does not authorize direct reuse of that PDO.

## Run the published RC.2 examples from a clean install

Use PHP `^8.4` with `pdo_mysql`, Composer, and an empty disposable MySQL or MariaDB database with InnoDB. Give the example account `CREATE`, `DROP`, `SELECT`, `INSERT`, and `UPDATE` on that database. The scripts create and remove their own tables.

```bash
mkdir persistence-rc2-quickstart
cd persistence-rc2-quickstart
cat > composer.json <<'JSON'
{
  "require": {
    "php": "^8.4",
    "ext-pdo_mysql": "*",
    "maatify/php-persistence": "1.0.0-rc.2"
  }
}
JSON
composer install --no-dev --prefer-dist
composer check-platform-reqs --no-dev
mkdir examples
cp vendor/maatify/php-persistence/examples/_bootstrap.php examples/
for example in transaction_basic_usage pagination_basic_usage ordering_basic_usage; do
    cp "vendor/maatify/php-persistence/examples/$example.php" examples/
done
```

Set `PHP_PERSISTENCE_IT_HOST`, `PHP_PERSISTENCE_IT_PORT`, `PHP_PERSISTENCE_IT_DATABASE`, `PHP_PERSISTENCE_IT_USER`, and `PHP_PERSISTENCE_IT_PASSWORD` in the shell's environment to the disposable database credentials. The copied examples load this project's `vendor/autoload.php`.

```bash
php examples/transaction_basic_usage.php
php examples/pagination_basic_usage.php
php examples/ordering_basic_usage.php
```

Each command ends with `OK`. Transaction commits invoice 1 and rolls back the second insert. Pagination shows page 2 with 15 of 25 rows matching and a maximum of 10 rows per page. Ordering appends at position 4 in the seeded scope, moves row 3 to the first position, and verifies an outer rollback. Discard the disposable database when finished.

RC.2 contains the three Basic examples. See the archived [RC.2 Package Reference](https://github.com/Maatify-ltd/php-persistence/blob/v1.0.0-rc.2/PHP_PERSISTENCE_PACKAGE_REFERENCE.md) for that version's public contract.

## Verify an exact source checkout in a clean consumer

From a repository checkout at the exact committed source to verify, compare the printed commit and tree against the intended GitHub `main` or PR HEAD. The candidate is installed by the repository harness in separate Composer roots with production dependencies and autoloading.

```bash
git rev-parse HEAD 'HEAD^{tree}'
PP_DB_CELL=mysql-8.4.13 composer test:consumer
PP_DB_CELL=mariadb-11.8.9 composer test:consumer
```

Each command provisions two disposable services for that engine. Look for `CONSUMER-ARCHIVE` with the commit, tree and archive SHA-256, `CONSUMER-INSTALL` for both scenarios and `CONSUMER VERIFICATION OK (two clean lifecycles)`. See [consumer verification](CONSUMER_VERIFICATION.md) for prerequisites and what the checks establish.

### Run examples from the repository checkout

With the checkout's Composer dependencies installed and Docker running, `composer examples:smoke` provisions a disposable database and runs the standalone examples. To run a standalone example manually, use the disposable database variables above and run the script from the repository root. For Host Snapshot B, follow the [application integration instructions](#run-the-examples-from-a-120-install) above.

---

## 1. Transaction

**Fit:** you have a block of PDO statements that must either all succeed or all fail together, and you may or may not already be inside a transaction (for example, this code is called both standalone and from inside a larger unit of work).

**Requirements:** a `PDO` connection with `PDO::ATTR_ERRMODE = PDO::ERRMODE_EXCEPTION` recommended (so statement failures surface as exceptions your callback can let propagate).

**Non-goals:** the runner does not retry a caller-owned transaction, does not retry anything other than the exact deadlock signature it documents, and does not inspect or change isolation level/autocommit.

**Inputs:** a `PDO` connection, an optional deadlock-retry limit (`0`–`3`, default `0`), and a `callable(): TResult` callback.
**Outputs:** the callback's return value, or the callback's original `Throwable` rethrown unchanged.
**Boundary:** the runner never begins/commits/rolls back a transaction it did not itself begin.

The callback owns its PDO statements. Check failure return values from those statements and throw from the callback so an owned transaction follows the rollback path.

### Walkthrough: `Input → Public Call → Result → Boundary`

```php
<?php

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;

// Input: a PDO connection the host already owns, and a unit of work.
$runner = new PdoTransactionRunner($pdo);

try {
    // Public Call: run() decides ownership for you.
    $invoiceId = $runner->run(function () use ($pdo): int {
        $statement = $pdo->prepare('INSERT INTO invoices (total_cents) VALUES (:total)');
        if ($statement === false || !$statement->execute(['total' => 1999])) {
            throw new RuntimeException('Could not insert the invoice.');
        }

        $id = $pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Could not read the new invoice ID.');
        }

        return (int) $id;
    });
    // Result: the callback value. If run() began the transaction, it committed
    // before returning. Otherwise, the caller still decides whether to commit.
} catch (TransactionExecutionException $e) {
    // Boundary: BEGIN/COMMIT returned false instead of throwing, or a transaction-
    // control statement failed. A BEGIN failure prevents the callback from
    // running. An owned COMMIT failure triggers a best-effort rollback.
    throw $e;
} catch (\Throwable $e) {
    // Boundary: the callback's own failure, rethrown unchanged after a best-effort
    // rollback (only when this call owned the transaction).
    throw $e;
}
```

Use `PdoSavepointTransactionRunner` instead of `PdoTransactionRunner` when the same code is also called from inside a larger caller-owned transaction and you need operation-local, best-effort rollback while the caller’s transaction remains active. See [Package Reference §5.1–§5.2 and §7](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#5-behavior-contracts) for the full ownership and deadlock-replay rules, including why replay only ever applies to a package-owned transaction.

### Optional protected Host write checkout

Use a protected checkout when the Host needs to keep transaction control while routing access to one delegated write connection through registered commands. For example, an invoice service can register an `invoice.updateStatus` command with parameters `id` and `status`.

1. Build a `ProtectedTransactionCommandCatalog` from trusted `ProtectedTransactionCommandPlan` entries. Delegate an eligible idle PDO through `PdoProtectedTransactionCheckout::attachExclusive($pdo, $catalog)` and keep raw aliases out of use.
2. Call `$checkout->begin()`. Execute the registered operation through `$checkout->runRegisteredCommand('invoice.updateStatus', ['id' => $invoiceId, 'status' => $status])`. Check the affected-row result against the Host's business rule. For guarded Ordering within the same transaction, use the [protected Ordering path](#protected-ordering-and-domain-constraints).
3. Inspect `settlement()` after an error. A `null` settlement means the checkout has yet to record a terminal outcome. The Host ends a confirmed active transaction with `commit()` or `rollBack()` before any handoff. Read the terminal settlement after attempting to end it. On `Reusable`, retrieve the same connection once with `returnForHost()`. On `DiscardRequired`, stop issuing SQL, call `discardForHost()`, and reconcile any uncertain database effect before deciding whether to repeat the work.

See the [protected Host write contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#521-optional-protected-host-write-transaction) for PDO eligibility, failure reasons and handoff.

### Optional verified checkout (C2)

Use Verified Checkout when your callback needs to choose whether to keep or undo provisional InnoDB writes and you need confirmation of the required transaction or savepoint control before receiving its payload.

The Host supplies an idle, non-persistent `PDO` or `Pdo\Mysql` connection from `pdo_mysql` with native prepares, exception mode, the default statement class and autocommit enabled. Disable multi-statements at construction and clear any pending transaction settings or resources before attachment. Reserve the connection for this checkout throughout the delegation, including when it comes from a pool. Prevent raw alias use, reconnect and multiplexing. Supply a trusted command catalog whose SQL, including triggers and routines, preserves the transaction.

#### Walkthrough — Input → Public Call → Result → Boundary

1. **Input** — Register each transaction-preserving command in a `ProtectedTransactionCommandCatalog` and pass the catalog and PDO to `PdoVerifiedTransactionCheckout::attachExclusive()`. The callback receives a `VerifiedTransactionCommandsInterface` grant. Use its `runRegisteredCommand()` with an ID and matching named bindings, then return `VerifiedTransactionDecisionCommand::apply($payload)` or `VerifiedTransactionDecisionCommand::discard($payload)`. Both decisions accept `false` or `null` as payload.
2. **Public call** — In **Owned** mode, call `runOwned($operation)`. The checkout starts and ends the transaction. In **Host** mode, call `beginHost()`, optionally run registered Host commands, and call `runInHost($operation)` for one savepoint-scoped operation. The Host can continue with registered commands after a confirmed operation and chooses the outer `commit()` or `rollBack()`.
3. **Result** — In Owned mode, the payload follows a confirmed commit or rollback and an idle-session check. In Host mode, Apply records `PendingHost` after savepoint release and confirmed continuity. Discard records `LocalUndone` once rollback to the savepoint is acknowledged. Returning the Discard payload also requires acknowledged release and confirmed continuity. Read `settlement()` after return or exception for the operation outcome, transaction outcome and PDO disposition. A later Host end preserves the operation outcome. The settlement's JSON projection preserves null fields and uses [stable uppercase codes](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#36-settlement-enum-json-codes).
4. **Boundary** — An exception escaping the callback keeps its identity. An uncertain control result suppresses the payload. A lost end reply leaves the transaction outcome `Unknown` and the connection `DiscardRequired`. A failed final connection check can require discard even when the database outcome is known. Return the original PDO once with `returnForHost()` after `Reusable` or an untouched `Unchanged` cancellation. For `DiscardRequired`, retire it with `discardForHost()` and reconcile any uncertain database effect before deciding whether to repeat work. The checkout performs no replay. Its guarantees cover eligible transactional effects under exclusive delegation.

Run `php examples/verified_transaction_usage.php` from the project root with the disposable database settings above. The example covers Owned Apply and Discard, Host Discard followed by an outer commit, and settlement after a callback throws. See the [runnable example](../../examples/verified_transaction_usage.php) and the [complete Verified Checkout contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#522-optional-verified-apply-and-discard).

---

### Optional transaction attempt

**Added in `1.1.0`.** This capability is new in Stable `1.1.0` and is not part of `1.0.0`.

Use the transaction attempt when the application already holds one Host PDO and wants a write committed, or kept in its own transaction, with a receipt instead of local transaction code. It needs no checkout or factory change. The PDO must be exactly `PDO` or `Pdo\Mysql`, non-persistent, in exception mode, with the default statement class.

1. **Input** — A callback with transactional work only: no DDL or other implicit commit, never ending the transaction or touching the attempt's own savepoints, and no open cursor when it returns.
2. **Public Call** — Keep the attempt in a variable so its receipt survives a throw: `$attempt = new PdoOneShotTransactionAttempt(); $result = $attempt->run($pdo, $callback);` returns the callback result unchanged (on an idle session with server autocommit the attempt commits; inside your own transaction the work stays pending for your commit, see step 3), even `false`, `null` or an object. After a return or a throw, read `$attempt->settlement()` before any further SQL on that PDO. To choose, return `TransactionDecisionCommand::apply($payload)` or `TransactionDecisionCommand::discard($payload)` from a callback passed to `runWithDecision()`; any other value fails and nothing is committed.
3. **Result** — On an idle session with server autocommit the attempt owns the transaction and ends it explicitly without chain or release. Inside your own transaction it works behind an operation savepoint: apply leaves the work pending for your commit, and discard undoes only this operation once the undo and the savepoint release are acknowledged and the session is confirmed to continue. After a failure that the receipt does not confirm, or when the receipt shows the transaction `Lost` or `Unknown` (a deadlock can end the whole Host transaction), do not assume your earlier writes survived or were rolled back: follow `hostAction` and the receipt.
4. **Boundary** — On an exception the original throwable escapes. Keep every attempt so you can read `settlement()`, and apply `hostAction` before any further SQL on that PDO, then rethrow the original failure. `None` needs nothing more. `ResolveHostScope` means the attempt observed the same session, so resolve your own transaction scope first. `StopAndReconcileConnection` means send no further SQL, including cleanup or DDL, on that PDO; reconcile or retire it. Separately authorized work on a different resource may use another connection, but never end, roll back or compensate the uncertain original transaction or its locks from a replacement session. Never replay the work automatically. An idle session with server autocommit off is refused. Create a fresh attempt for each operation: a second or reentrant call, or serialization, throws `TransactionLifecycleException` before any I/O and never replaces the receipt.

**Migration (Added in 1.2.0).** `PdoOneShotTransactionAttempt` replaces the deprecated `PdoTransactionAttempt`. It has the same methods, results, receipt and behavior. Change `new PdoTransactionAttempt()` to `new PdoOneShotTransactionAttempt()`, and a `catch (LogicException)` for a repeated or serialized use to `catch (TransactionLifecycleException)` (or `PhpPersistenceExceptionInterface`). The old class keeps working unchanged until an Owner-approved removal; see [DEPRECATIONS.md](../../DEPRECATIONS.md).

See the [contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#524-optional-transaction-attempt) and the [runnable example](../../examples/transaction_attempt_usage.php). It runs `run()`, an explicit `Apply` with its payload, a `Discard` in an owned transaction, and a `Discard` inside a Host transaction that undoes only the attempt's own row while the Host's earlier row stays pending until the Host commits, and it observes each result from a second connection.

### Safe matched mutation

Use `PdoSafeMatchedMutationAttempt` when an UPDATE must report a matching target, including a row whose value already equals the requested value. Supply a reviewed permanent InnoDB table, a positive single-column unique integer key, and approved writable columns. Prepare the PDO with the [required connection settings](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#523-safe-matched-mutation). The Host owns the schema, authorization and application validation.

1. **Input** — Construct `SafeMatchedMutationPlan($schema, $table, $keyColumn, $writableColumns)` and a new attempt with `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` (Added in 1.2.0; `new PdoSafeMatchedMutationAttempt()` is the published default, deprecated for new code, see [lifecycle refusals](#matched-mutation-lifecycle-refusals)). Supply the key and a non-empty map of approved column names to values.
2. **Public call** — Call `run($pdo, $plan, $key, $assignments, $ownership)`. Choose `MatchedMutationOwnershipEnum::Owned` on an idle autocommit-enabled PDO to authorize a full transaction. Choose `MatchedMutationOwnershipEnum::JoinHost` inside your own active transaction. The library uses a savepoint and leaves the outer end to you.
3. **Result** — `true` means the target matched and the UPDATE was accepted, including an unchanged value. `false` follows a successful empty read with verified settlement. A JoinHost write remains pending until its caller ends the transaction.
4. **Boundary** — Read `settlement()` after return or exception and before issuing more SQL. In PHP, `MatchedMutationDispositionEnum::DiscardRequired` requires isolating the PDO and its aliases. Stop using them for outer rollback, named-lock release or fallback. `MatchedMutationDispositionEnum::NoAccess` grants no authority to use the PDO. These cases have the backed values `DISCARD_REQUIRED` and `NO_ACCESS`, which also appear in settlement JSON. Create a fresh attempt for each operation; the receipt and its disposition describe only the first invocation and the PDO it used, so a refused repeated call (possibly with another PDO) gives no authority over that PDO. See the [runnable example](../../examples/safe_matched_mutation_usage.php) and the [full settlement contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#523-safe-matched-mutation).

An adapter that translates a duplicate-key error should read the recorded failure stage and the driver diagnostics captured before cleanup. For example, require the PHP case `MatchedMutationFailureStageEnum::Update` (backed value and JSON code `UPDATE`), SQLSTATE `23000` and driver code `1062` before applying your domain rule. A warning handler can throw a `PDOException` itself. For named locks and outer transaction ownership, follow the verified consumer workflow. [Consumer verification](CONSUMER_VERIFICATION.md)

### Matched mutation by identity

**Added in `1.1.0`.** This capability is new in Stable `1.1.0` and is not part of `1.0.0`.

Use it when the row to update is identified by a unique key that is not one positive integer: a code or UUID, a binary key, a large integer or a composite such as tenant and code. You register the trusted target once and then pass only the identity and the changed values. No surrogate-key lookup, savepoint or claim code is yours to write.

1. **Input** — Declare the identity columns and their domains once: `new SafeMatchedIdentityMutationPlan(schema: …, table: …, keyColumns: ['tenant_id' => MatchedMutationIdentityDomain::integer(0, '18446744073709551615'), 'code' => MatchedMutationIdentityDomain::text()], writableColumns: […])`. Use `integer(min, max)`, `text()` or `binary()` to describe what your reviewed schema really has. Use trusted names from code or configuration, never request fields. The Host owns the schema, a complete unique key over exactly those NOT NULL columns, the values' encoding and authorization.
2. **Public call** — Keep the attempt in a variable so that you can read its receipt afterwards: `$attempt = PdoSafeMatchedMutationAttempt::withLifecycleFailures(); $attempt->runByIdentity($pdo, $plan, $identity, $assignments);`. Pass a scalar for a one-column plan or the exact `column => value` map for any plan, in any order. Omit the ownership to let the call choose from the proven state: an idle session with autocommit is Owned, and an active transaction of yours is JoinHost. Pass `MatchedMutationOwnershipEnum::Owned` or `JoinHost` to require one, and a mismatch is refused, never retried as the other.
3. **Result** — `true` means the identity matched and the UPDATE was accepted, including an unchanged value. In Owned it is committed. **In JoinHost it is pending in your transaction until you end it; it is not durable yet.** `false` means the identity was absent at the locked read, with confirmed settlement.
4. **Boundary** — After every return or throw, read `$attempt->settlement()` before any other SQL on that PDO. `IdleConfirmed`: nothing is pending. `HostActiveConfirmed`: your transaction is active and you decide how to end it. `NoAccess`: this attempt was refused and started nothing. It grants no authority to continue, retry or fall back, and the PDO may already be claimed or retired, so rely on your own independent authority over the connection. `DiscardRequired`, or no receipt: stop every alias of the PDO, reconcile the database outcome and do not run outer cleanup on it; nothing about this receipt permits further SQL on that PDO. The original driver exception is never replaced, and you must not swallow it or run cleanup before you have read the receipt. Build the PDO as an eligible connection at construction (`Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`, non-persistent, default statement class): the library cannot change these afterwards. Do not wrap the call in a runner that sends outer cleanup after a retirement. The receipt belongs only to this first invocation and its PDO: a refused repeated or reentrant call, a clone or a restored receipt on another PDO takes nothing from it.

The call works on every native or emulated and buffered or unbuffered PDO of the supported kind. A text identity follows your column's own collation, so a case-insensitive column treats `abc` and `ABC` as one identity. The library does not inspect or certify your schema: you guarantee the column types, the complete unique key and the collation. It refuses before any UPDATE only the contradictions the locked read can show, such as a second row, a different integer or different bytes, or a text value that comes back as a number. A declared domain that contradicts the real column without such a symptom (for example a numeric column declared as text while `PDO::ATTR_STRINGIFY_FETCHES` returns strings) is not detected. The [runnable example](../../examples/safe_matched_identity_usage.php) also matches a binary identity that contains NUL and non-text bytes next to a key that differs only by a trailing NUL, and an unsigned `BIGINT` above `PHP_INT_MAX` given as a decimal string next to its neighbour below it. See that example and the [full contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#safe-matched-mutation-by-complete-unique-identity).

---

### Matched mutation lifecycle refusals

**Added in `1.2.0`.** This capability is new in Stable `1.2.0` and is not part of `1.1.0`.

A matched mutation attempt serves one call of either entry point. Create each attempt with `PdoSafeMatchedMutationAttempt::withLifecycleFailures()` to get a package exception for misuse: a second or reentrant call, through `run()` or `runByIdentity()`, throws `TransactionLifecycleException` before any validation, claim or SQL. The first receipt and the first failure stay unchanged, and the refusal grants no authority over any PDO. Catch it with `catch (TransactionLifecycleException)`. `catch (PhpPersistenceExceptionInterface)` is broader and also catches ineligibility and execution failures. A genuine external `Throwable` still escapes unchanged, even when it is itself a `TransactionLifecycleException`.

The published `new PdoSafeMatchedMutationAttempt()` still throws `LogicException` for the same misuse, so existing handlers keep working. Its default construction is deprecated ([DEP-002](../../DEPRECATIONS.md)), with no runtime warning and no removal in a minor or patch release. Migrate by changing the construction and the lifecycle `catch`; the class, methods, results and receipts are the same. `withGuardedNonStrict()` already uses the new refusal. See the [contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#matched-mutation-lifecycle-refusals) and the [Basic runnable example](../../examples/safe_matched_identity_usage.php).

### Guarded non-strict matched identity

**Added in `1.2.0`.** This capability is new in Stable `1.2.0` and is not part of `1.1.0`.

Use this only when you deliberately accept the [diagnostic-count contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#guarded-non-strict-matched-identity-mutation). Keep the same schema, domain, authorization, connection and ownership prerequisites as matched identity. This does not make non-strict storage lossless or equivalent to strict mode.

1. **Input / Basic** — register `$newAttempt = PdoSafeMatchedMutationAttempt::withGuardedNonStrict(...);` once, then create `$attempt = $newAttempt();` per operation. Call the unchanged `runByIdentity()` with your reviewed plan and assignments; omitted ownership selects the proven eligible state.
2. **Result** — read `$attempt->settlement()` immediately after return or exception, before any other SQL. With confirmed Owned settlement, a matching write is durable; a confirmed no-match is false. No receipt, `NoAccess` or `DiscardRequired` authorizes generic cleanup, retry or outer transaction control. The receipt covers only this invocation and its PDO, never a later refused call on another PDO.
3. **Professional** — use a fresh factory attempt with explicit `MatchedMutationOwnershipEnum::JoinHost` on your eligible active transaction. A successful write stays pending. A library-detected diagnostic refusal uses the existing execution exception; a first genuine driver/Host Throwable escapes unchanged. A counted diagnostic can produce a confirmed local undo while preserving prior Host work; only the continuing Host disposition lets its owner proceed. An uncertain outcome requires isolating all aliases, without blind outer rollback.
4. **Limits** — counted legitimate rounding with `sql_notes=1` fails too. `sql_notes=0` can hide notes; zero is not a lossless-data guarantee. The library never changes either setting. Strict sessions and no-match paths have no added diagnostic SQL; default attempts and the legacy `run()` keep their strict-only admission.

The [runnable Basic and Professional example](../../examples/guarded_non_strict_matched_identity_usage.php) creates its own disposable fixture connection, shows a durable Basic write, a pending Host write, and counted rounding with confirmed local undo. Its Host selects the fixture mode; your application need not change its mode to use this API. This example, added in `1.2.0`, is part of the `1.2.0` package and absent from `1.1.0`; use the source checkout or the installed `1.2.0` package.

### Bound matched identity, Basic

**Added in `1.2.0`.** This capability is new in Stable `1.2.0` and is not part of `1.1.0`.

**Fit:** you compose several matched identity updates on one connection and want one record of who may use it, so a stopped operation is never followed by cleanup or reuse. Added in `1.2.0`: part of the `1.2.0` package, absent from tagged `1.1.0`. The standalone `PdoSafeMatchedMutationAttempt` above needs no owner and stays supported.

1. **Compose once** — `$owner = PdoMatchedMutationOwner::strictIdentity($pdo)` (or `guardedNonStrictIdentity($pdo)` for the guarded non-strict profile) for the exact PDO your repositories use, and one reusable `SafeMatchedIdentityMutationPlan`. Registration sends no SQL and changes no setting; you keep the connection, its serialized use and its disposal.
2. **Per operation** — `$attempt = $owner->newAttempt(); $matched = $attempt->runByIdentity($pdo, $plan, $identity, $assignments);`. Pass the same PDO you registered; another object is refused before any I/O. Outside a root, a true result is an accepted UPDATE of the matched row, including a no-op, after the confirmed commit; false is a confirmed absence. Inside a root callback the same call is a child and true is pending, see the root section below.
3. **Result** — read `$attempt->settlement()` right after the call, before any other SQL, even after an exception. For a standalone attempt (outside every scope and root), `IdleConfirmed` hands the connection back to the owner for the next attempt; under a Basic resource scope it hands only its operation lease back and the scope keeps holding the connection (a child's receipt is `HostActiveConfirmed` when its local window ended with the Host transaction confirmed active, `NoAccess` for its own known refusal and `DiscardRequired` for any uncertain outcome; see below). `NoAccess` means this attempt admitted no workload and its receipt grants no new authority and no clearance; it is not a history of claims and does not prove that the connection is free of other claims, since a lease of this attempt may have been taken and returned after a known refusal. `DiscardRequired` means the connection is retired (or this owner lost its authority): `$owner->isStopped()` turns true, no new attempt or owner can use it, and you stop every alias and dispose of it through its real owner. `isStopped()` being false never grants clearance. None of these authorizes outer cleanup, retry or replay.
4. **Limits** — Outside a root, Owned only: an explicit `JoinHost`, or a connection that already has an active transaction, is refused, never joined. One owner per PDO, and an attempt runs once. A repeated or reentrant call throws `TransactionLifecycleException` without touching the first receipt; that receipt describes only the first invocation and the PDO it used, never a later call or another PDO. The library cannot fence raw aliases of the same PDO.

5. **Failure evidence** — catch the first Throwable, then `$evidence = $owner->failureOf($attempt, $e);`. `null` means it is not that attempt's own first Throwable. `verifiedTargetExecuteDuplicate === true` is a verified duplicate key on the intended UPDATE: its execute returned false with fresh `23000`/`1062` evidence, or threw a `PDOException` that matches that evidence under a pre-call exception mode. `false` only means not verified (a Throwable under warning or silent mode, a mismatch or another site), never that it was not a duplicate, so rethrow `$e`. `$evidence->site` names the exact site of the first failure and the coarse stage stays on the receipt. Read the attempt's own receipt first: for a standalone attempt only a confirmed idle one permits further use of the connection. Inside a scope or root the receipt is historical and is not a clearance of the outer resource: only the operation's own authentic handback, with its owning scope or root still current and not stopped, permits the next sequential work there (`IdleConfirmed` under a Basic scope, `HostActiveConfirmed` for a child inside a root). After a composite stop no further I/O follows through the package. Evidence is diagnostic: it grants no cleanup, retry or authority, and your domain conversion stays yours.

6. **Untrusted integer identifiers** — for a plan with exactly one integer column, `$attempt->runByIntegerLookup($pdo, $plan, $id, $assignments)` takes the same arguments as `runByIdentity()` and makes one call for every canonical integer in the BIGINT envelope. Inside your declared range it is `runByIdentity()`. Outside it (`-1` for an unsigned column, `4294967296` for `INT UNSIGNED`), the same locked read is sent, and only when that read is actually empty and every existing proof, settlement and handoff succeeds does the call return `false` with the ordinary absence receipt, so you need no range check of your own; any failure on the way stays a failure. A row returned there contradicts the range you declared: it is refused before any UPDATE with `MatchedMutationExecutionException`, never a match. This is an observed contradiction, not a check of your schema: the library does not certify the column, and a column wider than declared can still match a valid in-range value. A canonical value is an `int` or a base-10 string with an optional minus on a nonzero value. Malformed input (`'01'`, `'+1'`, `'-0'`, `'1e3'`, a float, a value beyond the envelope) and composite, text or binary plans are still refused with `InvalidTransactionConfigurationException`. An attempt runs once through either method ([DEC-055](../decisions/DEC-055-bound-matched-integer-lookup.md)).

The [runnable example](../../examples/bound_matched_identity_usage.php) creates its own disposable fixture and shows the owner composed once, a changed and a missing identity, a duplicate caught with `failureOf` and conservatively rethrown when unverified, and the confirmed idle handback.

#### Several mutations in one transaction: root and children

**Added in `1.2.0`.** This capability is new in Stable `1.2.0` and is not part of `1.1.0`.

1. **One root per unit of work** — `$root = $owner->newTransaction(); $result = $root->run(static function (PdoMatchedMutationOwner $context) use ($pdo, $plan, $identity, $assignments): bool { return $context->newAttempt()->runByIdentity($pdo, $plan, $identity, $assignments); });`. The root starts one transaction on an idle, eligible connection, passes the same owner to your callback once, and, only while its authority is current, no child is pending and its proofs hold, commits once after the callback returns. Inside the callback pass no ownership (`null`) or `JoinHost`; an explicit `Owned` is refused.
2. **What a child result means** — inside the root, `true` is *pending in the root transaction*, not committed. While the root is open the change is uncommitted and a suitably isolated second connection does not see it. The actual server commit makes it durable and can be visible to such an observer even if its reply was lost; the library reports `Committed` through `$root->transactionOutcome()` only for an acknowledged COMMIT, and an unacknowledged end stays `Unknown`, which is not proof of a rollback or of invisibility. An acknowledged end is a fact about the end, not yet a clearance to reuse the connection, and what an observer reads still depends on its own isolation and snapshot. A child's own receipt (`HostActiveConfirmed`, `NoAccess` or `DiscardRequired`, as its own outcome was) and `failureOf` evidence keep describing the child as it returned.
3. **Rolling back** — throw from the callback to request a rollback. A `false` or `null` payload does not roll back: successful child work can commit despite a `false` payload once the root's own commit is confirmed (authority current, no pending child, proofs holding), so if every row must match, throw explicitly. After a failure the root rolls back only while its authority is current and its proofs hold, and a rollback is never guaranteed; otherwise it sends nothing and `$root->settlement()->hostAction` names `STOP_AND_RECONCILE_CONNECTION`.
4. **Handled child failures** — a child that fails but confirms its local undo leaves the root usable, so you can catch it, read `$context->failureOf($child, $e)` and continue. A child that cannot prove its state stops the connection, and so does a composite stop you report (see resource scopes below): either way the root sends no further I/O, and a callback that swallowed that stop still gets an exception from the root, never a payload or a commit.
5. **Receipt first** — read `$root->settlement()` after every return or throw, and run no cleanup or DDL on a connection whose receipt does not confirm an idle session (`IdleObserved` with host action `None`); an acknowledged `Committed` or `RolledBack` outcome alone does not make the connection reusable. `$root->failureOf($first)` maps the exact first Throwable to that receipt; an exact external object, such as your own translated exception, is never replaced and carries no copied driver codes.
6. **Limits** — one root per call, no nesting or reentry, no raw or legacy claim on the connection, and the Host keeps serialized use, DDL and implicit commits out of the callback. To hold a Host resource across children, use a resource scope inside the root (next section).

The [runnable example](../../examples/bound_matched_transaction_usage.php) shows both children committing together, the pending-versus-committed difference, and a rollback with the exact first Throwable.

#### Holding a Host resource across operations: resource scopes

**Added in `1.2.0`.** This capability is new in Stable `1.2.0` and is not part of `1.1.0`.

**Fit:** a Host resource (a named lock, for example) must be held on the same session across several bound operations and released by your own trusted code. A scope is a resource lease, never a transaction.

1. **Basic** — `$owner->scope(static function (PdoMatchedMutationOwner $scope) use ($pdo, $plan, $acquire, $release): bool { $scope->hostWork($acquire); $ok = $scope->newAttempt()->runByIdentity($pdo, $plan, 1, ['v' => 8]); $scope->hostWork($release); return $ok; });`. Here `$acquire` and `$release` are your own trusted `static function (PDO $raw): void` callbacks, captured by the closure. Outside a root the scope proves a qualified idle connection first; each attempt inside it stays Owned under its own operation lease, so its `true` is committed by its own end, and its handback returns only that operation lease to the scope. Every attempt must use the same PDO session the scope verified.
2. **Professional** — call `$context->scope(...)` inside `$root->run(...)`: the attempts join the root, `true` is pending, and the root commits once after the scope handed back.
3. **Trusted Host work** — `hostWork(static function (PDO $raw): void { ... })` gives your callback the exact PDO, once. Check an affirmative result, close every cursor, keep the session and transaction, and throw a genuine failure. Its return proves nothing by itself: the library proves the same session afterwards. A Throwable from it, or from that library proof, stops the resource with no release or probe; you may still report that exact Throwable as the primary (step 4), which gets no cleanup.
4. **On failure** — catch the primary inside the scope and call `$scope->stopAfterCompositeFailure($primary, static fn() => $release($pdo));` (the scope closure must capture `$release` for this), then rethrow the exact primary. The release runs at most once, and only when the library proves that `$primary` is the exact first failure of the latest operation of this scope and that operation confirmed a usable resource; otherwise it never runs. The connection is stopped afterwards in every case: no payload, no more SQL through the package, and you dispose of the connection through its real owner. A failed release is a secondary failure that never replaces the primary.
5. **Limits** — inside the scope callback you run your sequential work one step after another; while one step is pending (an operation, `hostWork`, the cleanup, and also the library's own proof and handback) nothing overlapping may use the connection; reading `isStopped()` or `failureOf()` and issuing an attempt are not use. If an operation inside the scope observes a different session or a contradicting transaction state (for example a raw alias opened or ended a transaction), the scope is stopped: no further `hostWork` or cleanup runs and no payload returns. Scopes never nest or overlap, `hostWork` and the stop work only inside a current scope or root of this owner, and no timing of the server's release is promised. A Basic write committed before a failed release can already be durable.

The [runnable example](../../examples/composite_resource_scope_usage.php) shows a Basic scope under a held lock, a scope joining its root, and one qualified release followed by a sticky stop.

## 2. Pagination

**Fit:** you already have (or can write) SQL for a total count, a filtered count, and an unsorted/unlimited data query, and you want safe, bounded, whitelist-sorted pagination over untrusted `page`/`perPage`/sort input.

**Requirements:** your own SQL text and parameters for the three queries; a sort whitelist naming every column a caller may sort by.

**Non-goals:** `PdoPaginator` does not build SQL from a model, does not open a transaction, and leaves snapshot consistency to the caller’s transaction, isolation level, and SQL read semantics.

**Inputs:** a `PDO` connection, a `PdoPaginationQueryDescriptor` (your SQL + params), a `PageRequest` (raw, untrusted `page`/`perPage`/`sortBy`/`sortDirection`), a `PaginationConfig` (defaults, bounds, sort whitelist), and a row-mapper callable.
**Outputs:** a `PageResultDTO<TItem>`.
**Boundary:** every input number and sort key is normalized or falls back to a safe default; nothing from `PageRequest` reaches SQL unvalidated.

### Walkthrough: `Input → Public Call → Result → Boundary`

```php
<?php

use Maatify\PhpPersistence\Pagination\Config\PaginationConfig;
use Maatify\PhpPersistence\Pagination\Criteria\{PageRequest, PdoPaginationQueryDescriptor};
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;
use Maatify\PhpPersistence\Pagination\Repository\PdoPaginator;
use Maatify\PhpPersistence\Pagination\ValueObject\SortWhitelist;

// Input: accept scalar strings from the query string and discard array values.
$queryString = static fn(string $key): ?string =>
    is_string($_GET[$key] ?? null) ? $_GET[$key] : null;
$request = new PageRequest(
    page: $queryString('page'),
    perPage: $queryString('per_page'),
    sortBy: $queryString('sort'),
    sortDirection: $queryString('direction'),
);

$config = new PaginationConfig(
    sortWhitelist: new SortWhitelist(['created_at' => 'orders.created_at', 'id' => 'orders.id']),
    defaultSortBy: 'created_at',
    defaultSortDirection: SortDirectionEnum::Desc,
    tieBreakerSortBy: 'id',
    tieBreakerDirection: SortDirectionEnum::Asc,
);

$query = new PdoPaginationQueryDescriptor(
    totalSql: 'SELECT COUNT(*) FROM orders',
    totalParams: [],
    filteredCountSql: 'SELECT COUNT(*) FROM orders WHERE status = :status',
    filteredCountParams: ['status' => 'paid'],
    dataSql: 'SELECT orders.id, orders.created_at FROM orders WHERE status = :status',
    dataParams: ['status' => 'paid'],
);

// Public Call: paginate() normalizes $request against $config, then executes
// total/filtered/data against $pdo and maps each row with the callback.
$page = (new PdoPaginator())->paginate($pdo, $query, $request, $config, static fn(array $row): array => $row);

// Result: a validated PageResultDTO.
$payload = $page->toArray(); // ['data' => [...], 'pagination' => ['page' => ..., 'per_page' => ..., ...]]

// Boundary: concurrent commits can make counts and data disagree, even inside
// READ COMMITTED. For one snapshot use consistent, non-locking reads on
// transactional tables under compatible isolation, such as InnoDB REPEATABLE READ.
```

See [Package Reference §3.3 and §5.3](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#33-pagination-capability--maatifyphppersistencepagination) for every normalization rule and the exact `PaginationExecutionException`/`InvalidPaginationQueryException`/`InvalidPaginationConfigurationException` conditions.

### Choose a pagination path

| You need | Entry point | Read view and cost |
|---|---|---|
| Numbered pages and counts | `PdoPaginator::paginate()` | Runs total and filtered counts, then the bounded data read when rows match. The Host owns the read view. |
| A fixed tuple for a named sort | `paginateWithStaticSort()` with `StaticSortPlan` | Same Offset reads. The Host supplies the full stable order and its tie. |
| Request-selected sort priority | `paginateWithDynamicSort()` | Same Offset reads. The Host allowlists keys, configures a unique tie, and keeps input adaptation. |
| One consistent page on the Host's own idle PDO, without delegation (**Added in 1.1.0**; replacement class **Added in 1.2.0**) | `new PdoOneShotPageReadAttempt()` kept in a variable, then `run()` | Owns one read-only snapshot on an eligible idle session with server autocommit. The receipt names any Host action. |
| One consistent page on a delegated idle reader | `PdoSnapshotPaginator::forExclusiveRead()` then `paginate()` | C1 owns one read-only transaction. The Host handles the checkout outcome before reuse. |
| Pages that include earlier writes in the same Host transaction | [B pagination](#optional-b-pagination-in-a-host-transaction) on an idle, exclusively delegated PDO | The Host starts the transaction through the checkout. Registered writes and page reads share the confirmed transaction. |
| Forward continuation without counts | [Keyset pagination](#optional-forward-only-keyset-pagination) | Keyset v1 seeks on one immutable, unique positive integer ID. The authenticated cursor binds the query and Host scope. The Host owns the connection and signing keys. |

Separate Offset requests can drift across writes even with a unique tie. Counts can dominate query cost depending on filters, joins and indexes. Keyset continuation has a separate result contract with no numbered-page or total-count metadata.

### Optional static composite sorting

Use this path when the Host wants a named order such as status ascending, priority descending, then unique row ID ascending.

- **Input** — build `StaticSortPlan` once with trusted identifier paths and a profile for each key this query should offer. Put the primary column in the whitelist and specify the trailing terms in order. Omit a term direction to inherit the requested primary direction. Use an explicit `null` profile for the standard primary/tie-breaker order.
- **Public call** — pass the descriptor, ordinary `PageRequest`, plan, and mapper to `PdoPaginator::paginateWithStaticSort()`.
- **Result** — the existing `PageResultDTO` reports the effective primary key and direction. The [runnable example](../../examples/pagination_static_sort_usage.php) reuses one plan for three pages and asserts IDs `5,2,1,3,4` in order.
- **Boundary** — the profile keys are the allowed set for this path. A whitelisted key omitted from the plan fails before query preparation. The Host defines a unique order on the result and controls PDO, SQL, and the transaction. See the [static sort contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#534-optional-static-composite-offset-pagination).

### Optional dynamic sorting

Use this Offset path when a grid or other caller selects up to three sort keys in priority order and chooses a direction for each.

- **Input** — translate the grid's request into a list such as `[['key' => 'status', 'direction' => 'asc'], ['key' => 'priority', 'direction' => 'desc']]`. Configure a whitelist of public keys and a unique tie column for this query. Supply only page and page size in `PageRequest`.
- **Public call** — pass the descriptor, request, configuration, sort list and mapper to `PdoPaginator::paginateWithDynamicSort()`. An empty list uses the configured default order.
- **Result** — `MultiSortPageResultDTO::page` holds the existing page. The two sort lists expose the normalized selection and the effective order. An automatically appended tie appears with `key: null` and its actual direction. The [runnable example](../../examples/pagination_dynamic_sort_usage.php) checks the resulting order across three pages.
- **Boundary** — the Host owns the SQL, identifiers, connection and unique ordering on the actual result rows. `allowTieBreakerSelection` is a Host policy for the configured public tie key. To reserve the physical column from selection also omit its public aliases. Sort order alone provides no shared snapshot across requests. See the [dynamic sort contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#535-optional-dynamic-offset-sorting).

### Sorting by long text

MySQL and MariaDB can sort by only the first `max_sort_length` bytes of a value ([MySQL](https://dev.mysql.com/doc/refman/8.4/en/server-system-variables.html#sysvar_max_sort_length), [MariaDB](https://mariadb.com/docs/server/server-management/variables-and-modes/server-system-variables)). The default is 1024. Texts that differ only after that point can compare as equal while sorting, even when a unique index treats them as different.

**When it matters.** The limit applies when the server sorts the rows itself (`Using filesort` in `EXPLAIN`). It counts sort bytes, not characters. For example, under `utf8mb4_unicode_ci` a `VARCHAR(128)` value of 124 `U+337F` symbols and 4 digits needs 1992 bytes.

The table shows what [a recorded study](https://github.com/Maatify-ltd/php-persistence/issues/151#issuecomment-7994990081) observed on MySQL 8.0.46, 8.4.13 and 9.2.0 and on MariaDB 11.4.14 and 11.8.9, with fixed data and the default limit. It is not a guarantee for other versions, types, collations or plans.

| | MySQL | MariaDB |
|---|---|---|
| Truncated keys | `utf8mb4_unicode_ci`, `utf8mb4_general_ci` and `utf8mb4_bin` text. MySQL documents the limit for `PAD SPACE` collations. | All tested keys: the same three collations, `utf8mb4_uca1400_ai_ci`, `utf8mb4_nopad_bin`, `VARBINARY` and `BLOB`. |
| Not truncated | `utf8mb4_0900_ai_ci`, `utf8mb4_0900_bin`, `VARBINARY` and `BLOB`. | None of the tested keys. |
| Text as the only unique term | Pages repeated some rows and omitted others. | Wrong text order. No row was repeated or omitted, but do not rely on that. |
| Unique numeric tie-breaker | Each row appeared once. Rows with equal truncated keys followed the number, not the text. | Same. |

**If each row must appear once** and the exact order of very long texts does not matter, end the order with a unique numeric tie-breaker. This holds while the result set and the counts stay the same between pages. Separate requests can still drift when the data changes.

**If the text order matters**, raise the limit. When only the data query sorts by the long text, put the setting in `dataSql`:

```php
// MySQL
dataSql: 'SELECT /*+ SET_VAR(max_sort_length=2048) */ k.id, k.name FROM translation_keys k',

// MariaDB
dataSql: 'SET STATEMENT max_sort_length=2048 FOR SELECT k.id, k.name FROM translation_keys k',
```

Both forms leave the session value unchanged. Use the form for your engine: the tested MariaDB versions accept the MySQL hint without applying it, and MySQL rejects [`SET STATEMENT`](https://mariadb.com/docs/server/reference/sql-statements/administrative-sql-statements/set-commands/set-statement).

**Check the count queries too.** `totalSql` and `filteredCountSql` run as separate statements, so a setting in `dataSql` does not reach them. MySQL documents that the limit also applies to `GROUP BY` and `DISTINCT`. If a count, or a grouped data query, uses the long text that way, apply the setting to each affected statement, or set it for the session yourself. Otherwise the counts and the rows can disagree.

**Choose and verify the value.** The `2048` above is an example, not a general limit. Size it for the longest value the column allows. As a diagnostic, `SELECT MAX(OCTET_LENGTH(WEIGHT_STRING(name))) FROM translation_keys` ([MySQL reference](https://dev.mysql.com/doc/refman/8.4/en/string-functions.html#function_weight-string)) shows the sort weight of the current rows only. Then check the plan and the resulting order on your own data, using the paginated query with its `LIMIT`: in one MariaDB case the order was correct without `LIMIT` and wrong with it. Avoid values far above the need, because a larger limit can require a larger `sort_buffer_size`, and the query fails with error 1038 when the buffer is too small.

The library does not choose the value or warn about truncation, because it does not know your column length or collation ([DEC-059](../decisions/DEC-059-host-owned-max-sort-length.md)). MariaDB documents a server warning from 11.7 when values exceed the limit, which you can read with `SHOW WARNINGS`. Keyset pagination is not affected, since it sorts by an integer ID.

### Optional page read attempt

**Added in `1.1.0`.** This capability is new in Stable `1.1.0` and is not part of `1.0.0`.

Use the page read attempt when the application already holds one Host PDO and needs total, filtered count and data from one read view. It needs no checkout or factory change. The PDO must be exactly `PDO` or `Pdo\Mysql`, non-persistent, in exception mode, with the default statement class.

1. Build the same descriptor, request and configuration used for standard pagination. The queries are trusted, non-locking reads, and the mapper does not use the same PDO.
2. Keep the attempt in a variable (`$attempt = new PdoOneShotPageReadAttempt();`; on the tagged `1.1.0` use `PdoPageReadAttempt`) so its receipt survives a throw, and call `$attempt->run($pdo, $query, $request, $config, $mapper)`. On an idle session with server autocommit, the call owns one read-only `REPEATABLE READ` snapshot, ends it explicitly and returns the page. It writes no transaction SQL into your application.
3. Inside your own transaction, choose `new PdoOneShotPageReadAttempt(PageReadPolicyEnum::SnapshotOrHostTransaction)`. The page then runs in your transaction without any control statement, and your transaction defines its consistency. The default policy refuses that case instead. The same opt-in also admits an idle session with server autocommit off as Host-managed: the read can start an implicit Host transaction for you and carries no snapshot guarantee, whereas the default refuses it before any control.
4. Use a fresh attempt for each invocation. On an exception, the original throwable escapes. Read `settlement()` of the attempt that ran, and apply its `hostAction` only to the failure of that original invocation and only on the PDO that invocation used, before any further SQL on that PDO, then rethrow the original failure. `None` needs nothing more. `ResolveHostScope` means the attempt observed the same session after its cursor was released, so resolve your own transaction scope first. `StopAndReconcileConnection` means send no further SQL, including cleanup or DDL, on that PDO; reconcile or retire it and do any cleanup on another connection. Never retry the attempt. The package never closes or replaces the connection, and an observed idle state does not certify pool reuse. A second or reentrant call on the same attempt, or serialization or restoration, throws `PaginationLifecycleException` before any I/O and never replaces the first receipt, which belongs only to the first read and its PDO. Never use that receipt, or its `hostAction`, for the failure of a repeated or reentrant call or for any other PDO, which it does not cover. Do not decide where a `PaginationLifecycleException` came from by its type alone: a mapper or driver can throw an instance of the same type, which escapes unchanged and is a genuine failure of the original read with its own receipt.

**Migration (Added in 1.2.0).** `PdoOneShotPageReadAttempt` replaces the deprecated `PdoPageReadAttempt`. It has the same constructor, methods, results, receipt and behavior. Change `new PdoPageReadAttempt(...)` to `new PdoOneShotPageReadAttempt(...)`, update any type-hint or `instanceof` on the old class, and change a `catch (LogicException)` meant for a repeated, reentrant or serialized use to `catch (PaginationLifecycleException)`. A `catch (LogicException)` kept for genuine external native failures does not catch the new refusal. The old class keeps working unchanged until an Owner-approved removal; see [DEPRECATIONS.md](../../DEPRECATIONS.md).

Do not leave a pending `SET TRANSACTION` for the next transaction when calling the owned path, because the attempt overrides and consumes it. See the [contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#536-optional-page-read-attempt) and the [runnable example](../../examples/pagination_page_read_usage.php).

### Optional C1 snapshot pagination

Use C1 when all reads for one page can run through the same eligible InnoDB connection and the Host can grant that connection exclusively. Start with a new non-persistent PDO reader with server autocommit enabled, effective REPEATABLE READ and PDO exception mode. The Host proves the connection has no active transaction or pending next-transaction policy.

1. Build the same descriptor, request and configuration used for standard pagination.
2. Create the one-shot operation with `PdoSnapshotPaginator::forExclusiveRead($pdo)` and call `paginate()`.
3. On return or exception, inspect `connectionOutcome()` on that operation. The Host can use `Reusable` after confirmed cleanup, retains its policy for `Unchanged`, and retires a `Discard` checkout. Hold the connection out of circulation if an attempted call finishes without an outcome. Preserve the page failure if Host settlement also fails.

The [snapshot example](../../examples/pagination_snapshot_usage.php) runs successful and failing reads against a disposable database. To run it from an independent Composer project using the installed package, copy the example and `examples/_bootstrap.php` into that project's `examples/` directory. It loads that project's production autoloader. The package's [C1 contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#531-optional-c1-snapshot-pagination) defines the eligibility, read scope and settlement rules.

### Optional B pagination in a Host transaction

Use B when the Host needs eligible page reads, including its earlier writes, within one transaction it starts through the checkout.

1. **Input** — Start with an idle, exclusively delegated, non-persistent `pdo_mysql` PDO with exception mode, the default statement class and autocommit enabled. Register non-locking, side-effect-free InnoDB page plans and trusted commands in a `HostSnapshotCatalog`. Route all use of the connection through the checkout during delegation.
2. **Start** — Create the source with `PdoHostSnapshotSource::attachExclusive($pdo, $catalog)`, obtain a lease with `$source->checkout()`, then call `$checkout->beginRepeatableRead()`. Checkout rejects an already active transaction. At the Host's request, B issues `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` for the next transaction, starts it, and confirms the same session and active transaction. The Host's session and server defaults stay in effect for later transactions. For writes before a page, use `runRegisteredCommand()` on that checkout in read-write mode with commands registered to preserve the transaction.
3. **Read** — Call `$checkout->authorizePage($queryId, $bindings, $request)`, pass the grant to `$checkout->newAttempt()`, and use `(new PdoHostSnapshotPaginator())->paginate($attempt)` to receive a `PageResultDTO`.
4. **Boundary** — Eligible page reads share the InnoDB read view within the confirmed transaction and can see the Host's own writes in that transaction. A later transaction has its own read view. Inspect `$attempt->settlement()` after return or exception. The Host directs `commit()` or `rollBack()` on the checkout and handles handoff or discard. The page settlement has a JSON projection of disposition and reason. If the Host calls `retireForHost()` on the source, the returned `HostSnapshotRetirement` transfers the original PDO as a PHP object. If B cannot confirm that startup consumed the isolation setting, the Host must reconcile the connection before reuse.

See the [B contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#533-optional-b-pagination-in-a-host-owned-transaction) for confirmation and handoff rules. The [Host integration example](../../examples/pagination_host_snapshot_usage.php) shows a read-only page transaction and a conservative discard policy. The [installed consumer verification](CONSUMER_VERIFICATION.md) exercises a registered write followed by a page in the same transaction.

### Optional forward-only Keyset pagination

Build a trusted `KeysetQueryDescriptor` for the eligible InnoDB table and supply a deployment-managed signing keyring to `PdoKeysetPaginator`. On the first `paginate()` call, pass the Host's PDO, query, authorized scope, matching typed bindings and mapper. When `nextCursor` is present, pass it to the next call with the same registration, scope, bindings and effective limit.

The cursor binds the continuation to that context. The Host authorizes each request and controls the connection, read view and signing keys. See the [Keyset contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#532-optional-forward-only-keyset-pagination) and the [runnable example](../../examples/pagination_keyset_usage.php).

---

## 3. Ordering

**Fit:** you have a table with an integer display-order column (optionally scoped by another column, e.g. one ordering sequence per `category_id`) and need to allocate the next position for an insert, or move an existing row to a new position safely under concurrency.

**Requirements:** the table's identifiers (table, id column, order column, and optionally a scope column, a soft-delete column, and an updated-at column) as **trusted application constants** — never raw user input, since they are quoted, not bound as parameters.

Use an InnoDB table for the locking and rollback behavior shown here. A failed move on a nontransactional table can leave rows shifted. Before choosing `moveWithinScope()`, check whether a key enforces unique positions globally or within each scope. The range shift can temporarily collide with the target row's original position. If your schema requires that key, use the eligible protected B1 path below or verify a domain-specific strategy. See the [Ordering contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#54-scopedorderingmanager).

**Non-goals:** the manager does not create or alter the table, does not maintain a cache of positions, and does not fix a transaction the server has already rolled back (the MariaDB hazard in §7.3 of the Package Reference).

**Inputs:** a `PDO` connection, a `ScopedOrderingConfig`, a scope value (or `null` for global/nullable-scope ordering), and — for a move — a row id and target order.
**Outputs:** `int` (next position) or `bool` (whether the move succeeded, including a no-op).
When you configure `updatedAtColumn`, supply `updatedAtValue` as a valid `YYYY-MM-DD HH:MM:SS` timestamp with optional 1–6 fractional digits. For example, format a date-time object with `Y-m-d H:i:s` in the intended Host timezone. Omit the value when the column is absent. Both raw and protected moves apply this check before Ordering SQL and bind the accepted string unchanged. [Migration from RC.2](../decisions/DEC-033-validate-ordering-mutation-timestamps.md)

For a raw move, `false` means the target was missing or the zero-row update was undone, with any required settlement confirmed. If PDO fails to confirm that settlement, handle `TransactionExecutionException` or the original driver throwable, then resolve the transaction and connection state before reuse. The Host retains final control of a transaction it supplied. [Migration from RC.2](../decisions/DEC-034-raw-ordering-settlement-failures.md)

**Boundary:** `moveWithinScope()` always locks the whole scope and re-reads the current order from the database before deciding anything; it never trusts a caller-supplied "current order".

### Append the first item in an empty scope

In this example the host owns two InnoDB tables. `shipping_methods.id` is a primary key. `shipping_rates` has an auto-generated `id`, a `method_id`, and a `display_order`. The method row already exists even when it has no rates. All writers that can change the order in that scope must lock the same method row before reading or writing positions. The host chooses that row and keeps the lock until the transaction ends.

Use the same PDO connection to lock the parent row, read the next position, and insert. This works for an empty scope and for later appends.

```php
<?php

use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ScopedOrderingManager;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;

// $pdo is the host's PDO connection. Shipping method 7 already exists.
$methodId = 7;
$config = new ScopedOrderingConfig(table: 'shipping_rates', scopeColumn: 'method_id', deletedAtColumn: null);
$manager = new ScopedOrderingManager();

$nextPosition = (new PdoTransactionRunner($pdo))->run(
    static function () use ($pdo, $manager, $config, $methodId): int {
        $parent = $pdo->prepare('SELECT id FROM shipping_methods WHERE id = :id FOR UPDATE');
        if ($parent === false || !$parent->execute(['id' => $methodId])) {
            throw new RuntimeException('Could not lock the shipping method.');
        }
        if ($parent->fetchColumn() === false || !$parent->closeCursor()) {
            throw new RuntimeException('Could not complete the lock read for an existing shipping method.');
        }

        $position = $manager->getNextPositionForUpdate($pdo, $config, scopeValue: $methodId);
        $statement = $pdo->prepare('INSERT INTO shipping_rates (method_id, display_order) VALUES (:method, :position)');
        if ($statement === false || !$statement->execute(['method' => $methodId, 'position' => $position])) {
            throw new RuntimeException('Could not insert the shipping rate.');
        }

        return $position;
    },
);
```

If the runner starts the transaction, it commits the insert before returning the position. If the host already owns a transaction on this PDO, the host decides when to commit or roll back. A missing parent or a failed statement stops the operation. PDO exceptions propagate to the transaction owner.

Run `composer examples:smoke` to see the [standalone example](../../examples/ordering_basic_usage.php) create disposable tables, assert that the first two inserts in an initially empty scope use positions 1 and 2, and demonstrate a move in a populated scope.

### What the lock and the reads guarantee

- The parent row gives writers the same lock target even when there are no child rows. `MAX(display_order) + 1` computes a candidate position. Taking the parent row lock with `FOR UPDATE` and inserting in the same transaction serialize competing writers. `getNextPositionForUpdate()` alone cannot reserve the first position in an empty scope.
- `getNextPosition()` is a plain read for previews. Under `REPEATABLE READ`, an older snapshot stays in effect after the parent lock is acquired. Taking the lock before the transaction establishes its consistent-read snapshot lets the first plain read see the previous writer's commit. Use `getNextPositionForUpdate()` inside the write transaction to allocate a position.
- With MariaDB's `innodb_snapshot_isolation=ON`, a locking read that encounters a row changed after an earlier `REPEATABLE READ` snapshot can fail with error `1020`. The server may already have rolled back the transaction while PDO still reports it active. Stop the operation and let the host handle the error. See the [MariaDB snapshot-isolation behavior](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#73-mariadb-innodb_snapshot_isolation-hazard) and the [protected write checkout decision](../decisions/DEC-009-proposed-version-matrix-and-mariadb-snapshot-isolation.md).

### Protected Ordering and domain constraints

For a protected Host write transaction, delegate an eligible PDO with `PdoProtectedTransactionCheckout::attachExclusive()`, call `begin()`, then pass it to `ProtectedScopedOrderingManager::getNextPositionForUpdate()` or `moveWithinScope()`. Keep the Host's scope-lock protocol and issue any insert through a registered command on the same checkout. The Host chooses completion, inspects settlement and returns or discards the connection under the [protected checkout contract](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#521-optional-protected-host-write-transaction). The runnable [protected ordering example](../../examples/ordering_protected_usage.php) locks a parent row with a registered `SELECT … FOR UPDATE`, takes the next position under that lock, inserts and moves a row, proves by a second connection that nothing is visible before the commit, and then runs a rollback. After transaction loss, a fenced checkout prevents continuation and handoff.

The **raw** `ScopedOrderingManager::getNextPositionForUpdate()` defaults to 64 locking tail reads. Its optional `maxTailReads` parameter accepts 2–512 and counts the initial read. If no two consecutive values match within the budget, the call reports `TAIL_READ_LIMIT_EXCEEDED` in `OrderingExecutionException` metadata. The Host retains transaction control, and engine lock-wait limits apply separately. [DEC-021](../decisions/DEC-021-bound-ordering-tail-reads.md)

For dense positions backed by a UNIQUE key, use the protected B1 lifecycle below on an eligible schema.

### Protected UNIQUE-safe Ordering B1

B1 is opt-in. See the [Package Reference](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#541-protected-unique-safe-ordering-b1) for schema, receipt and connection requirements.

#### Basic — append to a global banner list

A migration creates the eligible tables and seeds an anchor. The reviewed deployment provides `$receipt`, and separately provides `$activeRevision`. Build these objects once from trusted configuration.

```sql
CREATE TABLE app.banner_anchor (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO app.banner_anchor (id) VALUES (1);
CREATE TABLE app.banners (
    id INT NOT NULL PRIMARY KEY,
    pos INT NOT NULL,
    title VARCHAR(140) NOT NULL,
    UNIQUE KEY banner_position (pos)
) ENGINE=InnoDB;
```

```php
use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Config\UniqueOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ProtectedScopedOrderingManager;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandCatalog;
use Maatify\PhpPersistence\Transaction\Criteria\ProtectedTransactionCommandPlan;
use Maatify\PhpPersistence\Transaction\Enum\ProtectedTransactionDispositionEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoProtectedTransactionCheckout;

$config = new UniqueOrderingConfig(
    ordering: new ScopedOrderingConfig(table: 'app.banners', orderColumn: 'pos', deletedAtColumn: null),
    anchorTable: 'app.banner_anchor',
    anchorIdColumn: 'id',
    globalAnchorId: 1,
    maxPosition: 101,
    maxScopeRows: 100,
    schemaAttestation: $receipt,
    activeSchemaRevision: $activeRevision,
);
$catalog = new ProtectedTransactionCommandCatalog([
    'banner.insert' => new ProtectedTransactionCommandPlan(
        'INSERT INTO `app`.`banners` (id, pos, title) VALUES (:id, :position, :title)',
        ['id', 'position', 'title'],
    ),
]);
$checkout = PdoProtectedTransactionCheckout::attachExclusive($hostPdo, $catalog);
unset($hostPdo);
$manager = new ProtectedScopedOrderingManager();
$primary = null;
try {
    $checkout->begin();
    $position = $manager->getNextUniquePositionForAppend($checkout, $config, scopeId: null);
    $count = $checkout->runRegisteredCommand('banner.insert', [
        'id' => $newBannerId,
        'position' => $position,
        'title' => $title,
    ]);
    if ($count !== 1) {
        throw new RuntimeException('Expected one new banner.');
    }
    $checkout->commit();
} catch (Throwable $failure) {
    $primary = $failure;
    if ($checkout->settlement() === null) {
        try {
            $checkout->rollBack();
        } catch (Throwable $rollbackFailure) {
            // Record it as a secondary failure in the Host; the initiating exception is the one rethrown.
        }
    }
    throw $failure;
} finally {
    try {
        // Take the connection back only from a confirmed end. A receipt that requires discard, or no receipt at all,
        // is never returned: the checkout is discarded and gets no more SQL.
        $disposition = $checkout->settlement()?->disposition;
        if ($disposition === ProtectedTransactionDispositionEnum::Reusable
            || $disposition === ProtectedTransactionDispositionEnum::Unchanged) {
            $hostPdo = $checkout->returnForHost();
        } else {
            $checkout->discardForHost();
            if ($primary === null && $disposition === null) {
                // Nothing failed first, yet no end was ever confirmed: the discard above is not a success.
                throw new RuntimeException('The checkout ended without a confirmed outcome.');
            }
        }
    } catch (Throwable $handoffFailure) {
        if ($primary === null) {
            throw $handoffFailure; // nothing failed first, so the failed handoff is the failure
        }
        // Record it as a secondary failure in the Host; it never replaces the initiating exception.
    }
}
```

A failure while ending the transaction, or while handing the connection back or discarding it, never replaces the first failure and never hides itself when there is none. A checkout with no receipt after a success is not a confirmed end: the snippet discards it and then raises that as a failure of its own. The runnable example applies this pattern to the Global and the Scoped list.

Run the [complete example](../../examples/ordering_unique_usage.php) with `composer examples:smoke` to verify append, move and delete on a disposable database; it covers this Global list and the Professional Scoped list below.

A full list rejects allocation with `SCOPE_ROW_LIMIT` or `NO_STAGING_POSITION`. The Host can expose this as a capacity error after settling the transaction.

#### Professional — move and remove items within a playlist

Qualify the `app.playlists` parent with an `INT UNSIGNED` primary key and `app.playlist_items` with matching non-null `scope_id`, `UNIQUE(scope_id, pos)`, and a restricted foreign key to its parent. Use `globalAnchorId: null` and a positive playlist ID. The Host provisions each parent when it creates the scope and reviews both definitions and their dependencies before issuing the deployment receipt. The [runnable example](../../examples/ordering_unique_usage.php) builds this exact shape: playlist 1 appends three items, moves one first and deletes one, playlist 2 stays untouched, and an actor that does not own the playlist is refused before any write.

The following fragment runs inside a Host write transaction like the Basic example. Register a locking parent authorization query and the exact affected-row DELETE in the trusted catalog. In this example, authorization depends on an owner stored in the locked parent.

```php
$catalog = new ProtectedTransactionCommandCatalog([
    'playlist.authorize' => new ProtectedTransactionCommandPlan(
        'SELECT owner_id FROM `app`.`playlists` WHERE id = :scope_id FOR UPDATE',
        ['scope_id'],
        maxRows: 1,
    ),
    'playlist.delete' => new ProtectedTransactionCommandPlan(
        'DELETE FROM `app`.`playlist_items` WHERE `id` = :id AND `scope_id` = :scope_id AND `pos` = :position',
        ['id', 'scope_id', 'position'],
    ),
]);

// After attaching this catalog and beginning the protected transaction. Authorize every scope the actor touches,
// before any mutation of that scope; an actor that does not own a playlist never reaches its anchor or its rows:
$rows = $checkout->runRegisteredCommand('playlist.authorize', ['scope_id' => $playlistId]);
if (!is_array($rows) || count($rows) !== 1 || (string) $rows[0]['owner_id'] !== (string) $actorId) {
    throw new RuntimeException('Playlist unavailable to this actor.');
}

$removed = $manager->deleteUniqueWithinScope($checkout, $config, $playlistId, $itemId, 'playlist.delete');
if ($removed && $nextItemId !== null) {
    $manager->moveUniqueWithinScope($checkout, $config, $playlistId, $nextItemId, newOrder: 1);
}
// Both changes become durable only after Host commit.
```

Review any authorization that depends on other rows under a compatible lock order. A policy requiring predicates at the DELETE itself is outside the B1 profile. For multiple scopes, acquire anchors in a stable order. Scope transfers, anchor retirement and changes to dependencies require a separate maintenance protocol. Quiesce ordering writers during migrations, requalify both tables and dependencies, then activate a new revision and receipt together. The guarantee depends on every writer following the same anchor protocol.
