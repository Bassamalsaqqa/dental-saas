# Public API v1

Active contract for `/api/v1/*`. Keep one CI4 backend and existing JSON payloads, including search. No session initiation, cookie authority, CSRF requirement, redirects, HTML or v2 migration. [Session search and App API](APP_API_CONTRACT.md) keep separate authority. Web search impersonation grants no public delegation or App patient mutation rights.

## Request and denial order

[ApiV1AuthFilter](../app/Filters/ApiV1AuthFilter.php) clears runtime context before authorization, on denial and after use. Apply [route permissions](../app/Config/Routes.php) before record lookup. Never conceal a failed gate as 404.

| Check | HTTP and standard `error.code` |
| --- | --- |
| `Authorization: Bearer <token>` with active account | 401 `unauthenticated` |
| `X-Clinic-Id` | 422 `tenant_context_missing` if absent or empty, `tenant_context_invalid` for unknown clinic or anything outside 1–2147483647 in unsigned decimal without leading zeros |
| Active clinic, membership and eligible `clinic_users.role_id` | 403 `tenant_context_forbidden`. No session clinic, global role, unscoped override or impersonation bypass |
| [Subscription](../app/Models/ClinicSubscriptionModel.php) active within supplied UTC bounds, start inclusive and end exclusive | 403 `subscription_inactive` for paused, canceled, expired, missing or invalid standing. Trial uses dates. No grace |
| `permission:module,action`, feature, quota | 403 `forbidden` or `feature_disabled`, 429 `plan_quota_exceeded` (`rate_limited` reserved) |
| Bearer authorization unavailable | 503 `authorization_unavailable` |

Read `error.code` from `{"error":{"code":"unauthenticated","message":"Authentication required.","details":{}}}`. Details may be absent. Never parse localized messages.

**Legacy controller exceptions.** Authorized patient and examination POST, PUT and DELETE return CI4 501 (numeric `status`, numeric `error`, text in `messages.error`). Examination PUT/DELETE first return 404 for absent or concealed records or 409 for `signed_clinical_note_immutable` in that envelope. Appointment DELETE returns 405.

## Optional conditional writes

Under `/api/v1/`, copy the quoted strong `ETag` from detail GET into `If-Match` on the same URL for [appointments/{id}](../app/Controllers/Api/Appointment.php) PUT or [finances/{id}](../app/Controllers/Api/Finance.php) PUT/DELETE. Omission keeps legacy behavior without stale-read detection. Permissions, concealment, amendment and history restrictions still apply. See [finance creation and edit rules](APP_API_CONTRACT.md#finance-creation-and-edits).

[Under lock](../app/Libraries/ApiEntityTag.php), any matching strong tag in a valid list suffices. A lone `*` checks existence only. Stale, empty, unquoted or weak-only conditions reject the write with `status` 412, `error` `PRECONDITION_FAILED` and `messages.error`. Refetch and review before resubmitting. [Session patient PATCH](APP_API_CONTRACT.md#optional-conditional-edits) retains CSRF and its own error envelope. [Header cases](../tests/standalone/ApiEntityTag.php).

## Audit contract

Attribute v1 to bearer user and token, web to session user, CLI/jobs to system. Require `actor_user_id` (zero only for system with explicit `reason_code`), `actor_type` (bearer/session/system), nullable `actor_token_id` and `clinic_id`, `route`, `method`, `ip` and `ua`. [Runtime context](../app/Libraries/ApiRuntimeContext.php) carries only user and clinic IDs. Token attribution remains unverified. See [tenant context](SaaS/TENANT_CONTEXT_CONTRACT.md) and [Control Plane entitlements](SaaS/CP-01_CONTROL_PLANE_ENTITLEMENTS_CONTRACT.md).
