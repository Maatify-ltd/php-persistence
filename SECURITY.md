# Security Policy

[![Maatify PHP Persistence](https://img.shields.io/badge/Maatify-PHP_Persistence-blue?style=for-the-badge)](https://github.com/Maatify-ltd/php-persistence)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-9C27B0?style=for-the-badge)](https://github.com/Maatify-ltd)

## Release Artifact

This security policy accompanies the Stable target `1.0.0`.

## Supported Versions

### Publication and support snapshot on 2026-11-27

The most recent published version was the [`1.0.0-rc.2` release candidate](https://packagist.org/packages/maatify/php-persistence#v1.0.0-rc.2).
No Stable support line was established during release preparation.

### Security fixes for `1.x`

Support for `1.x` begins when `maatify/php-persistence:1.0.0` is published and available through Packagist. From then on, security fixes are provided in the latest Stable release within `1.x`. Upgrade to the latest available Stable `1.x` release before reporting a vulnerability.

See [Packagist](https://packagist.org/packages/maatify/php-persistence) for current availability. For archived copies of this file, see the [security policy on the default branch](https://github.com/Maatify-ltd/php-persistence/blob/main/SECURITY.md#supported-versions) for current support.

## Reporting a Vulnerability

**Do not open a public GitHub issue for a security vulnerability.** Report it privately to:

```text
support@maatify.dev
```

This private contact is listed in this package's [LICENSE](LICENSE). Include the affected file(s) or capability (Transaction, Pagination, or Ordering), the commit SHA you observed it on, and, where possible, a minimal reproduction.

## Scope

This policy covers the source in this repository (`maatify/php-persistence`). It does not cover the separate, published `maatify/persistence` package; report an issue in that package through its own repository.
