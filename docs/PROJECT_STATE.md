# Project state

Verified December 21, 2026. This file owns the installed baseline. [PRODUCT.md](../PRODUCT.md) owns product decisions, [WORK_PROGRAM](WORK_PROGRAM.md) owns remaining work and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) owns release procedures.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default branch `main`. |
| Installed source | [PR 33](https://github.com/Bassamalsaqqa/dental-saas/pull/33) merged and deployed at [c2cd99065a58f6697001b4aace9f9a666c82e986](https://github.com/Bassamalsaqqa/dental-saas/commit/c2cd99065a58f6697001b4aace9f9a666c82e986), tree `47a41725c634d3a6e4375b0c5e89341861b421f0`. |
| [Hostinger](https://denta.palsync.net) | `NORMAL_OPERATION`, reviewed front controller, maintenance off, protected hashes intact. Live Git is named `main` and tracks historical `origin/main`. Only the expected root `.htaccess` overlay is modified. Never pull, reset, rename or reconfigure this checkout. |
| Runtime | PHP CLI 8.3.38 and MariaDB 12.3.4 at release. 74 tables / 87 migration records. Source-only update with unchanged schema, history, settings and environment. |
| Feature state | `linkedScheduleAmendments` and `employeeSalaryPayees` enabled. `manualAppointmentContacts` disabled. All clinics use clinic hours, qualified doctors and named rooms. Theme persistence, invoice corrections and outbound messaging have no new authorization. |

[PR 30](https://github.com/Bassamalsaqqa/dental-saas/pull/30) preserved both histories, including the historical rights and license commit. Merge `a931d48c` matches the December 18 tree at `0935a8ce`. Preserve archive and production tags. Compare future releases with the **installed commit**.

<a id="installed-implementation-at-5b69670e"></a>

## Installed implementation

- [Studio](UI_STUDIO_COMPONENTS.md) puts booking and payment actions first. Search shows patient codes to distinguish shared phones. History returns restore the tab and filters via a short-lived reference.
- [Scheduling](SaaS/DOCTOR_SCHEDULING_CONTRACT.md) uses clinic hours, qualified doctors and named rooms. Doctor setup, room checks and language changes preserve the booking for up to 15 minutes. Recheck availability before saving. Linked corrections require a reason and retain original evidence. Reconcile uncertain saves on the submitted date before retry.
- [Clinical records](CLINICAL_CURRENT_STATE.md) distinguish the treating doctor from the creator, booked doctor, signer and payee. Earlier examination text survives changes to structured answers. Previously lost text cannot be recovered from those answers. Staff and kiosk consent reject blank signatures.
- [Finance](FINANCE_CURRENT_STATE.md) separates the five owner totals, detailed reports, settlement and export permissions. Dated receipts drive balances. Salary needs an explicit employee link for staff totals. A stock receipt does not pay a supplier.
- [Stock](WORK_PROGRAM.md#finance-and-stock-evidence) separates active positive balances, uncertain allocation and history. Reorder shows the supplier and resulting draft quantity without adding stock.
- [Messaging](WHATSAPP_CURRENT_STATE.md) distinguishes settings from delivery. Isolated staff tests distinguish physical cash from gross receipts. Live staff access stays disabled.

## Recovery and evidence

### December 21 release c2cd9906

- **Source.** Compared with `d10afd1b`, 668 files changed, 183 were added and 20 retired assets removed. Hostinger lint passed on 636 PHP files. Preflight identified six 0600 source files. Verified both trees and restored only the tracked search filter and five test files to 0644.
- **Restore.** For this release only, the Owner required a private, unencrypted Hostinger-only backup outside the web root, directories 0700 and files 0600. This leaves no independent off-host copy of this checkpoint. Checksums and a socket-only restore passed for 74 tables, 10,401 rows, 87 migration records, 2,504 tracked files and 59 durable files. The isolated database stopped and the temporary restore was removed.
- **Preservation.** Public web and API maintenance verified at 18:58 UTC. Two quiet observations preceded capture. All 871 paths and every baseline row, definition, migration, setting and protected file matched the expected state through postflight. No DDL, WhatsApp activation or combined checkout. The role-name migration remains pending.
- **After reopening.** A read-only check at 19:12 UTC found 10,410 rows. Nine new audit entries and one existing finance record with a matching update audit accounted for the changed tables. All 74 definitions, migration history, settings, flags, environment and durable files still matched. The release operator made no business submissions.
- **Delivery.** An unversioned finance script served stale bytes. Refreshing only the DENTA+ CDN brought it into line with origin. All 113 assets matched across three URL forms under maintenance and after reopening. Hostinger postflight also verified 226 URLs. An interrupted local process and connection resets required resuming the public checks and repeating the bilingual pass. The completed asset scan used one connection at a time. Removed assets and retired diagnostic files stayed unavailable after reopening.
- **Service.** Normal operation resumed at 19:02 UTC. Signed-in checks passed on 17 pages in English and Arabic before and after reopening, plus eight additional settings destinations in both languages afterward. These were HTTP and HTML checks. No live business submissions or sends. Locale restored, unauthenticated API returned JSON 401, maintenance access revoked and operator signed out.
- **Recovery.** Verified complete bundle and `refs/recovery/c2cd9906` at `bbaf2ac4b40548cad1e2cb44d2b5af5b2c3deaa3`, parent `c2cd9906`, prior tree `5b98ed4162179cbf8ebec0484b9730e92f29717f`. [Fix forward after reopening](OPERATIONS_RUNBOOK.md#pr-33-source-recovery).

### December 19 release d10afd1b

- **Source.** Since `5b69670e`, 272 paths changed and 65 were added. All 238 changed PHP files passed Hostinger PHP 8.3.38 lint. Only the register and test measurements changed after the tested commit `20fb3ff6` through the merge.
- **Checkpoint.** An isolated socket-only restore of the encrypted backup matched the checkpoint across 74 tables, 87 migration records, 10,376 rows, table definitions and 282 storage entries. Shutdown and plaintext teardown passed. Retain the encrypted copy, separate key and restore proofs.
- **Maintenance.** HTML and API returned 503 at 20:21 UTC. The initial baseline stopped on permissions. After checking the original bytes, the operator corrected only `app/Filters/TenantFilter.php`, `tests/_support/phase_b_booking_worker.php` and `tests/unit/PhaseBConcurrencyTest.php` from 0600 to 0644. Two fresh quiet observations preceded capture.
- **Preservation.** All 10,376 rows, definitions, migration history, settings, environment and feature flags matched through postflight. All 59 protected files, including 48 uploads, still matched after reopening. Rotating sessions and daily logs were excluded from that comparison.
- **Assets.** Fifteen plain URLs served stale bytes. Origin files and versioned URLs matched. A CDN refresh scoped to `denta.palsync.net` restored parity. All 46 assets matched at plain, timestamped and content-hashed URLs under maintenance and after reopening, 138 responses per pass.
- **Service.** Postflight passed before reopening at 20:27:29 UTC. Seventeen signed-in pages passed in EN/LTR and AR/RTL before and after reopening. Checks covered rendered markers and excluded live clinical and financial writes. The unauthenticated API returned JSON 401. Three retired paths were absent and returned 404. Gate revocation, locale restoration, logout and subsequent login requirement passed.
- **Recovery.** The private bundle and `refs/recovery/d10afd1b` resolve to `d3ff89d804616c6821551b0d1e6333217f32a86e`, parent `d10afd1b`, prior tree `eaee996c0dcaf988a871ff9d7c89f7bfae720872`. [Fix forward after reopening](OPERATIONS_RUNBOOK.md#pr-32-source-recovery). Preserve release packets, vaults, preimages and earlier evidence.

The [earlier December 19 records](https://github.com/Bassamalsaqqa/dental-saas/blob/d10afd1b2cef8c43ae1443edf703b31a16328044/docs/PROJECT_STATE.md#recovery-and-evidence) cover `ef936f02` and `5b69670e`. Future releases require separate authorization and a fresh verified checkpoint.
