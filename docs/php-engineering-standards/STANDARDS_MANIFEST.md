# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `14505abd4e3790a02c0e0830aa3bd273ebbc0e70`
- **Adoption Date:** `2026-12-02`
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
| `std-ci-workflow` | `10.1.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact CI verifies the reusable package. |
| `std-php-runtime-security` | `1.0.0` | [PHP_RUNTIME_SECURITY_STANDARD.md](standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) | `composer-package @ /`. The package owns automated CI and release qualification of a standalone reusable Composer library. |
| `std-library-presentation` | `7.0.1` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Standalone library presentation and distribution. |
| `std-testing` | `5.1.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Package-owned verification, including repository-provisioned database integration. |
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

**Upgrade from `028ae948ee1750d7ecb212991dd70049cd42d079` (the previous pin on `main`).** The Control Set is byte-identical at both commits: `std-standards-adoption` `5.0.2`, `composer-package` `6.0.0` and `repository-governance` `4.0.0`, with the same activations at `/`. Of the sixteen pinned files, fourteen are byte-identical and two changed: `std-ci-workflow` `10.0.0` became `10.1.0` (blob `52ffc7124f6f0244e0ca7f2e64d7781ac84ab78a` to `10b3cecb01346db9de9a584bd4bf0e0e1b7feb37`) and `std-testing` `5.0.0` became `5.1.0` (blob `f2ab8669841fccbbc2bc05c7eb9a077dee0d2120` to `55f69fa37508d23556b61a046eb6decac6609cd4`). The central merge is [Standards #232](https://github.com/Maatify-ltd/php-engineering-standards/pull/232), reconciled at the Adoption Commit with its exact-main CI and post-merge verification. The earlier `10.0.0` and `5.0.0` blobs are no longer pinned.

**Frozen version checks.** The fourteen unchanged files match the blobs of the previous pin, so no frozen-content mismatch exists. The previous record's statement stands: the unmerged candidate `18dec6dd08b9dfb46cc51873b70e66a61d6541b5` ([DEC-042](../decisions/DEC-042-standards-upgrade-to-18dec6d.md), superseded) was never adopted, and the changed `10.0.0`, `10.1.0`, `5.0.0` and `5.1.0` blobs are recorded here without asserting a Freeze that the central record does not claim. `std-composer-package` `10.0.0`, `std-package-building` `7.1.1`, `composer-package` `6.0.0` and `std-php-runtime-security` `1.0.0` keep the identities recorded for [DEC-043](../decisions/DEC-043-standards-upgrade-to-028ae94.md).

The full source inventory, the prior pinned baseline and the authorization are recorded in [DEC-046](../decisions/DEC-046-standards-upgrade-to-14505ab.md), which supersedes [DEC-043](../decisions/DEC-043-standards-upgrade-to-028ae94.md).
