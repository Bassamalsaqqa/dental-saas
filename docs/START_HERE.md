# DENTA+ documentation

## Fresh thread

1. Read the [shared safeguards](../AGENTS.md), [product contract](../PRODUCT.md), [work register](WORK_PROGRAM.md) and [installed release and activation state](PROJECT_STATE.md).
2. Confirm the checkout with `git rev-parse --show-toplevel`, `git status -sb --untracked-files=all`, `git log -1 --oneline` and `git worktree list`. Preserve unrelated work. Verify claims against the relevant source and tests.
3. Record results, gaps and the next bounded task in the existing register. Historical plans, sessions and approvals grant no new authority.

## Find a contract

| Task | Start with |
| --- | --- |
| Prepare a machine or run checks | [Setup](../README.md#local-setup-and-continuing-on-another-machine), [architecture and tests](DEVELOPER_ONBOARDING.md) |
| Release, restore or run jobs | [Operations](OPERATIONS_RUNBOOK.md), [recovery](OPERATIONS_RUNBOOK.md#rollback-guidance) |
| Change a workflow | [Design](../DESIGN.md), [Studio components](UI_STUDIO_COMPONENTS.md), [acceptance checks](../PRODUCT.md#acceptance) |
| Check access | [SaaS governance](SaaS/SAAS_PROGRAM.md), [tenant isolation](SaaS/TENANT_CONTEXT_CONTRACT.md), [Control Plane entitlements](SaaS/CP-01_CONTROL_PLANE_ENTITLEMENTS_CONTRACT.md) |
| Integrate a client | [Public API](API_CONTRACT.md), [session App API and web search](APP_API_CONTRACT.md), [route inventory](refactor/APP_API_ROUTE_INVENTORY.md), [React boundaries](refactor/LOVABLE_STRATEGY_CODEX.md) |
| Schedule or document care | [Clinic time](SaaS/DATETIME_CONTRACT.md), [doctor scheduling](SaaS/DOCTOR_SCHEDULING_CONTRACT.md), [clinical records and charts](CLINICAL_CURRENT_STATE.md) |
| Trace charges and settlements | [Finance](FINANCE_CURRENT_STATE.md), [clinical and financial ownership](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain) |
| Review delivery | [WhatsApp and notifications](WHATSAPP_CURRENT_STATE.md) |
| Trace earlier work | [Append-only decisions](DECISIONS.md), [recent changes](CHANGELOG.md), [architecture and historical plans](refactor/README.md), Git history |
| Use another assistant | [Gemini](../gemini.md) and [Claude](../CLAUDE.md) follow the shared safeguards |

Keep details in their owning contracts. Preserve [acceptance evidence](ui-evidence/), [guardrail inputs](SaaS/guardrails/), private recovery material and read-only Owner references. The original design brief `DentaPlus_StateOfTheArt_UX_Workflow_Theme_System_Codex_Master.md` stays outside Git.
