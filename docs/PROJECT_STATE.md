# Project state

Verified December 13, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default and release branch `release/production-20261017`. |
| Installed source | [f475a10bf87c461e03b7adb96f3140215dd9136e](https://github.com/Bassamalsaqqa/dental-saas/commit/f475a10bf87c461e03b7adb96f3140215dd9136e), tree `111e13a212e947cdd0961ffb36b9ca89fa699c78`. The release record is a separate documentation commit. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, original front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP 8.3.37 and MariaDB 12.3.4 at release. 74 tables / 87 migration records. Source-only update with unchanged schema, history, settings and environment. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. All clinics use clinic hours, qualified doctors and named rooms. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

Historical GitHub `main` at `485a1982` has its own rights and license commit. Preserve both branches, the four archive tags and the production tag. Compare changes with the **installed commit**, even when the release branch has advanced.

## Installed implementation at f475a10b

- **Clinic workflows.** Native CI4 Studio views use shared controls, localized icons, list defaults of 100, single-layer Settings and patient navigation, filled secondary actions and searchable patient and statement account selection. The patient registry no longer depends on the remote DataTables scripts. [Studio component guide](UI_STUDIO_COMPONENTS.md).
- **Scheduling.** Hours links directly to doctor and room setup and shows booking readiness. Active qualified clinic members use clinic hours even without login access. Managers complete missing setup before new bookings. Routine conflict-free saves use the existing locked writers. Changes affecting visits retain review. Ordinary creation and authorized schedule corrections support past, ongoing and future visits. Linked changes require a reason and preserve original evidence. Completed visits stay completed without reserving a future slot. Procedure scheduling retains upcoming-only rules. A confirmed save survives a failed refresh. An uncertain result must be reconciled on the submitted date before retry. [Scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
- **Doctor profile.** Managers can correct eligible local doctor details and grant, suspend or resume login without creating another identity or changing roster eligibility. Shared and privileged accounts retain ownership restrictions. The profile supports explicit employee creation or linking, salary entry, dated statements and paid and outstanding salary by currency alongside shares.
- **Clinical evidence.** New examinations, treatments and prescriptions require a doctor even without a booking or charge. Corrections are audited and respect signed and invoiced evidence. Treating doctors are recorded separately from creators, signers and payees. Linked visits preserve patient and scheduling evidence. The doctor workspace uses effective appointments, clinical records and explicit employee links under existing permissions. Retrospective entry never backdates the audit or automatically completes, bills or sends stale confirmations. Patient and clinical readers without Finance permission cannot see financial history. [Clinical state](CLINICAL_CURRENT_STATE.md).
- **Finance.** `finance:view` grants the five clinic totals. Detailed reports, export, settlement and mutation retain separate authority and entitlements. Dated receipts and obligations drive balances. Statements open on full history. Bills default unpaid. Recording stock does not pay a supplier. Explicit employee identities are optional on new salary bills. Never match historical names automatically. [Finance state and limits](FINANCE_CURRENT_STATE.md).
- **Boundaries.** Preserve tenant membership, permissions and subscription enforcement, separate global operations, web CSRF and stateless Bearer API behavior. Keep the pinned Tailwind artifact. See [AGENTS.md](../AGENTS.md), [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) and [API contract](API_CONTRACT.md).

## Recovery and evidence

The 43-path source-only release preserved all 10,258 rows, schema definitions, migration history and protected files before and after authenticated checks. The three migrations installed with `3518093f` remain in place.

- Checkpoint `denta-checkpoint-20261213T204139Z` restored 74 tables, 87 migrations, 10,258 rows and 147 durable entries on a private socket. Only the display order of two named prescription foreign keys differed. Exact definitions matched after normalizing that order. Sequential SQL and file streams, verified plaintext teardown.
- Six authenticated routes passed in both languages under maintenance. After reopening, 13 authenticated pages, API denial (401 JSON), public containment and gate revocation passed. The Denta+ CDN served an older unversioned contextual workspace script. After a CDN-only purge all seven checked assets matched at plain and versioned URLs. Disposable cookies retired.
- Preserve `~/.denta-release-f475a10b/`, `~/.denta-restore-verify-f475a10b/`, `~/recovery-backup-dental-f475a10b/`, the separate key, Hostinger stage and vault. Recovery ref `refs/recovery/f475a10b` points to compatible tree `f85fd2ce`. Future releases require fresh authorization and checkpoint verification. See [operations](OPERATIONS_RUNBOOK.md#controlled-production-release).
