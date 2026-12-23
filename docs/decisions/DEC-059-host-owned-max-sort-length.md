# DEC-059 — Host-owned `max_sort_length` for text sort keys

- **Decision ID:** `DEC-059`
- **Title:** Host-owned `max_sort_length` for text sort keys
- **Status:** `ACTIVE`
- **Date:** `2026-12-23`
- **Decision Authority:** On 2026-12-23 the Project Owner approved the proposal from the study of [issue #151](https://github.com/Maatify-ltd/php-persistence/issues/151): document the limit, verify the statement-level settings, and do not add a library option. The direction is recorded on [pull request #153](https://github.com/Maatify-ltd/php-persistence/pull/153), which carries this record.
- **Scope / Concern:** Whether Offset pagination sets or manages `max_sort_length` when it sorts by long text.
- **Supersedes:** —
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [Package Reference §5.3](../../PHP_PERSISTENCE_PACKAGE_REFERENCE.md#53-pdopaginatorpaginate), with the recipes in the [Usage Guide](../guides/USAGE_GUIDE.md#sorting-by-long-text).

## Context

MySQL and MariaDB can sort by only the first `max_sort_length` bytes of a value, so a text key that is unique in the table can tie while sorting. The contract already makes the Host responsible for a total order ([DEC-024](./DEC-024-optional-static-composite-offset-pagination.md), [DEC-025](./DEC-025-optional-dynamic-offset-sort-contract.md)) but did not mention this limit. Issue #151 asked for documentation and for a decision on an optional library setting.

## Decision

- The Host owns the limit. It sets the value in its own SQL, for every statement that needs it, or in its session.
- An optional library setting for `max_sort_length` is `NOT_PLANNED`. The paginator does not inspect, change or validate the setting.

## Rationale and consequences

- The descriptor already accepts both statement forms unchanged: the `SET_VAR` hint on MySQL and `SET STATEMENT ... FOR` on MariaDB.
- The right value depends on the column length and collation, which the paginator does not know. Too low a value leaves the order wrong. Too high a value can fail with error 1038 when `sort_buffer_size` is small.
- The engines need different syntax, so a library option would add engine-specific SQL generation to a path that currently has none.
- A Host that sorts by long text must apply the recipe itself. The library gives no warning when it does not. The server might: MariaDB [documents](https://mariadb.com/docs/server/server-management/variables-and-modes/server-system-variables) a warning from 11.7 when values exceed the limit.
- The observations behind this decision, with versions, plans and results, are in the [study record](https://github.com/Maatify-ltd/php-persistence/issues/151#issuecomment-7994990081).

Reopen this decision with evidence that Hosts cannot apply the setting through their own SQL, or that several consumers need the same managed behavior.
