# Clinical and financial traceability

## Canonical chain

[Clinical records](../CLINICAL_CURRENT_STATE.md#working-model) own encounter findings, procedure state and consent. For Treatment, only [explicit charge capture](../DECISIONS.md#2026-05-19---clinical-finance-traceability-requires-charge-capture-layer) establishes billable work. Never infer it from a booking, tooth, plan or screen state.

Trace selected Treatment charges to invoices (patient obligation), dated receipts and refunds (money in and out), provider allocations and payouts (share owed and paid), and inventory usage (material cost). Keep supplier bills separate. Show charges, paid, balance due and links in both directions. Keep calculations, treasury and reconciliation in [Finance](../FINANCE_CURRENT_STATE.md).

## Proposed sequence

1. Link invoice items to captured lines once, within one clinic and patient. Freeze source, encounter, procedure, service date, quantity, price, discount, tax, provider and currency.
2. Allocate partial and multiple payments, refunds and adjustments by line with append-only evidence. Preserve clinical facts, original receipts and replay identity.
3. Separate production, collections, contractual share, paid and outstanding by provider and currency. Require explicit policy for overpayments, insurance responsibility, claims and write-offs. Stabilize ledgers before journal export.

Enforce clinic concealment, CSRF, permission, PlanGuard, server validation, audit and private storage. Never backfill ambiguous history. Verify the Money Trail against canonical totals both ways in EN/AR, including multiple and guest providers, mixed currencies, partial payments, refunds, adjustments, no-charge care, manual entries and cross-tenant denial. Include clinical, finance and App API regressions.
