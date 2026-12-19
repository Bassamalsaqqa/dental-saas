# Refactor & Modernization Architecture Index

Use [PRODUCT](../../PRODUCT.md) for workflow decisions, [WORK_PROGRAM](../WORK_PROGRAM.md) for assigned work and [PROJECT_STATE](../PROJECT_STATE.md) for installed behavior.

## Per-Document Architecture Disposition

| Reference | Scope |
|---|---|
| [Clinical and finance traceability](CLINICAL_FINANCE_TRACEABILITY_PLAN.md) | [Charge capture decision](../DECISIONS.md#2026-05-19---clinical-finance-traceability-requires-charge-capture-layer), invoice, allocation, payout and inventory cost ownership. Check [finance state](../FINANCE_CURRENT_STATE.md) for implementation. |
| [Entity workspaces](ENTITY_CENTERED_COMMAND_WORKSPACE_PLAN.md) | [Drawer decision](../DECISIONS.md#2026-05-06---entity-workspaces-use-contextual-quick-create-drawers) and canonical web forms. See [Studio](../UI_STUDIO_COMPONENTS.md) for current controls. |
| [Patient clinical workflow](PATIENT_CLINICAL_WORKFLOW_PLAN.md) | Visit, chart and checkout requirements. [Clinical state](../CLINICAL_CURRENT_STATE.md) tracks implementation and gaps. |
| [App API routes](APP_API_ROUTE_INVENTORY.md) | Registered routes and proposed integration sequence under the [session contract](../APP_API_CONTRACT.md). |
| [React and Lovable](LOVABLE_STRATEGY_CODEX.md) | Separate client ownership, Vite deployment layout and auth boundaries. See [onboarding](../DEVELOPER_ONBOARDING.md#1-stack--architecture-boundaries). |
| [Workflow roadmap](PRODUCT_WORKFLOW_OPTIMIZATION_ROADMAP.md) | Historical phases and acceptance scenarios. |
| [Hardening and performance](DENTA_PLUS_HARDENING_PERFORMANCE_PROGRAM.md) | Historical implementation record and measurements. |

## Invariant Rules

Plans grant no release or policy authority. Keep server validation and require explicit decisions for procedure reopening, provider overpayment adjustments or scheduling activation.
