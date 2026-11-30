# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `18dec6dd08b9dfb46cc51873b70e66a61d6541b5`
- **Adoption Date:** `2026-12-01`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None
- **Mixed-Commit Adoption:** No
- **Operational Assets:** None adopted. The `Pinned Operational Assets Set` is absent.

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.2`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `5.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `5.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md)

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md)

## Resolved Applicable Standards Set

| Standard ID | Version | Local path | Resolution provenance |
| --- | ---: | --- | --- |
| `std-package-building` | `7.1.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer library with direct-PDO persistence behavior. |
| `std-composer-package` | `9.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. Standalone Composer library and root package manifest. |
| `std-ci-workflow` | `9.0.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact CI verifies the reusable package. |
| `std-library-presentation` | `7.0.1` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Standalone library presentation and distribution. |
| `std-testing` | `5.0.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Package-owned verification, including repository-provisioned database integration. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /`. Repository-owned PHP source. |
| `std-php-coding-style` | `1.0.3` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /`. Repository-owned handwritten PHP. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | both activations. Durable repository documentation and decision records. |
| `std-decision-governance` | `1.0.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /`. Repository decision governance. |
| `std-ai-collaboration-workflow` | `13.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /`. Repository engineering collaboration. |
| `std-github-phase-stack-workflow` | `5.0.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /`. Repository GitHub phase and integration governance. |
| `std-public-contract-evolution` | `1.0.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | both activations. Published Stable public contract on Packagist. |

## Resolution Summary

Stage 1 resolved ten direct candidates for `composer-package @ /` and five for `repository-governance @ /`. Neither Profile extends another. Documentation Lifecycle and Public Contract Evolution are shared, yielding thirteen distinct candidates. All candidate paths and required metadata were verified at the Adoption Commit.

The root is the standalone `maatify/php-persistence` library, with its own [Composer manifest](../../composer.json), PHP source, database integration tests, and release-facing documentation. The [published Stable `1.0.0`](https://packagist.org/packages/maatify/php-persistence#v1.0.0) exposes a supported public contract, so Public Contract Evolution applies under both activations. The repository-provisioned MySQL and MariaDB integration services do not make this artifact the owner of an externally controlled provider-specific contract. External Provider Verification §1 excludes that candidate. The `composer-package` Profile retains its structural reference to it for Stage 1.

The applicable union contains twelve Standards. All relative file references from those Standards close within the final Pinned Sets. No additional Standards, Operational Assets, or mixed pins are used.

**Upgrade from `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`.** The Control Set, both Profiles, and the candidate set are byte-identical at both commits, so both activations resolve to the same twelve Standards and the same excluded candidate. Six pinned Standards changed; the other nine files are unchanged.

**Frozen version checks.** The nine unchanged artifacts keep the blobs of the completed VALID pin at `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`. `std-php-coding-style` `1.0.3` matches the blob already frozen at the completed VALID consumer pin `88059312fe18b845e345d1b2b6d3042376e93c73`. `std-composer-package` `9.0.0`, `std-ci-workflow` `9.0.0`, `std-testing` `5.0.0`, `std-package-building` `7.1.0` and `std-library-presentation` `7.0.1` match the exact artifact blobs of the [Owner Version Finalization at `18dec6d`](https://github.com/Maatify-ltd/php-engineering-standards/issues/224#issuecomment-7293065539); no earlier freeze of those versions is recorded, so no frozen-content mismatch exists.

The full source inventory, the prior pinned baseline and the Owner authorization are recorded in [DEC-042](../decisions/DEC-042-standards-upgrade-to-18dec6d.md).
