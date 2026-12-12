# Project state

Verified December 12, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default and release branch `release/production-20261017`. No open pull requests at closure. |
| Installed source | [bc28dca5571ffec7cd93e687c89ede58586f4a8a](https://github.com/Bassamalsaqqa/dental-saas/commit/bc28dca5571ffec7cd93e687c89ede58586f4a8a), tree `f7f1884e71e069019e6a505377d4333e1550f2b0`. Subsequent documentation commits, including `20674994` and this handoff, do not require deployment. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, original front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP 8.3.37 and MariaDB 12.3.4 at release. 73 tables / 84 migration records. Schema, history, settings and environment fingerprints matched before and after housekeeping. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. Clinic booking policy remains separately controlled. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

Historical GitHub `main` at `485a1982` has its own rights and license commit. Preserve both branches, the four archive tags and the production tag. Compare changes with the **installed commit**, even when the release branch has advanced.

## Current implementation

- **Clinic workflows.** Native CI4 Studio views use shared controls, localized icons, list defaults of 100, single-layer Settings navigation and searchable patient selection. The patient registry no longer depends on the remote DataTables scripts. [Studio component guide](UI_STUDIO_COMPONENTS.md).
- **Scheduling.** Eligible doctors inherit clinic hours unless overridden. Routine conflict-free saves use the existing locked writers. Changes affecting visits retain review. Ordinary creation and authorized schedule corrections support past, ongoing and future visits. Linked changes require a reason and preserve original evidence. Completed visits stay completed without reserving a future slot. Procedure scheduling retains upcoming-only rules. A confirmed save survives a failed refresh. An uncertain result must be reconciled on the submitted date before retry. [Scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
- **Clinical evidence.** Preserve original clinician, signatures, timestamps, charge lines and checkout checks. Retrospective entry never backdates the audit or automatically completes, bills or sends stale confirmations. Patient and clinical readers without Finance permission cannot see financial history. [Clinical state](CLINICAL_CURRENT_STATE.md).
- **Finance.** `finance:view` grants the five clinic totals. Detailed reports, export, settlement and mutation retain separate authority and entitlements. Dated receipts and obligations drive balances. Statements open on full history. Bills default unpaid. Recording stock does not pay a supplier. Explicit employee identities are optional on new salary bills. Never match historical names automatically. [Finance state and limits](FINANCE_CURRENT_STATE.md).
- **Boundaries.** Preserve tenant membership, permissions and subscription enforcement, separate global operations, web CSRF and stateless Bearer API behavior. Keep the pinned Tailwind artifact. See [AGENTS.md](../AGENTS.md), [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) and [API contract](API_CONTRACT.md).

## Recovery and evidence

The source-only release changed 78 paths. Under maintenance, comparisons preserved all 10,252 rows and all definitions and migration history. This is a cutover count, not a permanent expected row count. The authenticated checks passed, the gate was revoked and disposable release cookies retired.

- Checkpoint `denta-checkpoint-20261212T150219Z` restored 73 tables, 84 migrations, 10,252 rows and 122 durable files on a private socket. SQL and files were streamed sequentially. The plaintext copy was removed. Keep the encrypted checkpoint, separate key, attestations and restore proofs.
- Private operator locations under the original operator home are `.denta-release-bc28dca5/preparation/`, `.denta-restore-verify-bc28dca5/`, `recovery-backup-dental-bc28dca5/` and the separate key store. Hostinger retains the current stage, vault and `refs/recovery/bc28dca5` pointing to compatible tree `7377b7b32139ae902c983515b2bd775126d298fe`.
- The December 10 evidence migrations and two approved activations are complete. Do not repeat them, use a 70/82 helper, roll back to pre-expansion source or overwrite newer clinical data. A subsequent release requires separate authorization, current pins, fresh candidate-bound backup and verified isolated restore. See [operations](OPERATIONS_RUNBOOK.md#hostinger-deployment).
