# Patient visit contract

1. Confirm identity, alerts, medications, reason and images. Record complaint, history, findings, diagnosis, prognosis, recommendations and notes.
2. Only patient context edits the baseline chart. Require `examination_id` for visit overrides. Layer changes without copying untouched rows. Reset reveals baseline. Freeze contract snapshots.
3. Carry patient, visit, tooth and clinician context into explicit plan or start. Never infer procedure, provider, fee, completion or invoice from chart state. Keep the [original encounter and later booking](../DECISIONS.md#2026-08-02---original-encounter-and-scheduled-treatment-visit-are-separate-facts) distinct.
4. Complete care independently of billing. Review explicit stock use and [captured charges](CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain), invoice selected work, pay or defer and arrange follow-up. Audit checkout exceptions with reasons.

Support consultation only, emergency, no treatment, multiple visits, referral, declined care and follow-up. Follow [clinical ownership, signing and open work](../CLINICAL_CURRENT_STATE.md). Verify baseline preservation, context and independent statuses through [handoff checks](PRODUCT_WORKFLOW_OPTIMIZATION_ROADMAP.md#deferred-qa), [drawers and full pages](ENTITY_CENTERED_COMMAND_WORKSPACE_PLAN.md). Include appointment, clinical, finance and App API regressions.
