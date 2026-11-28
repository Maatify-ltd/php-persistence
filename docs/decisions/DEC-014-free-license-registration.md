# DEC-014 — Free written licenses and registration

- **Decision ID:** `DEC-014`
- **Title:** Free written licenses and registration
- **Status:** `ACTIVE`
- **Date:** `2026-11-13`
- **Decision Authority:** `Project Owner`
- **Scope / Concern:** Proprietary licensing, free written licenses, and registration for the package.
- **Supersedes:** `DEC-002`
- **Superseded By:** `—`
- **Canonical Contract / Current Owner:** [LICENSE](../../LICENSE)

## Context

[DEC-002 at the time](https://github.com/Maatify-ltd/php-persistence/blob/f74917cf3df95437d42360ff5d3b83a7e63584d5/docs/decisions/DEC-002-proprietary-licensing.md#decision)
established the proprietary licensing model. The published
[RC.1 license](https://github.com/Maatify-ltd/php-persistence/blob/34c3b874525d36ae064c162cdd553bc75d18772b/LICENSE#L5-L15)
already required prior written authorization or a separate written license
agreement for uses outside the permissions it stated. [PR #30](https://github.com/Maatify-ltd/php-persistence/pull/30)
documented how to obtain a license at no charge and how registration would work.

## Decision

The package retains the Maatify Proprietary License and Maatify remains the
rights holder. Maatify issues written licenses at no charge and uses the
registered contact details to administer licenses and send security advisories
and critical update notices. Composer continues to identify the license as
`proprietary`. The provenance and third-party notice requirements in DEC-002
continue to apply.

## Rationale

The [registration terms merged in PR #30](https://github.com/Maatify-ltd/php-persistence/blob/0ca8d4a45daf09480fec5f02d31ab579170ea8f6/LICENSE#L15-L24)
give the purpose for collecting designated contact details. Maatify uses them
to administer licenses and send security advisories and critical update notices.
The contemporaneous records establish the no-charge policy. A separate reason
for setting the fee at zero remains undocumented in those records.

## Consequences

The [original application instructions](https://github.com/Maatify-ltd/php-persistence/blob/0ca8d4a45daf09480fec5f02d31ab579170ea8f6/README.md#L151-L158)
ask applicants for an organization name where applicable and an email address
for notices. The [original changelog entry](https://github.com/Maatify-ltd/php-persistence/blob/0ca8d4a45daf09480fec5f02d31ab579170ea8f6/CHANGELOG.md#L7-L15)
recorded the change under `Unreleased`.

## Release boundary

The free-license and registration terms first shipped in
[`1.0.0-rc.2`](https://github.com/Maatify-ltd/php-persistence/blob/71dc61548e48fd053376db69149a00bc87069b70/LICENSE#L15-L25), as recorded in the [published RC.2 changelog](https://github.com/Maatify-ltd/php-persistence/blob/71dc61548e48fd053376db69149a00bc87069b70/CHANGELOG.md#100-rc2).
Release authorization remains separate and published artifacts are immutable.
