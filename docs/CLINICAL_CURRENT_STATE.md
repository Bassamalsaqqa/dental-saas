# Clinical Current State

Use [PROJECT_STATE](PROJECT_STATE.md) to identify the installed release. The [visit contract](refactor/PATIENT_CLINICAL_WORKFLOW_PLAN.md) defines the workflow and [acceptance scenarios](refactor/PRODUCT_WORKFLOW_OPTIMIZATION_ROADMAP.md#deferred-qa) retain the original review scope.

## Treating doctor (2026-12-13)

New examinations, treatments and prescriptions require a clinic doctor even without an appointment or charge. Keep the creator, signer, booked doctor and financial allocation separate. Revalidate visit evidence and clinician eligibility under lock. Audit authorized changes on unlocked, unbilled work and keep procedure attribution in sync. Never infer missing historical attribution.

## Working Model

| Record | Authority |
|---|---|
| Appointment | Schedule and visit stage. Booking alone has no financial effect. |
| Patient odontogram | Current baseline. Tooth status or color alone establishes no diagnosis, procedure, completion, provider, fee or bill. |
| Examination | Encounter findings, narrative and visit chart overrides layered over baseline. |
| Treatment and procedure | Explicit intent, provider, teeth, dates, lifecycle, stock use and optional charge capture. |
| Treatment contract | Presented or accepted plan, consent, signature, items and frozen chart snapshot. Acceptance creates no revenue. |
| [Finance](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain) | Charges, invoices, receipts, refunds, allocations, payouts and money calculations. |
| Attachments | Private clinic files with no financial effect. |

## Implemented Workflow

The [installed release](PROJECT_STATE.md) includes these workflows.

- **Visit and checkout.** Appointment stages are server-owned. An examination can open its visit chart without changing baseline. Treatment records plan/start intent and append-only procedure history. Optional inventory and charge lines commit with Treatment. New visit-linked records preserve the appointment ID. Checkout reviews work, charges, invoices, payments and legacy links. A clean visit can complete directly. Exceptions require acknowledgement and a reason in appointment activity.
- **[Signed notes](../app/Services/ExaminationNoteGovernanceService.php).** An authenticated clinic user with `examinations:edit` explicitly attests once to a completed examination. Store the immutable snapshot, actor, time and SHA-256 hash. Reject edits, repeat completion and deletion. The same permission governs reasoned, attributed, append-only addenda chained to the signature and then the previous entry. Print includes the verified evidence. Signing covers only the examination note. Procedures, charts, prescriptions, contracts, attachments and finance retain separate lifecycles.
- **[Documentation queue](../app/Services/ClinicalDocumentationQueueService.php).** The dashboard links to completed unsigned notes. The examination registry also lists earlier `pending` and `in_progress` drafts and can filter signed notes. Never infer missing content or bulk-sign.
- **[Accepted care](../app/Services/AcceptedTreatmentQueueService.php).** Explicit acceptance of proposed or presented work requires `treatments:edit`. The dashboard counts accepted treatment procedures without a scheduled visit. The treatment registry previews eight. View all opens the paged queue. With `appointments:create`, staff can book an upcoming visit for the same patient. [Booking](../app/Services/TreatmentProcedureIntegrationService.php) atomically sets `scheduled_appointment_id` and advances `accepted` to `scheduled` while preserving the original `appointment_id`.
- **[Visit recovery](../app/Services/AppointmentRecoveryQueueService.php).** The dashboard links to cancelled and missed visits over 30 clinic days including today. If a patient has a future booking, the earliest appears before the rebooking action. Authorized staff can rebook the same patient while preserving the original visit and list context.

### Unsigned examination history

At `5b69670e`, omitted or unchanged answers preserved the narrative. Explicit edits could still replace it. The installed correction at `d10afd1b` keeps the narrative independent. [PR 32 checks](WORK_PROGRAM.md#clinical-evidence) verified separate structured updates through clearing, signing, Details and Print in EN/AR. The change preserves existing narratives, including text matching a generated summary. No historical repair was performed.

[Validation retries](../app/Libraries/ClinicalFormRetry.php) for examinations, treatments and prescriptions expire after three minutes. Each token is single-use and bound to the session, clinic, actor, impersonation mode and form path. Switching language rotates the retry token without extending the deadline. Edits recheck the original patient and treating doctor before saving. Completing a draft preserves omitted notes. Signed Details and Print use verified evidence. See the [handoff cases](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) for retry and tab isolation. [Selected patient alerts](../app/Services/PatientMedicalAlerts.php) require patient viewing, a clinical grant and an eligible clinician operating directly in their clinic. Show positive answers, earlier patient history and allergies separately. Unanswered questions cannot establish a completed assessment. Earlier examination narrative is separate and read-only in the form.

## Safety Boundaries

Enforce clinic scope, CSRF, permissions, PlanGuard, private storage and activity logging. Never automate diagnosis, recommendations, signing, completion, billing or payment. Preserve legacy links without guessing missing ones. Never promote visit findings silently or infer completion or revenue from conditions or accepted plans.

## Remaining Clinical Work

- Reasoned correction, reopening and cancellation UI. [Procedure transitions](../app/Services/ClinicalProcedureLifecycleService.php) already require reasons for rejection, referral and cancellation and reject transitions out of terminal states.
- Recall rules, due dates and contact-attempt history.
- Periodontal charting, mixed dentition, referral tracking, controlled baseline promotion, tooth/procedure imaging and longitudinal reports.
- Clinical review of signing scope, attribution and the audience for patient alerts. The [visit and correction regression](../tests/unit/PatientWorkflowRoutingHttpTest.php) distinguishes the booked doctor, treating doctor, creator, signer and addendum author. See [remaining work](WORK_PROGRAM.md#task-index).

## Treatment catalog storage correction (deployed in PR22)

The eight-key ENUM rejected 41 of 43 catalog keys. The [forward-only migration](../app/Database/Migrations/2026-10-29-120000_WidenTreatmentTypeStorage.php) shipped October 30, 2026. It widened only that column to `VARCHAR(100)`, retaining strict validation and historical bytes without remapping, autocharging, classifying or rewriting records. [Before/after and all 43 routed create, edit, read and filter checks](ui-evidence/product-ux/treatment-storage.json) used a synthetic clone with all 67 tables, 26 foreign keys and actual indexes. The inspected schema had zero triggers.

Do not rerun the migration. [Recovery constraints](OPERATIONS_RUNBOOK.md#treatment-type-migration-recovery-constraints-already-deployed-in-pr22) cover standalone DDL, exact metadata, known keys and supported indexes. The treatment-table WRITE lock paused reads and writes through snapshots and COPY ALTER. Local and Hostinger timings were rehearsals. Automatic down refuses narrowing. Preserve the wider column on compatible source rollback. Any further schema work needs separate approval.
