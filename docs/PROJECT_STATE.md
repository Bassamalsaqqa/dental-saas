# Project state

Verified December 13, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default and release branch `release/production-20261017`. |
| Installed source | [8db5e01ca781a6297a01e519c26a88bd0a019b5a](https://github.com/Bassamalsaqqa/dental-saas/commit/8db5e01ca781a6297a01e519c26a88bd0a019b5a), tree `0ddaf2686aef357934dd50ede305fa5834547859`. The release record is a separate documentation commit. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, original front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP 8.3.37 and MariaDB 12.3.4 at release. 73 tables / 84 migration records. Schema, history, settings and environment fingerprints matched before and after deployment. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. Clinic booking policy remains separately controlled. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

Historical GitHub `main` at `485a1982` has its own rights and license commit. Preserve both branches, the four archive tags and the production tag. Compare changes with the **installed commit**, even when the release branch has advanced.

## Installed implementation at 8db5e01c

- **Clinic workflows.** Native CI4 Studio views use shared controls, localized icons, list defaults of 100, single-layer Settings and patient navigation, filled secondary actions and searchable patient and statement account selection. The patient registry no longer depends on the remote DataTables scripts. [Studio component guide](UI_STUDIO_COMPONENTS.md).
- **Scheduling.** Hours links directly to doctor and room setup and shows booking readiness. Eligible doctors inherit clinic hours unless overridden. Routine conflict-free saves use the existing locked writers. Changes affecting visits retain review. Ordinary creation and authorized schedule corrections support past, ongoing and future visits. Linked changes require a reason and preserve original evidence. Completed visits stay completed without reserving a future slot. Procedure scheduling retains upcoming-only rules. A confirmed save survives a failed refresh. An uncertain result must be reconciled on the submitted date before retry. [Scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
- **Clinical evidence.** Preserve original clinician, signatures, timestamps, charge lines and checkout checks. Retrospective entry never backdates the audit or automatically completes, bills or sends stale confirmations. Patient and clinical readers without Finance permission cannot see financial history. [Clinical state](CLINICAL_CURRENT_STATE.md).
- **Finance.** `finance:view` grants the five clinic totals. Detailed reports, export, settlement and mutation retain separate authority and entitlements. Dated receipts and obligations drive balances. Statements open on full history. Bills default unpaid. Recording stock does not pay a supplier. Explicit employee identities are optional on new salary bills. Never match historical names automatically. [Finance state and limits](FINANCE_CURRENT_STATE.md).
- **Boundaries.** Preserve tenant membership, permissions and subscription enforcement, separate global operations, web CSRF and stateless Bearer API behavior. Keep the pinned Tailwind artifact. See [AGENTS.md](../AGENTS.md), [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) and [API contract](API_CONTRACT.md).

## Recovery and evidence

The source-only release changed 73 paths. Under maintenance, comparisons preserved all 10,253 rows and all definitions and migration history. This is a cutover count, not a permanent expected row count. Authenticated checks passed on six routes in both languages. The gate was revoked and disposable cookies retired. Some CDN edges returned stale bytes after reopening. After a Denta+ CDN-only purge, all 14 checked assets matched with and without version parameters. Public API denial and containment checks passed.

- Checkpoint `denta-checkpoint-20261213T005654Z` restored 73 tables, 84 migrations, 10,253 rows and 133 durable file entries on a private socket. SQL and files were streamed sequentially. The plaintext copy was removed. Keep the encrypted checkpoint, separate key, attestations and restore proofs.
- Private operator locations under the original operator home are `.denta-release-8db5e01c/preparation/`, `.denta-restore-verify-8db5e01c/`, `recovery-backup-dental-8db5e01c/` and the separate key store. Hostinger retains the current stage, vault and `refs/recovery/8db5e01c` pointing to compatible tree `f7f1884e71e069019e6a505377d4333e1550f2b0`.
- The December 10 evidence migrations and two approved activations are complete. Do not repeat them, use a 70/82 helper, roll back to pre-expansion source or overwrite newer clinical data. A subsequent release requires separate authorization, current pins, fresh candidate-bound backup and verified isolated restore. See [operations](OPERATIONS_RUNBOOK.md#hostinger-deployment).
