# Project state

Verified December 18, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default branch `main`. |
| Installed source | [0935a8ced4a2f866e395730d65c851f49a89223c](https://github.com/Bassamalsaqqa/dental-saas/commit/0935a8ced4a2f866e395730d65c851f49a89223c), tree `dc9799531b4d77dcc9b04422844af07403e768c8`. The release record is a separate documentation commit. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, reviewed front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP CLI 8.3.38 and MariaDB 12.3.4 at release. 74 tables / 87 migration records. Source-only update with unchanged schema, history, settings and environment. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. All clinics use clinic hours, qualified doctors and named rooms. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

[PR 30](https://github.com/Bassamalsaqqa/dental-saas/pull/30) preserved both histories, including the historical rights and license commit. Merge `a931d48c` has the installed tree. Preserve archive and production tags. Compare future releases with the **installed commit**.

## Installed implementation at 0935a8ce

- **Clinic workflows.** Native CI4 Studio views use shared controls, localized icons, list defaults of 100, single-layer Settings and patient navigation, filled secondary actions and searchable patient and statement account selection. The patient registry no longer depends on the remote DataTables scripts. [Studio component guide](UI_STUDIO_COMPONENTS.md).
- **Scheduling.** Hours links directly to doctor and room setup and shows booking readiness. Active qualified clinic members use clinic hours even without login access. Managers complete missing setup before new bookings. Routine conflict-free saves use the existing locked writers. Changes affecting visits retain review. Ordinary creation and authorized schedule corrections support past, ongoing and future visits. Linked changes require a reason and preserve original evidence. Completed visits stay completed without reserving a future slot. Procedure scheduling retains upcoming-only rules. A confirmed save survives a failed refresh. An uncertain result must be reconciled on the submitted date before retry. [Scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
- **Doctor profile.** Managers can correct eligible local doctor details and grant, suspend or resume login without creating another identity or changing roster eligibility. Shared and privileged accounts retain ownership restrictions. The profile supports explicit employee creation or linking, salary entry, dated statements and paid and outstanding salary by currency alongside shares.
- **Clinical evidence.** New examinations, treatments and prescriptions require a doctor even without a booking or charge. Corrections are audited and respect signed and invoiced evidence. Treating doctors are recorded separately from creators, signers and payees. Linked visits preserve patient and scheduling evidence. The doctor workspace uses effective appointments, clinical records and explicit employee links under existing permissions. Retrospective entry never backdates the audit or automatically completes, bills or sends stale confirmations. Patient and clinical readers without Finance permission cannot see financial history. [Clinical state](CLINICAL_CURRENT_STATE.md).
- **Finance.** `finance:view` grants the five clinic totals. Detailed reports, export, settlement and mutation retain separate authority and entitlements. Dated receipts and obligations drive balances. Statements open on full history. Bills default unpaid. Recording stock does not pay a supplier. Explicit employee identities are optional on new salary bills. Never match historical names automatically. [Finance state and limits](FINANCE_CURRENT_STATE.md).
- **Boundaries.** Preserve tenant membership, permissions and subscription enforcement, separate global operations, web CSRF and stateless Bearer API behavior. Keep the pinned Tailwind artifact. See [AGENTS.md](../AGENTS.md), [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) and [API contract](API_CONTRACT.md).

## Recovery and evidence

The December 18 source release changed 884 manifest paths and separately replaced the protected front controller after rehearsal. The isolated checkpoint restore verified 74 tables, 87 migration records, 10,333 rows and 218 stored entries. The temporary restore was retired. All 10,333 rows and schema definitions matched before and after authenticated checks under maintenance.

- Each language passed 17 authenticated HTTP page checks including calendar, booking, providers, settings, statements and clinical lists. These checks covered rendered markup only. Maintenance ended and the gate was revoked.
- After reopening, 13 authenticated pages, private-path containment and unauthenticated API denial (401 JSON) passed. Initial external reads found stale unversioned JavaScript. After a site-only CDN purge all 44 tested assets matched at plain and content-hashed URLs.
- Retain the private release packet, encrypted backup, separate key, restore proof, Hostinger stage and vault. Verified recovery ref `refs/recovery/0935a8ce` has tree `111e13a212e947cdd0961ffb36b9ca89fa699c78` from `f475a10b`. Keep prior recovery evidence. Obtain new authorization and a fresh verified checkpoint for any future release. See [operations](OPERATIONS_RUNBOOK.md#controlled-production-release).
