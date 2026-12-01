# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `028ae948ee1750d7ecb212991dd70049cd42d079`
- **Adoption Date:** `2026-12-01`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None
- **Mixed-Commit Adoption:** No
- **Operational Assets:** None adopted. The `Pinned Operational Assets Set` is absent.

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.2`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `6.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `6.0.0`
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
| `std-package-building` | `7.1.1` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer library with direct-PDO persistence behavior. |
| `std-composer-package` | `10.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. Standalone Composer library and root package manifest. |
| `std-ci-workflow` | `10.0.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact CI verifies the reusable package. |
| `std-php-runtime-security` | `1.0.0` | [PHP_RUNTIME_SECURITY_STANDARD.md](standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) | `composer-package @ /`. The package owns automated CI and release qualification of a standalone reusable Composer library. |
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

Stage 1 resolved eleven direct candidates for `composer-package @ /` and five for `repository-governance @ /`. Neither Profile extends another. Documentation Lifecycle and Public Contract Evolution are shared, yielding fourteen distinct candidates. All candidate paths and required metadata were verified at the Adoption Commit.

The root is the standalone `maatify/php-persistence` library, with its own [Composer manifest](../../composer.json), PHP source, database integration tests, and release-facing documentation. The [published Stable `1.0.0`](https://packagist.org/packages/maatify/php-persistence#v1.0.0) exposes a supported public contract, so Public Contract Evolution applies under both activations. The repository-provisioned MySQL and MariaDB integration services do not make this artifact the owner of an externally controlled provider-specific contract. External Provider Verification §1 excludes that candidate. The `composer-package` Profile retains its structural reference to it for Stage 1. PHP Runtime Security §1 applies the Standard to a Scope that owns automated CI or release qualification of a standalone reusable Composer package, which this root does; the library has no Deployable Project Host runtime, so its §3 obligations do not attach to this Scope.

The applicable union contains thirteen Standards. All relative file references from those Standards close within the final Pinned Sets, except the Profile's structural reference to the excluded External Provider Verification candidate. No additional Standards, Operational Assets, or mixed pins are used.

**Upgrade candidate base `18dec6dd08b9dfb46cc51873b70e66a61d6541b5` (unmerged; `main` was pinned at `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`).** The Control Set changed in one file: `composer-package` `5.0.0` became `6.0.0`, which adds the new Standard as a direct candidate. `repository-governance` and the Standards Adoption Standard are byte-identical at both commits. Four pinned files changed and one was added; the other ten pinned files are unchanged. The Owner approved the Composer Package and CI Workflow major versions and the Package Building patch version in the [central transition record](https://github.com/Maatify-ltd/php-engineering-standards/issues/229#issuecomment-7295467573), and the central merge is recorded in the [post-merge reconciliation](https://github.com/Maatify-ltd/php-engineering-standards/issues/229#issuecomment-7298454118).

**Frozen version checks.** The ten unchanged artifacts are byte-identical at `028ae948ee1750d7ecb212991dd70049cd42d079` to the blobs of the unmerged candidate `18dec6dd08b9dfb46cc51873b70e66a61d6541b5`. That candidate was proposed in this pull request ([DEC-042](../decisions/DEC-042-standards-upgrade-to-18dec6d.md), superseded) and never merged; the pin on `main` before this upgrade is `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`. No completed adoption or Freeze of `18dec6d` is claimed. The central record states that no consumer was migrated and no new Freeze event is claimed for the changed versions, so this adoption records their blobs without asserting a freeze: `std-composer-package` `10.0.0`, `std-ci-workflow` `10.0.0`, `std-package-building` `7.1.1`, `composer-package` `6.0.0` and `std-php-runtime-security` `1.0.0`. The Owner treats the earlier `9.0.0`, `9.0.0`, `7.1.0` and `5.0.0` blobs as used, and none of them is pinned here any longer, so no frozen-content mismatch exists.

The full source inventory, the prior pinned baseline and the Owner authorization are recorded in [DEC-043](../decisions/DEC-043-standards-upgrade-to-028ae94.md).
