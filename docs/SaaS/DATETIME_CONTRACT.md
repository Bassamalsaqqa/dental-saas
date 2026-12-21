# Subscription time and concurrency

Store `clinic_subscriptions.start_at`, `end_at`, `paused_at` and `canceled_at` as UTC `YYYY-MM-DD HH:MM:SS`. MySQL DATETIME carries no offset. Filters can run in UTC before the controller switches PHP to clinic time. A local write read as UTC can wrongly deny access as `NOT_STARTED`. Keep [appointment times](DOCTOR_SCHEDULING_CONTRACT.md), clinical and finance business dates clinic-local. Audit and model callback timestamps follow their own conventions.

## Standing and display

Use [ClinicSubscriptionModel](../../app/Models/ClinicSubscriptionModel.php) for onboarding, Control Plane, filters and PlanGuard.

- `nowUtc()` supplies the instant. `parseUtcTimestamp()` returns epoch seconds, `null` for absent or blank boundaries and `false` for invalid data. Require years 1000–9999, a space or `T` separator and seconds. Accept UTC without a suffix, ISO `T…Z` or a numeric offset from −12:00 to +14:00. Reset fields, reject warnings and require a round trip. Reject relative, partial, zero, overflow and impossible dates.
- `resolveEndAt()` adds one UTC calendar month or year for `monthly` or `yearly`. Only `lifetime` yields `null`. Unknown durations and missing or invalid finite starts return `false` and must abort the write.
- Select by `COALESCE(end_at, '9999-12-31') DESC, id DESC` within the clinic. `evaluateStanding()` permits only stored `active` with each present boundary satisfying `start_at <= now < end_at`. Success returns `is_valid=true`, reason `ACTIVE`. Denials return false with `no_valid_subscription`, the uppercase status (fallback `NONE`), `MALFORMED_START_AT`, `NOT_STARTED`, `MALFORMED_END_AT` or `EXPIRED`.
- Project elapsed active periods as expired on read. Never persist that projection or change `updated_at`. A stored expired row and an elapsed active row have different write eligibility.
- `formatDisplay()` uses the requested or process timezone, falls back to UTC for an invalid zone and shows `--` for missing or malformed values.

## Control Plane writes

The [date form](../../app/Views/control_plane/partials/clinic_subscription.php) displays UTC seconds and posts `time_basis=UTC`. [Clinics](../../app/Controllers/ControlPlane/Clinics.php) delegates normalization to [ControlPlaneSubscriptionService](../../app/Services/ControlPlaneSubscriptionService.php). Legacy inputs without an offset use the process zone. Date-only means midnight and omitted seconds reset to zero. Reject invalid zones, overflow, failed round trips, DST gaps and ambiguous folds without an explicit offset. Invalid nonblank input yields `invalid_dates`. Blank edits retain the locked value. A finite end must follow the start.

[POST routes](../../app/Config/Routes.php) below are relative to `/controlplane/`. For extend, cancel and update-dates always send **both** `expected_subscription_id` and `expected_updated_at`, plus any fields below.

| Path | Other required review fields | Locked target |
| --- | --- | --- |
| `clinics/{id}/subscription/start` | `expected_subscription_review` | [Current term and all active or paused replacements](../../app/Services/SubscriptionReplacementReview.php), even an empty set |
| `clinics/{id}/subscription/extend` | `expected_end_at` | Newest active ID. Add month or year to stored end, using UTC now only for SQL NULL |
| `clinics/{id}/subscription/cancel` | None | Newest active or paused ID. Cap end at cancellation, preserving an earlier end |
| `clinics/{id}/subscription/update-dates` | `expected_start_at`, `expected_end_at` | Newest active or paused ID |
| `plan-requests/{id}/approve` | `expected_requested_plan_id`, `expected_requested_duration` | Pending request, eligible plan, clinic and replacements |

Use raw stored timestamp tokens. `__NULL__` or `NULL` matches only SQL NULL. Missing, null or blank tokens fail with `missing_concurrency_token` before opening a transaction except for direct start, which validates its review under lock. Recheck authority and compare reviewed values under `FOR UPDATE`. A mismatch returns `stale_state` even if a replacement has identical timestamps. Reject without business or audit writes. Own one transaction, check writes, same-connection audit and commit. Roll back failures. On `commit_uncertain`, reconcile before retry. Show localized EN/AR feedback without exception text.

[Regression cases](../../tests/unit/TenantDashboardSubscriptionTimezoneTest.php) cover timezone changes, boundaries, stale reviews, competing writes, rollback and uncertain commits. Require [database isolation](../DEVELOPER_ONBOARDING.md#database-isolation).

## Historical repair remains unapproved

The [September 2026 evidence and unexecuted proposal](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/SaaS/DATETIME_CONTRACT.md) concern a single three-hour skew. Never run the archived snippets, shift rows in bulk or infer intent from `created_at` or `updated_at`.

1. Require separate operator approval, evidence confirming both intended instants, [recovery checks](../OPERATIONS_RUNBOOK.md), reason and expected version. An audited application command must authenticate the operator and verify an active account and Super Admin authority through `PermissionService::isSuperAdmin()`. An ID alone proves nothing.
2. Preserve exactly one matching preimage in a fresh isolated backup. Abort on name reuse or count mismatch. Backup DDL implicitly commits and must precede the independent transaction.
3. Lock and condition the update on clinic and subscription IDs, active status, exact start, end and `updated_at`. Require one affected row, fresh UTC version and one checked `subscription_repair_utc_mismatch` audit with actor, IDs, reason and before/after evidence in the same transaction. Abort and roll back on any discrepancy.
4. Reversal requires fresh authorization, a locked match to the exact repaired version and the same row-count and commit checks. Restore the verified preimage boundaries with a new version and separate `subscription_repair_rollback` audit.
