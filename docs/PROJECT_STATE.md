# Project state

Verified December 13, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default and release branch `release/production-20261017`. |
| Installed source | [3518093fd5dfe49cc625bc5c50cd83b5ceb66dbc](https://github.com/Bassamalsaqqa/dental-saas/commit/3518093fd5dfe49cc625bc5c50cd83b5ceb66dbc), tree `f85fd2cec531d0338301bb8dad81a0443f93283c`. The release record is a separate documentation commit. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, original front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP 8.3.37 and MariaDB 12.3.4 at release. 74 tables / 87 migration records. Verified the three approved migrations and unchanged settings and environment. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. All clinics use clinic hours, qualified doctors and named rooms. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

Historical GitHub `main` at `485a1982` has its own rights and license commit. Preserve both branches, the four archive tags and the production tag. Compare changes with the **installed commit**, even when the release branch has advanced.

## Installed implementation at 3518093f

- **Clinic workflows.** Native CI4 Studio views use shared controls, localized icons, list defaults of 100, single-layer Settings and patient navigation, filled secondary actions and searchable patient and statement account selection. The patient registry no longer depends on the remote DataTables scripts. [Studio component guide](UI_STUDIO_COMPONENTS.md).
- **Scheduling.** Hours links directly to doctor and room setup and shows booking readiness. Active qualified clinic members use clinic hours even without login access. Managers complete missing setup before new bookings. Routine conflict-free saves use the existing locked writers. Changes affecting visits retain review. Ordinary creation and authorized schedule corrections support past, ongoing and future visits. Linked changes require a reason and preserve original evidence. Completed visits stay completed without reserving a future slot. Procedure scheduling retains upcoming-only rules. A confirmed save survives a failed refresh. An uncertain result must be reconciled on the submitted date before retry. [Scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
- **Clinical evidence.** Treating doctors are recorded separately from creators, signers and payees. Linked visits preserve patient and scheduling evidence. The doctor workspace uses effective appointments, clinical records and explicit employee links under existing permissions. Retrospective entry never backdates the audit or automatically completes, bills or sends stale confirmations. Patient and clinical readers without Finance permission cannot see financial history. [Clinical state](CLINICAL_CURRENT_STATE.md).
- **Finance.** `finance:view` grants the five clinic totals. Detailed reports, export, settlement and mutation retain separate authority and entitlements. Dated receipts and obligations drive balances. Statements open on full history. Bills default unpaid. Recording stock does not pay a supplier. Explicit employee identities are optional on new salary bills. Never match historical names automatically. [Finance state and limits](FINANCE_CURRENT_STATE.md).
- **Boundaries.** Preserve tenant membership, permissions and subscription enforcement, separate global operations, web CSRF and stateless Bearer API behavior. Keep the pinned Tailwind artifact. See [AGENTS.md](../AGENTS.md), [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) and [API contract](API_CONTRACT.md).

## Recovery and evidence

The 155-path release preserved all 10,255 original rows and 84 original migration entries. The three December 13 migrations made login credentials optional for inactive people, added nullable clinical attribution and created the clinic doctor–employee link table. No historical attribution or links were inferred. The live schema, history and settings fingerprints matched immediately after expansion and after authenticated checks.

- Checkpoint `denta-checkpoint-20261213T145726Z` restored 73 tables, 84 migrations, 10,255 rows and 145 durable file entries on a private socket. SQL and files streamed sequentially. Plaintext teardown passed. Keep encrypted material, separate key, attestations and restore proofs.
- Six authenticated routes passed in both languages. The public gate was revoked and disposable cookies retired. A transient CSS mismatch cleared on recheck. All 11 assets matched at both plain and versioned URLs. API denial and public containment passed. Only the root rewrite overlay differs from Git.
- Private evidence is in `~/.denta-release-3518093f/preparation/`, `~/.denta-restore-verify-3518093f/` and `~/recovery-backup-dental-3518093f/`. Preserve the separate key, Hostinger stage and vault. The private ref `refs/recovery/3518093f` points at pre-expansion tree `0ddaf268` and is **ineligible after migration**. Future packets require fresh authorization, compatible readers and a current verified checkpoint. See [operations](OPERATIONS_RUNBOOK.md#controlled-production-release).
