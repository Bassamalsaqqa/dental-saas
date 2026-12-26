# Clinical records

[Installed release and activation](PROJECT_STATE.md) · [Visit contract](refactor/PATIENT_CLINICAL_WORKFLOW_PLAN.md) · [Acceptance scenarios](refactor/PRODUCT_WORKFLOW_OPTIMIZATION_ROADMAP.md#deferred-qa)

## Working model

| Record | Authority |
| --- | --- |
| Appointment | Server-owned schedule and stage. Booking creates no charge. Preserve the encounter ID on linked records. |
| Patient chart | Baseline. Color or status alone proves no diagnosis, procedure, completion, provider or fee. |
| Examination | Narrative, structured findings and visit overrides. Opening the visit chart leaves baseline intact. |
| Treatment | Explicit plan/start, doctor, teeth, dates and append-only procedure history. Optional stock usage and charges commit together with treatment. |
| Contract | Presented or accepted plan, items, frozen chart, consent and signature. Acceptance creates no revenue. |
| [Finance](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain) | Charges through receipts, refunds, allocations, payouts and calculations. Private attachments have no financial effect. |

## Implemented workflow

- New examinations, treatments and prescriptions require a clinic doctor even without booking or charge. Recheck eligibility and visit evidence under lock. Audit permitted changes on unlocked, unbilled work and synchronize procedure attribution. Keep [treating doctor, booked doctor, creator, signer, addendum author](../tests/unit/PatientWorkflowRoutingHttpTest.php) and payee distinct.
- [Alerts](../app/Services/PatientMedicalAlerts.php) require a directly signed-in eligible clinician, `patients:view` and view/create/edit in examinations, treatments or prescriptions. Separate positive answers, history and allergies. Blank answers prove no assessment. Earlier examination narrative stays read-only. PR 32 preserves even summary-like text through explicit answer changes and clearing. No historical repair. [EN/AR sign, Details and Print evidence](WORK_PROGRAM.md#clinical-evidence).
- [Documentation](../app/Services/ClinicalDocumentationQueueService.php) links completed unsigned notes from Dashboard. Registry includes earlier pending/in-progress drafts and signed filtering. Completion retains omitted notes. With `examinations:edit`, explicitly [attest](../app/Services/ExaminationNoteGovernanceService.php) once per completed note. Freeze snapshot, actor, time and SHA-256. Block edits, repeat completion and deletion. Same grant permits attributed, reasoned, append-only addenda chained from signature through each entry. Verify Details and Print. Other records and charts retain independent lifecycles.
- [Accepted care](../app/Services/AcceptedTreatmentQueueService.php) requires `treatments:edit` to accept proposed/presented work. Dashboard counts unscheduled accepted procedures. Registry previews eight then pages all. With `appointments:create`, [book](../app/Services/TreatmentProcedureIntegrationService.php) an upcoming same-patient visit. Atomically set `scheduled_appointment_id` and advance accepted to scheduled. Keep original `appointment_id`.
- Checkout reviews work, charges, invoices, payments and legacy links. Complete clean visits directly. Record exception acknowledgement and reason in appointment activity. [Recovery](../app/Services/AppointmentRecoveryQueueService.php) covers cancelled/missed visits across 30 clinic days including today. Show earliest future booking before authorized same-patient rebooking. Preserve original visit and list context.

## Safety boundaries

Enforce clinic scope, CSRF, grants, PlanGuard, private storage and audit. Never guess missing content, links or attribution, promote findings silently, bulk-sign or automate diagnosis, recommendations, signing, completion, billing or payment.

[Clinical retries](../app/Libraries/ClinicalFormRetry.php) isolate rejected examinations, treatments and prescriptions by session, clinic, actor, impersonation context, tab token and path. Single use, three minutes. Language rotation preserves expiry. Recheck original patient and doctor. [Handoff cases](../tests/unit/ClinicalHandoffWorkflowHttpTest.php).

### Local candidate on `c11a95fe`

- Compare reviewed values under lock, including same-second changes. Reject stale edits, signing and [commands](../app/Services/ClinicalActionRevision.php) for review. Include relevant procedure, usage and billing evidence. [Chart selections](../app/Services/OdontogramReview.php) require complete, distinct teeth and matching effective revisions. Baseline changes require `patients:edit`, visit changes `examinations:edit`.
- Staff contract view/print requires `patients:view`, changes and signing `patients:edit`. [Draft edits](../app/Services/TreatmentContractDraft.php) check locked terms, items and snapshot. Retain omitted terms, manual total, currency, unchanged lines and frozen chart. Require complete input and each stored ID exactly once, including explicit removals. Merge only confirmed teeth. Never substitute live findings for empty, missing or unreadable evidence. Confirm drawing replacement separately. [Staff and kiosk consent](../app/Services/ContractSigningService.php) require reviewed content and visible ink for fresh signatures. Preserve verified originals on exact retries. Stop for changed or partial evidence.

## Remaining clinical work

[Open work](WORK_PROGRAM.md#task-index) includes reasoned correction, reopening and cancellation UI, recall dates and contact history, periodontal and mixed dentition charts, referral tracking, controlled promotion, tooth/procedure imaging, longitudinal reports and clinical review of signing, attribution and alert access. [Procedure transitions](../app/Services/ClinicalProcedureLifecycleService.php) already require reasons for rejection, referral and cancellation. Terminal states stay closed.

## Treatment storage recovery

PR 22 shipped the [forward-only widening](../app/Database/Migrations/2026-10-29-120000_WidenTreatmentTypeStorage.php) on October 30, 2026. The eight-key ENUM rejected 41/43 keys. Only that column became `VARCHAR(100)`. Keep strict validation and historical bytes without classification, remapping or automatic charges. [All 43 create/edit/read/filter cases](ui-evidence/product-ux/treatment-storage.json) used a synthetic clone with 67 tables, 26 foreign keys, actual indexes and zero triggers.

**Do not rerun or narrow.** [Recovery](OPERATIONS_RUNBOOK.md#treatment-type-migration-recovery-constraints-already-deployed-in-pr22) requires standalone DDL, exact metadata, known keys and supported indexes. WRITE lock blocked reads and writes through snapshots and COPY ALTER. Local and Hostinger timings were rehearsals. Automatic down refuses narrowing. Keep wider storage on compatible rollback. Further schema work requires separate approval.
