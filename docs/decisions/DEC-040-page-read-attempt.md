# DEC-040 — Page read attempt on the Host's own PDO

- **Decision ID:** `DEC-040`
- **Status:** `SUPERSEDED`
- **Date:** `2026-11-30`
- **Decision Authority:** Project Owner. [Final design R4](https://github.com/Maatify-ltd/php-persistence/issues/121#issuecomment-7265338146) approved with [WU-R execution authorization](https://github.com/Maatify-ltd/php-persistence/issues/121#issuecomment-7265361480).
- **Scope / Concern:** The optional read capability `Pagination\Repository\PdoPageReadAttempt`, its policy, admission, state machine and settlement receipt. The write capability of #121 (WU-W) is outside this decision.
- **Supersedes:** —
- **Superseded By:** [DEC-050](./DEC-050-one-shot-page-read-attempt.md)
- **Canonical Contract / Current Owner:** [Package Reference §5.3.6](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#536-optional-page-read-attempt).

## Context

[Issue #121](https://github.com/Maatify-ltd/php-persistence/issues/121) records that a consumer holding one shared Host PDO cannot get total, filtered count and data from one read view through a published API. The raw paginator leaves transaction control to the caller. C1 and B provide the snapshot only through an exclusive delegation and a Host-owned lifecycle. Consumers therefore wrote local snapshot code. The feasibility evidence on MySQL and MariaDB is recorded in the issue.

## Decision

1. Add `PdoPageReadAttempt`, a one-shot attempt that runs on the Host's own PDO with the existing descriptor, request, configuration, mapper and `PageResultDTO`. It adds `PageReadPolicyEnum`, `PageReadSettlementDTO` and the receipt enums. No existing API, signature, behavior or exception contract changes.
2. The default policy is `SnapshotRequired`. `SnapshotOrHostTransaction` is an explicit Host choice.
3. Admission requires an exact native `PDO` or `Pdo\Mysql` object with the `mysql` driver, exception error mode, the default statement class and a non-persistent connection. The Host keeps ownership of the connection, provides serialized use for the call and, in the owned path, attests that no next-transaction setting is pending. Queries are trusted, single-statement, non-locking InnoDB reads without side effects, and the mapper does not use the same PDO. The library does not enforce these obligations against a Host that breaks them.
4. A preflight reads the session identifier and server autocommit and compares the driver's transaction state before and after. A changed state is refused. A stable idle session with server autocommit runs the owned path. A stable active session, or an idle one with server autocommit disabled, is refused under the default policy or read in the Host-managed state under the opt-in policy.
5. The owned path sends `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` for the next transaction only, then `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`, confirms the same active session, reads with tracked cursors, confirms release and the same active session, sends `COMMIT AND NO CHAIN NO RELEASE` and confirms the same idle session. After a read or mapper failure it releases the cursor and confirms the same active session before `ROLLBACK AND NO CHAIN NO RELEASE`. An unconfirmed step never leads to an end statement, and nothing is retried. The Host-managed path never sends transaction control. It returns a page only after the cursor is confirmed released and a tracked `CONNECTION_ID()` confirms the same session with the refreshed driver state; an admitted active scope that ended is a failure. After a Host-managed failure, `ResolveHostScope` requires a confirmed release and a confirmed same-session observation; otherwise the action is `StopAndReconcileConnection`.
6. The original driver, mapper or library throwable escapes unchanged. A library-detected failure uses `PaginationExecutionException`, a known ineligibility uses `InvalidPaginationQueryException`, and a lifecycle violation uses `LogicException`. The receipt is immutable, published once, and records scope, consistency, transaction outcome, connection observation, Host action, the first failure stage and the cleanup status with SQLSTATE and driver code only. The codes come only from the failed call: a thrown driver error, or the statement or PDO whose call returned `false`. A failed tracked cursor release is the `CursorRelease` stage, is never attempted again, and adds no invented error. The first cleanup failure is kept. Cleanup is `NotNeeded` only when no cursor release or owned end is owed, and `Unconfirmed` when an owned scope may remain open. An acknowledged end is never erased by a later check. An observation is never authority to reuse a connection.
7. Ordinary library-owned frames carry driver holders, not the PDO or its statements, including a repeated or reentrant refusal. This trace guarantee excludes Host frames, caller closure graphs and arbitrary object introspection.

## Rationale

The attempt reuses the single pagination engine and cursor tracker, so counts, sorting, mapping and result metadata stay identical to the raw paginator. The explicit `SET` overrides any pending isolation setting, which cannot be detected, at the cost of consuming it. A Host that keeps a pending setting must not call the owned path. A preflight disagreement is treated as a possible loss of a Host scope rather than an idle admission. Refusing before control, and stopping before an unconfirmed end, keeps every failure reportable without retries. The capability is additive and classified `NON_BREAKING` under the [Public Contract Evolution Standard §4.2](../php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md#42-قاعدة-الدليل).

## Consequences

A consumer can replace local snapshot code with one call when its Host PDO is eligible. Product and Slug currently accept PDO subclasses and custom statement classes, which this capability refuses, so adoption requires their own eligibility evidence. C1, B, Verified and Protected remain the stronger strict paths with exclusive delegation. Multi-page consistency, half-open network loss and enforcement against a Host that breaks the contract are out of scope. This decision carries no merge, release or consumer adoption authority. Until a release includes it, the capability is documented as unreleased and is absent from the tagged `1.0.0`.
