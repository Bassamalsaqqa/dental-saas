# Documentation Start

This is the authoritative active document map for Denta+. Read only the documents relevant to your task; obsolete historical chronology belongs in Git history rather than current instructions.

## Start Here

Read the [permanent product and workflow specification](../PRODUCT.md) before changing any workflow.

| Need | Source |
|---|---|
| Developer Onboarding & Architecture Boundaries | `DEVELOPER_ONBOARDING.md` |
| Current implementation and deployment | `PROJECT_STATE.md` |
| Open findings and next bounded task | `WORK_PROGRAM.md` |
| Durable journey guidance and component architecture | `UI_STUDIO_COMPONENTS.md` |
| Historical Owner design reference (read-only; not a restart gate) | Owner-supplied `DentaPlus_StateOfTheArt_UX_Workflow_Theme_System_Codex_Master.md` (read-only original checkout asset; not a tracked file here) |
| Recent implementation history | `CHANGELOG.md` |
| Durable architecture/product decisions | `DECISIONS.md` |
| Local/deployment operations & runbook | `OPERATIONS_RUNBOOK.md`, repository `README.md` |
| SaaS governance & tenant isolation | `SaaS/SAAS_PROGRAM.md`, `SaaS/TENANT_CONTEXT_CONTRACT.md` |
| Public API contract | `API_CONTRACT.md` |
| First-party React App API contract | `APP_API_CONTRACT.md`, `refactor/APP_API_ROUTE_INVENTORY.md` |
| Modernization program & architecture index | `refactor/README.md`, `refactor/DENTA_PLUS_HARDENING_PERFORMANCE_PROGRAM.md` |

## Fresh thread

1. Read [the shared guide](../AGENTS.md), [the product contract](../PRODUCT.md), [the work register](WORK_PROGRAM.md) and [the installed state](PROJECT_STATE.md). Treat old roadmaps as background, not authorization.
2. Run `git status -sb --untracked-files=all`, `git log -1 --oneline`, `git worktree list` and `git ls-remote --symref origin HEAD`. Verify the release ref and compare HEAD with the installed SHA. Preserve unrelated changes. Do not recreate this thread’s agents or reuse expired sessions.
3. Use [local setup](../README.md#local-setup-and-continuing-on-another-machine) and [test tiers](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules). Read the [runbook](OPERATIONS_RUNBOOK.md) before any operations. Private tools and recovery material do not travel with a clone.

## Module State

| Domain | Source |
|---|---|
| Clinical & odontogram workflows | `CLINICAL_CURRENT_STATE.md`, `refactor/PATIENT_CLINICAL_WORKFLOW_PLAN.md` |
| Clinical/finance traceability & ledger | `FINANCE_CURRENT_STATE.md`, `refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md` |
| Cross-module workflow optimization | `refactor/PRODUCT_WORKFLOW_OPTIMIZATION_ROADMAP.md` |
| Entity workspaces & command drawers | `refactor/ENTITY_CENTERED_COMMAND_WORKSPACE_PLAN.md` |
| WhatsApp messaging & notifications | `WHATSAPP_CURRENT_STATE.md` |
| Studio components & journey contracts | `UI_STUDIO_COMPONENTS.md` |
| React frontend boundaries & Lovable guidelines | `refactor/LOVABLE_STRATEGY_CODEX.md`, `DEVELOPER_ONBOARDING.md` |
| Doctor scheduling contract | `SaaS/DOCTOR_SCHEDULING_CONTRACT.md` |
| Control Plane entitlements contract | `SaaS/CP-01_CONTROL_PLANE_ENTITLEMENTS_CONTRACT.md` |

## Assistant Operating Guides

- `../AGENTS.md`: Codex operating rules & shared safeguards.
- `../gemini.md`: Gemini/AGY entry point; follows the shared guide.
- `../CLAUDE.md`: Claude operating guide & shared safeguards.

## Documentation Rules

1. **Contracts preserve detail:** Summaries link to authoritative contracts rather than replicating partial rules.
2. **Current state truth:** `PROJECT_STATE.md` reflects current deployed reality and active engineering boundaries; it is not a chronological log.
3. **Recent history only:** `CHANGELOG.md` retains recent continuation context. Historical development chronology is preserved in Git history.
4. **Append-only decisions:** `DECISIONS.md` records durable architectural choices and is append-only.
5. **Preservation of assets:** Retained accepted evidence (`docs/ui-evidence/`), guardrail configurations (`docs/SaaS/guardrails/`), and operational recovery material are active operational and audit assets, not disposable clutter.
6. **No fabricated evidence:** Do not claim documentation, test suites, or verification evidence not actually present in the repository or recorded receipts.
