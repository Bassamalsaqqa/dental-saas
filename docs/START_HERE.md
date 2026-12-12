# Documentation Start

This is the authoritative active document map for Denta+. Read only the documents relevant to your task; obsolete historical chronology belongs in Git history rather than current instructions.

## Start Here

Read the [permanent product and workflow specification](../PRODUCT.md) before changing any workflow.

| Need | Source |
|---|---|
| Developer Onboarding & Architecture Boundaries | `DEVELOPER_ONBOARDING.md` |
| Current implementation, release authority & active campaign | `PROJECT_STATE.md` |
| Current Owner task scope, findings and next checkpoint | `WORK_PROGRAM.md` |
| Durable journey guidance and component architecture | `UI_STUDIO_COMPONENTS.md` |
| Historical Owner design reference (read-only; not a restart gate) | Owner-supplied `DentaPlus_StateOfTheArt_UX_Workflow_Theme_System_Codex_Master.md` (read-only original checkout asset; not a tracked file here) |
| Recent implementation history | `CHANGELOG.md` |
| Durable architecture/product decisions | `DECISIONS.md` |
| Local/deployment operations & runbook | `OPERATIONS_RUNBOOK.md`, repository `README.md` |
| SaaS governance & tenant isolation | `SaaS/SAAS_PROGRAM.md`, `SaaS/TENANT_CONTEXT_CONTRACT.md` |
| Public API contract | `API_CONTRACT.md` |
| First-party React App API contract | `APP_API_CONTRACT.md`, `refactor/APP_API_ROUTE_INVENTORY.md` |
| Modernization program & architecture index | `refactor/README.md`, `refactor/DENTA_PLUS_HARDENING_PERFORMANCE_PROGRAM.md` |

## Current release and maintenance

Installed production is `a63d33c1215c1757bdb78607df87d44577c7a9d3` (tree `7377b7b32139ae902c983515b2bd775126d298fe`), with 73 tables / 84 migration records and maintenance OFF (`NORMAL_OPERATION`). `linkedScheduleAmendments` and `employeeSalaryPayees` are ON; `manualAppointmentContacts` remains false. PHP is 8.3.37; observed MariaDB is 12.3.4. The dated Finance workspace, account statements, reasoned linked-visit corrections and optional employee salary accounts are live under existing permissions. Original signed records, treating-clinician attribution and financial receipts remain unchanged; historical salary names are never linked automatically. See [PROJECT_STATE](PROJECT_STATE.md) and [WORK_PROGRAM](WORK_PROGRAM.md) for verification and current recovery boundaries.

The live Hostinger checkout remains historical `main` tracking `origin/main`; do not pull or reconfigure it. Deployment ref is `release/production-20261017`. After the completed additive schema changes, old-source rollback is unsafe: preserve additive data and fix forward. Historical source/recovery refs remain evidence, not current rollback authority.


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
