# DEC-058 — Technical PHP range without an interpreter security gate

- **Decision ID:** `DEC-058`
- **Title:** Technical PHP range without an interpreter security gate
- **Status:** `ACTIVE`
- **Date:** `2026-12-23`
- **Decision Authority:** On 2026-12-23 the Project Owner was shown that DEC-044 keeps the CI security gate while central DEC-076 removes it, and chose to remove the gate and follow the Standard. The direction is recorded on [pull request #152](https://github.com/Maatify-ltd/php-persistence/pull/152), which carries this record.
- **Scope / Concern:** The Composer PHP technical-compatibility metadata (`require.php`, `config.platform.php`) of `maatify/php-persistence`, and what its CI requires of the PHP interpreter.
- **Supersedes:** [DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md)
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [`composer.json`](../../composer.json) owns the declared range. The pinned [Composer Package Standard §§15.1 and 23.3](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md#151-php-constraint) own its rules, and the pinned [CI Workflow Standard §7.1](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#71-php-interpreter-verification) owns interpreter verification.

## Context

[DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md) set the technical range and kept the CI gate that rejected PHP below 8.4.28 and 8.5.13 and accepted PHP 8.6 only on recorded security evidence. Central [DEC-076](https://github.com/Maatify-ltd/php-engineering-standards/blob/00b71f00231aaaca820703f40e429093cfebee2c/docs/decisions/DEC-076-PHP-INTERPRETER-SECURITY-PROJECT-OWNERSHIP.md), pinned by [DEC-057](./DEC-057-standards-upgrade-to-00b71f0.md), assigns PHP interpreter security to the project that runs PHP and removes it as a condition of package CI and release qualification. Keeping DEC-044 active would leave a local requirement that its Standard no longer supports.

## Decision

- Carry the range forward unchanged: `require.php` `^8.4` and `config.platform.php` `8.4.0`, as published in `1.1.0` and `1.2.0` and declared by the current source. `config.platform.php` equals the lowest version that `require.php` admits and is solver emulation only.
- PHP 8.4, 8.5 and 8.6 remain the verified minors. Forward eligibility inside PHP major 8 is not a support or security claim about an unverified version.
- Remove the PHP security patch floors, the recorded security evidence for PHP 8.6 and the security-policy snapshot from the shared PHP setup action. No local replacement is added.
- Keep the interpreter gate. Before package checks it proves that the actual interpreter is a stable release of the requested minor, records its patch and the outcome, and fails closed when the version cannot be determined. It now also rejects a `PHP_VERSION_ID` that does not match `PHP_VERSION`.
- Keep `composer check-platform-reqs`, `composer verify:php-constraint`, dependency auditing, the pinned actions and the test matrix unchanged.
- Public Contract Evolution classification: no public contract change. No Composer metadata, public API or runtime behavior changes.

## Rationale

A library does not choose the interpreter it runs on. Its CI shows that the code is compatible with the declared minors; the consuming project selects, updates and secures PHP. A floor in package CI could stop an unchanged library because of an upstream PHP release.

## Consequences

- CI no longer fails because a runner provides a PHP patch below a security floor. A green run is compatibility evidence, not a security statement about that patch.
- Projects that use this library own their PHP security policy. The library's own [security policy](../../SECURITY.md) is unchanged.
- Release Qualification no longer needs a PHP security-policy reconciliation. Every other release obligation stays in force.
- Published artifacts and their recorded qualification evidence are immutable and unchanged. This decision carries no release, merge or HOLD-lift authority.
