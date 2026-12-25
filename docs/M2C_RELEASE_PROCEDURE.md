# M2-C controlled release procedure (historical constraints — not execution authorization)

Historical Oct 2026 PR #20 procedure (base `f86376a4a6c8f6bf0fe4471f08093af71e76e042`). Full step-by-step prose: `git show cb6d572d:docs/M2C_RELEASE_PROCEDURE.md`. For current releases use [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) and [PROJECT_STATE](PROJECT_STATE.md).

## Durable recovery & migration constraints

- **Separate authorization units:** Source integration, each migration, activation/manager grants, and accountant-validated fiscal mode require distinct Owner approval. Never run blanket `php spark migrate`, GitHub Actions, `deploy_changes.sh`, CSS builds, or Composer/npm installs on Hostinger.
- **Correction ledger (`2026-10-21-190000_CreateInvoiceCorrectionLedger`):** Adds seven tables + one permission identity (no role grants/backfills). Nonempty `down()` refuses. Once activated, old source cannot safely ignore correction balances for continued writes: pause affected finance workflows or fix forward.
- **Patient email uniqueness (`2026-10-22-150000_ScopePatientEmailUniqueness`):** Adds/verifies `UNIQUE(clinic_id,email)` before dropping exact single-column global unique index; refuses invalid clinic ownership or per-clinic duplicates; `down()` deliberately refuses (never remove valid cross-clinic equal emails).
- **Attachment variants (`2026-10-22-160000_CreateAttachmentVariants`, default OFF):** Derived metadata only; `attachments:derive --clinic ID --report` is read-only. DB commit and file publication are not cross-resource atomic—retain private orphan files for reconciliation; never purge originals.
- **Checkout replay (`2026-10-22-170000_CreateFinanceCheckoutRequests`, default OFF):** Replay identities only; never drop after use; turn feature OFF before rollback so old source cannot accept incompatible retries.
- **Appointment contact notes (`2026-10-22-180000_CreateAppointmentContactNotes`, default OFF):** Append-only ledger with restrictive FKs; `down()` fails closed even when empty (compatible pre-existing objects lack ownership proof).
- **Scheduling & charge index (`2026-09-26-000001_AddDynamicDoctorScheduling`, `2026-10-22-190000_AddClinicalChargeAppointmentIndex`):** Refuse incompatible pre-existing objects; charge index requires `INPLACE`/`LOCK=NONE`. Both `down()` methods fail closed before querying/DDL.
- **Preservation & encryption rules:** Physical global-user and clinic deletion remain disabled (deactivation/suspension only; rolling back to M2 must not be treated as purge authorization). Preserve explicit `app.baseURL`, `LICENSE`, `THIRD_PARTY_NOTICES.md`, `THIRD_PARTY_LICENSES/CodeIgniter-MIT.txt`, and root proprietary package metadata. Fresh encrypted checkpoints require separate off-host key escrow and authenticate-before-decrypt verification (DB/file snapshots are non-atomic).

## Exact changed migration inventory (Git blob identities)

| File | Git blob | Scope |
|---|---|---|
| `2026-09-26-000001_AddDynamicDoctorScheduling.php` | `0ca1c637f0884efd60593fe79ed105e1c80f56a7` | Pending scheduling expansion; OFF |
| `2026-10-21-190000_CreateInvoiceCorrectionLedger.php` | `31c249196fcd26508008b7a6d9bcf2b03f1e09bf` | 7 correction tables + permission identity (no grants) |
| `2026-10-22-150000_ScopePatientEmailUniqueness.php` | `88ed20d5a0af9e34db43b0a0e5f043f9ed69c4e9` | Scoped email unique constraint; no row rewrite |
| `2026-10-22-160000_CreateAttachmentVariants.php` | `441afa5d96211e4c45e5c056ac07d73b3a3a680e` | Optional private derivative metadata |
| `2026-10-22-170000_CreateFinanceCheckoutRequests.php` | `47cfab50ec8daed9c34ffbfa46083d7b7a8e4bc8` | Optional checkout replay identities |
| `2026-10-22-180000_CreateAppointmentContactNotes.php` | `4b450766db44bf751efbde2e6bf505a5f0e06fa4` | Optional append-only contact ledger |
| `2026-10-22-190000_AddClinicalChargeAppointmentIndex.php` | `2ef29676adcb8a3a45903ca487ba7368edfd747b` | Optional online charge-appointment lookup index |
