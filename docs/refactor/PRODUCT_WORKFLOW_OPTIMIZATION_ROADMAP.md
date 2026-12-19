# Product Workflow Optimization Roadmap

Historical roadmap dated August 2, 2026. Use the [work register](../WORK_PROGRAM.md) for current priorities and [installed state](../PROJECT_STATE.md) for releases.

## Goal

Preserve visit context, show one clear next action, keep exceptions visible and leave each fact with its owning service.

## Operating Loops

| Workflow | Sequence |
|---|---|
| Visit | Schedule → arrive → chair → checkout → complete |
| Care | Finding → proposal → acceptance → performance → completion |
| Checkout | Review work → invoice selected charges → pay or defer → follow up |
| Recall | Due, missed or cancelled → contact → reschedule |
| Supply | Low stock → reorder → receive → movement and payable |
| Communication | Governed template → queue → dispatch → delivery or opt-out evidence |
| Governance | Permissions, tenant boundaries, audit, signatures and exceptions throughout |

## Completed Foundations

Phases 1–3 cover the [visit and procedure lifecycle](PATIENT_CLINICAL_WORKFLOW_PLAN.md) and [checkout boundary](CLINICAL_FINANCE_TRACEABILITY_PLAN.md).

## Next Phases

The original phase numbers describe proposals. They confer no approval or completion status.

### Phase 4 - Signed Clinical Notes

[Clinical state](../CLINICAL_CURRENT_STATE.md#implemented-workflow) records the implemented signature, addendum, print and documentation queue rules. The [signing decision](../DECISIONS.md#2026-08-02---signed-clinical-notes-are-immutable-and-corrected-by-addendum) limits attestation to the examination note.

### Phase 5 - Recall and Unscheduled Work

[Accepted care and missed visits](../CLINICAL_CURRENT_STATE.md#implemented-workflow) have scheduling handoffs. [Recall and contact history](../CLINICAL_CURRENT_STATE.md#remaining-clinical-work) remain open. Any WhatsApp contact must follow [governed dispatch](../WHATSAPP_CURRENT_STATE.md).

### Phase 6 - Ordering and Receiving

- Convert reorder lines to supplier orders.
- Partial receiving and inventory movement.
- Explicit supplier payable linkage.

### Phase 7 - Management

- Provider production versus collections from allocations.
- Chair utilization, checkout completion, recall recovery, unsigned notes, and stock-order performance.
- Doctor-facing summaries remain short; specialist evidence remains in modules.

### Phase 8 - Patient Access and Front Office

- Digital intake and medical-history updates.
- Patient portal for appointments, plans, documents, statements, and payments.
- Online booking, self-check-in, waitlist, and governed two-way communication.

### Phase 9 - Dental Depth and Interoperability

- Perio charting, mixed dentition, referral closure, and tooth/procedure-linked imaging.
- Evaluate licensed CDT/SNODENT terminology and country-specific insurance/claims requirements.
- Define FHIR/CDA dental exchange and safe data export before adding integrations.

### Phase 10 - Release Assurance

- MFA, login/API throttling, backup restoration drills, incident response, monitoring, and external security assessment.
- Repair the full test harness and add browser coverage for English/Arabic, permissions, clinic-day workflows, and accessibility.
- Run observed role-based usability pilots and measure task completion, errors, and training time before claiming ease of use.

## Product Rules

- One owner for each fact and one primary action per stage.
- Use drawers for contextual medium forms and full pages for complex review or reconciliation.
- Every handoff retains source context and a safe return path.
- Never auto-sign, auto-complete clinical work, auto-bill, force payment, or calculate finance/permissions in views.
- Irreversible clinical/financial transitions record actor, time, and reason.

## Deferred QA

Retain these acceptance scenarios. Check the [recorded results](../WORK_PROGRAM.md) before assigning coverage. Live work requires separate authorization.

- Production clinic-day workflow in English/Arabic and view-only/edit roles.
- Treatment intent with optional inventory/charge capture and completion.
- Accepted Treatment → canonical booking → linked Appointment → queue removal in English and Arabic. The original scenario used a popup.
- Appointment -> Examination -> Treatment -> invoice/payment -> checkout trace.
- Clean, blocked, and acknowledged checkout completion, including AJAX and activity evidence.

The full research and phase evidence remains available in Git history.
