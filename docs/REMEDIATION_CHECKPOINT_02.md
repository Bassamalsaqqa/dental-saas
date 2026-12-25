# Stage 0 / remediation checkpoint 02 — summary

Historical Oct 19, 2026 PR #12 integration record (production base then `97cd12c67b3f426997d5f80f769031fa35a9f0c0`, tree `0f2b978af72a5ec31788b7294043d527b309a266`; scheduling OFF). Full test logs and review history: `git show cb6d572d:docs/REMEDIATION_CHECKPOINT_02.md`. Current baseline: [PROJECT_STATE](PROJECT_STATE.md).

## Durable rules established

- **Reminder formatting:** `InvoiceReminderFormatter` is the authoritative explicit-clinic currency/date/timezone formatter; calendar `DATE` values do not shift across timezones; enqueue reads keep explicit clinic predicates.
- **Invoice & expense lifecycle protection:** Payment status never establishes issuance. Persisted invoice/paid-expense financial basis, patient/clinical identity, document fields, and printed notes are locked across API/browser/model paths (`internal_note` addenda go to attributed activity audit, never overwriting printed notes). Physical deletion of persisted invoices without proven unissued status fails closed.
- **Parent-lock ordering & creation ownership:** Clinic → patient/examination (`NOWAIT` on child parents) avoids lock-order cycles; production FK evidence confirms only `finances.clinic_id -> clinics.id ON DELETE CASCADE` (no patient/exam FKs), so app guards remain mandatory. Batch model writes fail closed.
- **COGS idempotency & retained limit:** Exact numeric FX/total/status/date comparison (populates `transaction_date`, distinguishes absent column from present `NULL`); conflicting/zero-date historical COGS reject rather than rewriting. Inventory usage still commits stock before best-effort COGS posting.

## Retained limitations

True draft/issue/cancel/credit-note/rebill semantics and historical invoice patient snapshots remain separate product-policy work; historical print regeneration still reads current patient profile; a payment after a valid committed reminder claim cannot recall an external message already in flight.
