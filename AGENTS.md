# Repository Instructions

Before planning, execution, or review, resolve the governing source from this file, [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md) and its exact pin, and the applicable `ACTIVE` decisions. Read the role, authority and applicability contracts of the pinned [AI Collaboration Workflow](docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) and every section the task needs, in their full meaning and not from a summary, and keep the accumulated applicable set for the task.

For the applicable standards and completed adoption state, use [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md). Adoption, upgrade, or manifest validation must follow the locally pinned [Standards Adoption Standard](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md).

The pinned Operational Skills are under `.agents/skills/`, with Claude adapters under `.claude/skills/`, exactly as the Manifest lists them under `Pinned Operational Assets Set`. They route work to the pinned Standards and own no rule. Do not edit them locally; they change only through an upgrade.

Before planning, execution, or review, also read [DECISIONS_INDEX.md](docs/decisions/DECISIONS_INDEX.md) and the `ACTIVE` decisions that apply to the task scope, as required by the pinned [Decision Governance Standard](docs/php-engineering-standards/standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md).

Project-specific rules or approved exceptions belong in this file. The approved [DEC-031 Real Host Validation exception](docs/decisions/DEC-031-first-stable-real-host-exception.md) applies only to `maatify/php-persistence` at Artifact Scope `/` for first Stable `1.0.0`.

List any path-scoped `AGENTS.md` files here with the paths they govern. No additional `AGENTS.md` files currently apply.
