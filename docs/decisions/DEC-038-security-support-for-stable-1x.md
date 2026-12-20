# DEC-038 — Security support for Stable major line 1

- **Decision ID:** `DEC-038`
- **Title:** Security support for Stable major line 1
- **Status:** `ACTIVE`
- **Date:** `2026-11-28`
- **Decision Authority:** Project Owner. The release preparation and the approval of `1.x` support are tracked by the Technical Lead in [Issue #88](https://github.com/Maatify-ltd/php-persistence/issues/88).
- **Scope / Concern:** Security support for the `maatify/php-persistence` Stable `1.x` release line.
- **Canonical Contract / Current Owner:** [SECURITY.md](../../SECURITY.md#supported-versions) states the consumer-facing support policy.

## Context

The first Stable target is `1.0.0`. During its preparation, published RC.2 remained a prerelease and no Stable support line was active. The [Library Presentation Standard §§14.4–14.5](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/LIBRARY_PRESENTATION_STANDARD.md#144-first-stable-gate-specific-preparation-state) separates support policy preparation from support for an externally published Stable release.

## Decision

Support the Stable `1.x` line once `maatify/php-persistence:1.0.0` is published and available through Packagist. Deliver security fixes in the latest Stable release within `1.x` and direct consumers to upgrade to that release before reporting vulnerabilities.

## Rationale

A single supported major line gives consumers a clear upgrade target for security fixes. Tying activation to external publication ensures consumers can install the release that establishes the line.

## Consequences

Maintain the live support statement in [SECURITY.md](../../SECURITY.md#supported-versions) using publication evidence. Changes to the supported line or the security-fix policy require Owner approval and a corresponding update to the canonical policy. First-Stable release authorization and consumer migration remain separate under [DEC-030](./DEC-030-successor-transition-before-first-stable.md).
