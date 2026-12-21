# Workflow proposals and acceptance

[Earlier phases](README.md) carry no implementation or release authority. Check [current work](../WORK_PROGRAM.md) and [clinical scope](../CLINICAL_CURRENT_STATE.md). Preserve one primary action, source context and safe return at each handoff. Record actor, time and reason for irreversible changes. Never automate signing, completion, billing or payment.

## Conditions for future work

- Define recall due dates and contact evidence before measuring recovery. Follow [messaging rules](../WHATSAPP_CURRENT_STATE.md) for templates, queue, dispatch, delivery and opt-out.
- Define supplier orders, partial receipts, stock movement, valuation, cancellation and payable linkage. Track order performance, chair use, checkout completion, unsigned notes and [production versus collection](CLINICAL_FINANCE_TRACEABILITY_PLAN.md).
- For proposed intake, portal, online booking, check-in, waitlist or two-way messaging changes, establish patient and guardian identity, consent versions, approval, access to plans, records and statements, and payment scope. Reuse tenant services. Never expose public patient records.
- Require clinical signoff for specialist charting, mixed dentition, referral closure and linked imaging. Check CDT/SNODENT licensing, country-specific insurance and claims requirements, FHIR/CDA exchange and safe export before integration.
- Review MFA, login/API throttling, restore drills, monitoring, incidents and external assessment. Repair test gaps and verify accessibility. Measure completion, errors and training time in observed role-based pilots before usability claims.

## Deferred QA

Check recorded coverage first. Use [isolated fixtures](../DEVELOPER_ONBOARDING.md#database-isolation) for EN/AR clinic days with viewer and editor roles. Live verification needs separate approval.

- Test Treatment intent, optional inventory and charge capture, then explicit completion.
- Book accepted Treatment through canonical booking. Verify the linked appointment and queue removal.
- Trace Appointment → Examination → Treatment → invoice/payment → checkout.
- Test clean, blocked and acknowledged completion, including AJAX responses and activity evidence.
