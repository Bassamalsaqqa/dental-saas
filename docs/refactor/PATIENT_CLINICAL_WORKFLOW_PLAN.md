# Patient Clinical Workflow Contract

Original contract dated August 2, 2026. See [clinical state](../CLINICAL_CURRENT_STATE.md) for implementation and release evidence.

## Goal

Let a doctor complete a patient visit quickly without losing context or mixing clinical truth with financial records.

## Daily Flow

1. Confirm identity, alerts, medications, visit reason and relevant images.
2. Record complaint, history, findings, diagnosis, prognosis, recommendations and notes.
3. Review the baseline chart and record visit overrides.
4. Plan or start Treatment with patient, examination, tooth and provider context. Capture a charge only by explicit choice.
5. Complete the clinical record independently of chart color or billing.
6. Review work, invoice selected captured charges, record or defer payment and schedule follow-up.

Allow consultation-only, emergency, no-treatment, multi-visit, referral, declined-care and follow-up paths.

## Record Ownership

Use the [record ownership table](../CLINICAL_CURRENT_STATE.md#working-model) and [financial chain](CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain). Keep the clinical encounter distinct from a [later scheduled visit](../DECISIONS.md#2026-08-02---original-encounter-and-scheduled-treatment-visit-are-separate-facts).

## Odontogram Rules

- Patient context edits baseline state.
- Examination context requires `examination_id` and writes only visit overrides.
- Effective visit chart layers overrides over baseline without copying or mutating untouched baseline rows.
- Resetting an override reveals the intact baseline.
- Contract snapshots remain frozen.
- Tooth findings may hand patient/examination/tooth context to Treatment, but never infer procedure, provider, fee, completion, or invoice.

## Procedure and Checkout Rules

Follow the [procedure and checkout rules](../CLINICAL_CURRENT_STATE.md#implemented-workflow) and [safety boundaries](../CLINICAL_CURRENT_STATE.md#safety-boundaries). Require explicit plan/start intent, explicit server-owned inventory and charge capture, and audited reasons for checkout exceptions.

## Deferred Capabilities

See [remaining clinical work](../CLINICAL_CURRENT_STATE.md#remaining-clinical-work) for the open scope.

## Verification

Require these results for acceptance.

- Baseline remains unchanged after visit chart writes.
- Context survives Appointment -> Examination -> Treatment -> checkout handoffs.
- Clinical and financial statuses remain independent and traceable.
- Full-page and drawer forms use canonical endpoints and preserve tenant/permission/CSRF rules.
- English/Arabic and view/edit permission paths are tested.
- Clinical, finance, appointment, and App API regression suites pass.

The external research and full prior specification remain available in Git history.
