# App API Contract

## 2026-10-15 — Existing web search compatibility boundary

Studio pickers and compatible legacy controls use GET `/api/search/{type}` for `patients`, `users`, `examinations`, `treatments`, `inventory`, `medications`, `treatment-types`, `departments`, and `roles`. Payloads reuse `/api/v1/search/*` query implementations. Users return global user IDs, constrained to active membership and account in the selected clinic.

[Session patient results](../app/Controllers/Api/Search.php) add `patient_code` to the public search fields so staff can distinguish shared-phone households. Neither search returns medical alerts. [Clinical alerts](../app/Services/PatientMedicalAlerts.php) use a separate uncached session read for an active patient in the selected clinic and require an eligible clinician with patient and clinical permissions.

Filter order is authenticated session, validated active session clinic/membership (or genuine matching web platform impersonation in tenant mode), active subscription, then exact existing module/view permission. All failures return JSON, with no redirects/HTML. `X-Clinic-Id` and Bearer headers do not select session authority. Stale runtime API context is cleared. Global mode, forged impersonation and inactive clinics/accounts fail closed. Original main-page and drawer controls preserve application subdirectory URLs; external URLs are unchanged.

This read-only search exception does not enable impersonation on `/app-api/v1/patients` mutations. Public `/api/v1/*` remains strict Bearer and independently membership-bound. Tenant user-management edits clinic role/access only; identity/password changes use owner Profile or verified self-service recovery.

## Implemented Status

The [route inventory](refactor/APP_API_ROUTE_INVENTORY.md#implemented) lists all 12 registered methods and paths, including the three bounded histories, and [remaining gaps](refactor/APP_API_ROUTE_INVENTORY.md#not-implemented). Registration does not establish integration with the separate React client.

The original [foundation](../tests/unit/AppApiFoundationTest.php) run recorded 19 tests and 66 assertions. [Patients](../tests/unit/AppApiPatientsTest.php) recorded 25 tests and 111 assertions. That shell could not run Bash/WSL guardrails. See the [work register](WORK_PROGRAM.md) for later isolated checks.

## Purpose

The first-party contract reserves `/app-api/v1/*` for the same-origin React client. CI4 owns authentication, clinic isolation, permissions, plan gates, finance, payouts, payables, inventory costs, WhatsApp dispatch, files and odontogram persistence. The [public API](API_CONTRACT.md) remains independent.

## App API vs Public API

| Area | `/app-api/v1/*` | `/api/v1/*` |
| --- | --- | --- |
| Consumer | First-party React app | External/public integrations |
| Auth | CI4 session cookie | Bearer token |
| Tenant source | Server session `active_clinic_id` | Required `X-Clinic-Id` header |
| CSRF | Required for unsafe methods | Not required |
| Cookies | Required/used | Ignored for auth decisions |
| Response type | JSON only | JSON only |
| Redirects | Forbidden | Forbidden |
| Business logic | Backend-owned | Backend-owned |
| Status | New internal app contract | Existing public/stateless contract |

[Filters](../app/Config/Filters.php) exempt both namespaces from global web CSRF. The [App routes](../app/Config/Routes.php) apply `apphttps` to the group and `appcsrf` to mutations. Keep them outside `/api/*`.

## Optional conditional edits

The following detail GETs return a quoted strong `ETag`. Send its exact value in `If-Match` on a write to the same URL to reject stale changes. Omitting the header preserves existing behavior. The JSON bodies and authentication requirements stay the same.

| Detail URL | Conditional writes |
| --- | --- |
| `/app-api/v1/patients/{id}` | PATCH with session and CSRF |
| `/api/v1/appointments/{id}` | PUT with Bearer and clinic headers |
| `/api/v1/finances/{id}` | PUT and DELETE with Bearer and clinic headers |

The server checks the scoped record under lock. For `/api/v1/finances/{id}`, the strong `ETag` also incorporates `finance_receipt_links` and `receipt_classify` state. A list matches if any strong tag matches. `*` only checks existence. A stale or weak-only condition returns HTTP 412 without applying the write. The app API uses `error.code` of `precondition_failed`. These Bearer controllers use `status` of 412, `error` of `PRECONDITION_FAILED` and `messages.error`. Fetch the detail again and review the changes before resubmitting. Existing permissions, concealment, amendment and history rules still apply.

## Auth and Cookies

Use same-origin credentialed requests with the CI4/IonAuth session. The cookie requires `HttpOnly`, explicit `SameSite` (likely `Lax` for same-origin `/app`) and production `Secure`. Never store auth tokens in `localStorage` or persist long-lived Bearer tokens. Authentication failures return JSON without HTML or redirects. Retain existing `/auth/*` routes during migration.

## Bootstrap and App State

Authenticated bootstrap reports `app_state` even without a selected clinic or active subscription. Each state needs coverage.

| State | Meaning |
| --- | --- |
| `no_clinic` | User is authenticated but has no clinic memberships. |
| `clinic_required` | The user must select a clinic, including when multiple memberships have no active selection. |
| `tenant_ready` | User has an active tenant context and can load tenant resources. |
| `controlplane_ready` | User is in global/control-plane mode. |
| `suspended` | Active clinic or account state blocks tenant use. |
| `subscription_inactive` | Active clinic exists but subscription blocks tenant use. |

## CSRF Behavior

Require CSRF on `POST`, `PUT`, `PATCH` and `DELETE`. Safe `GET`, `HEAD` and `OPTIONS` normally need none. Use `data.csrf` from bootstrap after authentication or the [CSRF endpoint](#get-app-apiv1csrf) before login and for refresh. Keep the token in memory only.

Unsafe requests send:

```http
X-CSRF-TOKEN: <hash>
```

CSRF failure:

```http
HTTP 419
```

```json
{
  "error": {
    "code": "csrf_failed",
    "message": "Security token expired. Refresh and try again.",
    "details": {}
  },
  "meta": {
    "request_id": "..."
  }
}
```

Use the refreshed `meta.csrf` after successful login, clinic switch and patient writes. Logout ends the session. Include the next token whenever CI4 regenerates it for a continuing session.

## Tenant Behavior

The server owns `active_clinic_id`. React can display the bootstrap clinic and request a switch. A supplied `clinic_id` grants no authority. Validate membership and regenerate the session after switching. Tenant resources require [eligible context](#p0-role-eligibility-at-tenant-resource-entry-2026-10-15-review-correction). Keep bootstrap and clinic switch outside the tenant filter so users can select a clinic.

Missing context on tenant resources returns JSON without redirect.

```http
HTTP 422
```

```json
{
  "error": {
    "code": "tenant_context_missing",
    "message": "Select a clinic before continuing.",
    "details": {}
  },
  "meta": {
    "request_id": "..."
  }
}
```

Cross-tenant record access should be concealed:

```http
HTTP 404
```

```json
{
  "error": {
    "code": "not_found",
    "message": "Resource not found.",
    "details": {}
  },
  "meta": {
    "request_id": "..."
  }
}
```

## Control Plane Behavior

Reserve `/controlplane-app-api/v1/*` for a future separate React shell. Require `global_mode=true` and reject active tenant context (`active_clinic_id`). Tenant resources under `/app-api/v1/*` reject global mode. Never share state between planes.

## Error JSON Shape

All errors use:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "Validation failed.",
    "details": {}
  },
  "meta": {
    "request_id": "req_..."
  }
}
```

Standard errors:

| Code | HTTP | Meaning |
| --- | ---: | --- |
| `unauthenticated` | 401 | No valid session or invalid credentials. |
| `tenant_context_missing` | 422 | No active clinic for tenant resource endpoint. |
| `tenant_context_forbidden` | 403 | Inactive clinic, ineligible tenant role or web impersonation on a tenant resource. |
| `control_plane_required` | 403 | Global mode required. |
| `tenant_plane_required` | 403 | Tenant mode required. |
| `forbidden` | 403 | Missing permission. |
| `subscription_inactive` | 403 | Clinic subscription blocks action. |
| `feature_disabled` | 403 | Plan feature unavailable. |
| `validation_failed` | 422 | Input validation failed. |
| `csrf_failed` | 419 | CSRF missing, expired, or invalid. |
| `not_found` | 404 | Resource absent or concealed. |
| `conflict` | 409 | State conflict or stale update. |
| `https_required` | 426 | Insecure request where HTTPS is enforced. |
| `rate_limited` | 429 | Too many requests. |
| `server_error` | 500 | Unexpected server error. |

Login validation errors use `422 validation_failed`. Invalid credentials use
`401 unauthenticated`.

## Validation Error Shape

```json
{
  "error": {
    "code": "validation_failed",
    "message": "Please correct the highlighted fields.",
    "details": {
      "fields": {
        "email": ["Email is required."],
        "amount": ["Amount must be greater than zero."]
      }
    }
  },
  "meta": {
    "request_id": "req_..."
  }
}
```

Rules:

- Field keys match request body keys.
- Multiple messages per field are allowed.
- Global validation errors go under `details.form`.

## Response Envelope

All success responses use `{ data, meta }`.

Detail response:

```json
{
  "data": {
    "id": 27,
    "name": "Patient Name"
  },
  "meta": {}
}
```

List response:

```json
{
  "data": [],
  "meta": {
    "pagination": {
      "page": 1,
      "per_page": 25,
      "total": 100,
      "total_pages": 4
    },
    "sort": {
      "field": "created_at",
      "direction": "desc"
    },
    "filters": {}
  }
}
```

Mutation responses must return updated resource data or enough summary fields
for React state reconciliation. They must not return only a success message.

Mutation response example:

```json
{
  "data": {
    "id": 27,
    "status": "paid",
    "balance_due": "0.00",
    "updated_at": "2026-05-04T18:00:00+00:00"
  },
  "meta": {
    "message": "Saved.",
    "csrf": {
      "header": "X-CSRF-TOKEN",
      "name": "csrf_test_name",
      "hash": "..."
    }
  }
}
```

Do not use legacy `success: true` in new app API.

## Pagination, Filter, Sort, Search

List query convention:

```text
?page=1&per_page=25&sort=created_at&direction=desc&search=rami
```

Filters use bracket notation:

```text
?filter[status]=active&filter[type]=supplier
```

Rules:

- `page` minimum: `1`
- `per_page` default: `25`
- `per_page` max: `100`
- `direction`: `asc` or `desc`
- unsupported sort fields return `validation_failed`
- search is a plain string and server-sanitized
- backend decides searchable columns

## File Upload and Download Rules

Uploads:

- Use `multipart/form-data`.
- CSRF is required.
- Tenant context is required unless an endpoint is explicitly public.
- File type, size, and purpose are validated server-side.
- Files are stored only through backend storage services.
- Files must not be written to public web paths for direct access.

Downloads:

- React never receives raw filesystem paths.
- React uses authorized app API metadata and backend streaming/download actions.
- Private file access remains behind permission and tenant checks.
- Cross-tenant file access returns `404 not_found`.
- Same-tenant missing permission returns `403 forbidden`.

Recommended future endpoints:

```text
POST /app-api/v1/files
GET /app-api/v1/files/{id}
GET /app-api/v1/files/{id}/download
GET /app-api/v1/files/{id}/inline
DELETE /app-api/v1/files/{id}
```

## Audit and Actor Attribution

Every unsafe app API request must preserve:

- authenticated user id
- active clinic id when tenant-scoped
- global/control-plane actor context when control-plane-scoped
- action name
- target resource type
- target resource id when available
- IP/user agent where already logged
- before/after values for sensitive changes where feasible

Backend services/controllers should reuse existing audit facilities, especially
`ActivityLogger` and control-plane audit services.

React must not send actor identity except as display input.

## Localization and RTL

Bootstrap returns:

```json
{
  "data": {
    "locale": {
      "code": "ar",
      "direction": "rtl",
      "available": ["en", "ar"]
    }
  },
  "meta": {}
}
```

Rules:

- Backend errors return localized user-facing `message` where practical.
- Error `code` remains a stable English machine code.
- React handles RTL layout from bootstrap.
- React may maintain UI translation JSON.
- Server validation messages remain backend-owned.
- Locale switching goes through backend and updates the session.

## Versioning Policy

- Current version: `/app-api/v1/*`
- Breaking changes require `/app-api/v2/*`
- Non-breaking additions are allowed in v1.
- Response fields may be added, not removed.
- Error codes are stable.
- Deprecated fields remain for at least one migration phase.

## Initial Required Endpoints

See [Routes](../app/Config/Routes.php) and [Foundation](../app/Controllers/AppApi/V1/Foundation.php) for the registered filters and returned fields. All routes share `apphttps`. The error lists are contract requirements. Verify individual responses against the target revision. Login and clinic switch return the bootstrap data shape with `meta.message`, `meta.request_id` and refreshed `meta.csrf`.

### `GET /app-api/v1/bootstrap`

Initialize React with `appauth` and no request body. Omit tenant and subscription filters so the response can report blocked states.

```json
{
  "data": {
    "app_state": "tenant_ready",
    "user": {
      "id": 12,
      "name": "Dr. Example",
      "email": "doctor@example.com"
    },
    "clinics": [
      {
        "id": 3,
        "name": "Palsync.net Ramallah",
        "status": "active",
        "role_id": null
      }
    ],
    "active_clinic": {
      "id": 3,
      "name": "Palsync.net Ramallah",
      "status": "active"
    },
    "session": {
      "authenticated": true,
      "global_mode": false,
      "impersonating": false
    },
    "locale": {
      "code": "ar",
      "direction": "rtl",
      "available": ["en", "ar"]
    },
    "permissions": {
      "patients:view": true,
      "finance:view": true
    },
    "features": {
      "whatsapp": true,
      "inventory": true
    },
    "navigation": [],
    "csrf": {
      "header": "X-CSRF-TOKEN",
      "name": "csrf_test_name",
      "hash": "..."
    }
  },
  "meta": {
    "request_id": "req_..."
  }
}
```

**Error cases**

- 401 `unauthenticated`
- 500 `server_error`

**Original reuse candidates**

- `BaseController::getUserDataForView()`
- `ClinicService`
- `ClinicUserModel`
- `PermissionService`
- `PlanGuard`
- `NavigationService`
- `LocaleResolverService`
- session service

Test JSON 401 without authentication, all [six states](#bootstrap-and-app-state), CSRF presence and Arabic RTL. Assert the response discloses no private paths or secrets.

### `POST /app-api/v1/auth/login`

Send credentials with `appcsrf`.

```json
{
  "identity": "doctor@example.com",
  "password": "secret",
  "remember": false
}
```

On success read `data.session.authenticated`, `data.app_state` and `data.clinics` from the [bootstrap shape](#get-app-apiv1bootstrap). A sole membership selects its clinic. With multiple memberships expect `clinic_required` when none is selected. The success message is `Signed in.`

**Error cases**

- 422 `validation_failed`
- 401 `unauthenticated`
- 403 `forbidden` for disabled user
- 419 `csrf_failed`
- 429 `rate_limited`

**Original reuse candidates**

- existing `Auth`/IonAuth login logic
- `ClinicUserModel`
- `ClinicService`
- session regeneration logic

**Required tests**

- successful login regenerates session
- invalid credentials return JSON 401
- missing identity/password returns JSON 422
- disabled user rejected
- CSRF required
- no redirect/HTML

### `POST /app-api/v1/auth/logout`

Sign out with `appauth`, `appcsrf` and an empty request body.

```json
{
  "data": {
    "authenticated": false
  },
  "meta": {
    "request_id": "req_...",
    "message": "Signed out."
  }
}
```

**Error cases**

- 419 `csrf_failed`
- 500 `server_error`

**Original reuse candidates**

- existing `Auth::logout` logic
- session destroy/regeneration

**Required tests**

- logs out current user
- clears active clinic context
- returns JSON
- no redirect

### `GET /app-api/v1/csrf`

Refresh with no session or CSRF prerequisite. Return only token and response metadata. Never expose private user, clinic, permission, plan or tenant data.

```json
{
  "data": {
    "csrf": {
      "header": "X-CSRF-TOKEN",
      "name": "csrf_test_name",
      "hash": "..."
    }
  },
  "meta": {"request_id": "req_..."}
}
```

**Error cases**

- 500 `server_error`

**Required tests**

- returns valid token before login
- returns valid token after login
- returns no private user/clinic data
- token works on next unsafe request

### `POST /app-api/v1/clinic/switch`

Select or switch a clinic using `appauth` and `appcsrf` before tenant filtering.

```json
{
  "clinic_id": 3
}
```

On success read `data.active_clinic.id` and `data.session.global_mode` from the [bootstrap shape](#get-app-apiv1bootstrap). The success message is `Clinic selected.`

**Error cases**

- 401 `unauthenticated`
- 403 `forbidden` if user is not a clinic member
- 403 `tenant_plane_required` if incompatible control-plane state cannot exit
- 404 `not_found` for concealed clinic
- 419 `csrf_failed`
- 422 `validation_failed`

**Original reuse candidates**

- `ClinicSelector::processSelect`
- `ClinicSelector::switchClinic`
- `ClinicService`
- `ClinicUserModel`
- session regeneration logic

**Required tests**

- valid switch sets active clinic
- session id regenerates
- old clinic context removed
- forbidden clinic rejected
- global mode handled safely
- response JSON only

## Forbidden Frontend Assumptions

React and Lovable clients cannot authorize clinic identity, permissions or plan gates. Leave finance totals, provider shares, supplier balances, inventory COGS, chart validation and WhatsApp dispatch to the backend. Keep files private, separate tenant and global state, and never use the public API for a signed-in app session.

## Minimum Foundation Tests

Run the [endpoint acceptance cases](#initial-required-endpoints), including every bootstrap state and session regeneration on switch. Require JSON on authentication, CSRF, missing tenant, plane mismatch and permission failures. Verify cross-tenant concealment with 404 and check the [validation error shape](#validation-error-shape).

### P0 role eligibility at tenant resource entry (2026-10-15 review correction)

[AppApiTenant](../app/Filters/AppApiTenant.php) requires an active account, clinic, membership and scoped active role via `PermissionService::getTenantRoleId()`. An inactive account receives 401. Missing, inactive, foreign or platform-spoofing roles and web impersonation receive JSON 403 `tenant_context_forbidden`. These failures clear stale tenant context before resource controllers run. Bootstrap and clinic switch remain outside this filter.

## 2026-10-22 - Bounded patient module histories (development)

The [three registered sections](refactor/APP_API_ROUTE_INVENTORY.md#implemented) use `GET /app-api/v1/patients/{id}/history/{section}`. Each requires App HTTPS, session, tenant, subscription and `patients:view` checks. [Patients::history](../app/Controllers/AppApi/V1/Patients.php) also checks current `{section}:view`. Scope parent and rows to the clinic and exclude soft-deleted records where supported. Missing or foreign patients return JSON 404. Exclude finance, clinical narratives and attachments.

Use `per_page` from 1 to 100 (default 25) and optional `before_id` from 1 to 2147483647. Use decimal digits without signs or leading zeros. Invalid parameters including arrays, fractions and overflow return JSON 422. Data contains `section` and projected `items`. Read `per_page`, `has_more`, `next_before_id` and `order: id_desc` from `meta.pagination`. Follow the cursor until `has_more=false` without truncating history. Descending insertion IDs avoid offset shifts from newer rows. Business-date ordering and multi-request snapshots are outside this contract. Responses are no-store.

Focused acceptance: 25 real SQL checks (complete traversal, concurrent insertion, clinic/parent/soft-delete isolation), nine real routed session/validation/JSON/Bearer separation cases, seven additional module-permission/revocation/forged-input checks. These routes do not integrate or rebuild the separate React repository and do not change legacy PHP history rendering.

## Optional `Idempotency-Key` for `POST /app-api/v1/patients`

Requests without `Idempotency-Key` keep legacy creation behavior (no deduplication by phone or name). When supplied, the header must match `/^[A-Za-z0-9._:-]{16,128}$/`; invalid, empty, or multi-value headers return HTTP 422 `validation_failed` under `details.fields.idempotency_key`. Invalid UTF-8 in the request payload also returns HTTP 422 `validation_failed` under `details.fields.form` before fingerprinting or reserving the key.

Entries in the authenticated PHP session (`app_api_patient_registrations`) are indexed by the SHA-256 hash of `Idempotency-Key` alone (independent of clinic, membership, actor, impersonation, or mode), while each stored entry binds the original `clinic_id`, `actor_id`, and a canonicalized payload digest containing `StudioContext::registrationReplayMarker()`. This omits only the ordinary `clinic_visit_id` so an exact retry after switching A → B → A can replay under the same membership and current permissions. Impersonation visits remain distinct. Incompatible stored fingerprints, including older visit-bound fingerprints, return HTTP 409 `idempotency_conflict` without replacing the reservation. Lookups run before field validation (so an identical retry with `email` reconciles instead of failing uniqueness) and never deduplicate across distinct keys with shared phone numbers:

- Matching active patient replay (same clinic, actor, context, payload, and persisted `created_by`): HTTP 200 with `meta.replayed: true`, `meta.csrf`, no second insert, and no duplicate audit row.
  - When the caller holds current `patients:view`: `data.patient` returns the serialized detail payload.
  - When the caller lacks current `patients:view` (for example `patients:create` only, revoked `patients:view`, or a failed permission check): `data.patient` returns only `{ "id": <int> }` — no reloaded or updated demographics, contact details, `patient_number`, `status`, timestamps, medical history, alerts, insurance, or notes are disclosed.
- Same key with different payload, clinic, membership, actor, impersonation state, mode, or mismatched `created_by`: HTTP 409 `idempotency_conflict` (no insert in the newly selected clinic and no patient data returned).
- Pending/unconfirmed commit in the same clinic, actor, context, and payload: HTTP 409 `request_unconfirmed` (fail closed; no duplicate insert). If retried after a clinic, actor, or context change, returns HTTP 409 `idempotency_conflict`.
- Replayed patient missing, inactive, or deleted (after matching clinic, actor, context, payload, and `created_by` where present): HTTP 409 `conflict` with no patient fields returned.

Limits (no durable DB receipt table is approved yet):

- Replay lives only in the PHP `FileHandler` session (7200s idle lifetime) with a single 64-entry FIFO cap shared across all clinics and actors in that session (not 64 per clinic or per actor).
- Because `Idempotency-Key` is optional and client-supplied (not server-issued), once an entry is evicted past the 64-entry cap, lost/expired with the session, dropped on a worker crash between DB commit and PHP shutdown flush, or retried from a different session/device, the server cannot distinguish the retry from a new key and a subsequent submission will create a new patient. Clients should check the patient list before retrying after eviction, session loss, or uncertain failures.
- Non-XHR requests sent after `Config\Session::$timeToUpdate` (300s) trigger `session_regenerate_id(true)` (`$regenerateDestroy = true`). If that response and its new cookie are dropped, retrying with the old cookie fails closed with HTTP 401 `unauthenticated` (no duplicate, replay lost). Clients using `Idempotency-Key` should send `X-Requested-With: XMLHttpRequest` where applicable or refresh/re-authenticate and check the patient list before re-registering.

## Finance creation and edits

[Draft PR 37](https://github.com/Bassamalsaqqa/dental-saas/pull/37) covers these Bearer requests under `/api/v1/finances`.

- Non-refund POST accepts a case-sensitive body `request_key` matching `[A-Za-z0-9_-]{24,128}`. An authorized exact retry by the same creator in the same clinic returns 201 with the original audited response. If that response cannot be verified, including for older keyed requests, only `id` is returned. Replays never expose later edits. Preserve the target, field types, precision and list order. A malformed key returns 400. Conflicting reuse returns 409. A new key or an unkeyed legacy submission can create another record. Refunds have separate requirements below.
- PUT on `/api/v1/finances/{id}` follows the [posted document rules](FINANCE_CURRENT_STATE.md#payment-corrections) even before classification. Changing protected terms on an unlinked direct payment, refund or adjustment returns 409. `internal_note` writes only to audit. [If-Match](API_CONTRACT.md#optional-conditional-writes) remains optional.

## Receipt-Backed Refunds on `POST /api/v1/finances`

When `transaction_type` is `"refund"` on the Bearer endpoint [Api\Finance::create](../app/Controllers/Api/Finance.php), unbacked patient refunds are rejected. The route filter in [Routes.php](../app/Config/Routes.php) requires **`finance:create`**, and both the refund handler and the locked write path inside [ReceiptAllocation](../app/Services/ReceiptAllocation.php) require **`finance:create`**, **`finance:view`**, and **`finance:edit`** in the authorized clinic (`401 unauthenticated`, `403 forbidden`). Web receipt corrections remain gated by `finance:view` and `finance:edit` (unchanged). New API refunds must supply proof tied to an existing direct receipt and its current owner under the authoritative write lock:

- Required fields: `source_receipt_id` (positive integer), `amount` (or `amount_original`), `reason` (or `notes`, non-empty), `request_key` (or `key`, 32 lowercase hex characters), `payment_method`, and **`patient_id`** (positive integer read from `GET /api/v1/finances/{id}` matching the locked authoritative receipt owner).
- **Normal supported public Bearer path:** Read the receipt via `GET /api/v1/finances/{id}`, confirm its `patient_id` (and optional `currency`, `exchange_rate`, `amount_original`), and submit `patient_id` on `POST /api/v1/finances`. There is **no** public Bearer endpoint to obtain a preview `expected_revision` token; `expected_revision` (64 lowercase hex characters) is accepted only as an internal/service-issued revision precondition (for example in internal callers/tests that already hold a `ReceiptAllocation` preview token) and binds the exact refund amount, source receipt, optional release target, owner, and locked state.
- A new refund without `patient_id` or a valid internal `expected_revision` returns 400 (`refund_proof_incomplete`) without writing. A patient mismatch returns 409 (`receipt_evidence_mismatch`). A stale or tampered revision returns 409 (`settlement_stale`).
- Optional fields: `note`, `liquidity_account`, `from` (optional linked invoice ID to release and refund from), `payment_date`, `business_date`, `paid_date`, `transaction_date`, and evidence-check fields `currency`, `rate`, `exchange_rate`, `amount_original`.
- **Replay preservation:** An exact idempotent retry of an already-committed refund (same `request_key` and matching `input_hash`) returns HTTP `200` (`request_replayed: true`) with the original result before the new-request `patient_id` precondition check, preserving retries from older clients that omitted `patient_id`.
- Inline `classification` returns 409 (`receipt_classification_required`). Eligible unlinked receipts require a current `patient_advance` classification if `paid_date` or `transaction_date` predates the clinic day or the classified terms changed. Use `GET finance/{id}#receipt-links` and `POST finance/{id}/receipt-link` with an active subscription, web view and edit grants, outside impersonation and global mode. When `financecheckout.receiptLinksEnabled` is false (default), link and classification writes return 403 (`receipt_links_disabled`).
- **Legacy incomplete proof:** Receipts with unlinked/unverified payments, unverified currency, or provider payouts fail closed (`409` `receipt_restricted`), and ambiguous same-day/later unlinked refunds fail closed (`409` `receipt_ambiguous_refund`), requiring manual review.

Supported public Bearer refund request example (read `patient_id` from `GET /api/v1/finances/{id}` first):

```json
{
  "transaction_type": "refund",
  "source_receipt_id": 50,
  "patient_id": 7,
  "amount": "50.00",
  "reason": "Returning an overpayment",
  "request_key": "0123456789abcdef0123456789abcdef",
  "payment_method": "cash",
  "liquidity_account": "safe_cash",
  "payment_date": "2026-12-22",
  "currency": "ILS",
  "exchange_rate": "1.000000",
  "amount_original": "50.00"
}
```

Missing ownership proof error example (`HTTP 400`):

```json
{
  "status": 400,
  "error": {
    "code": "refund_proof_incomplete",
    "message": "Reopen the original receipt, check the patient and include their patient ID before refunding.",
    "details": {
      "reason": "REFUND_PROOF_INCOMPLETE",
      "next_step": "open_original_receipt_or_invoice",
      "required_fields": ["source_receipt_id", "amount", "reason", "request_key", "payment_method", "patient_id"]
    }
  },
  "messages": {
    "receipt": "Reopen the original receipt, check the patient and include their patient ID before refunding."
  }
}
```

Responses and errors:

- Success returns HTTP `201` (or `200` with `request_replayed: true` on idempotent replay) containing the finance detail fields plus `amount_original`, `exchange_rate`, `liquidity_account`, `transaction_date`, `service_type`, `source_receipt_id`, `refund_payment_id`, `link_id`, `operation: "refund"`, `business_date`, and `request_replayed`.
- Missing `source_receipt_id` returns HTTP `400` (`refund_receipt_required`); missing or malformed proof fields return HTTP `400` (`refund_proof_incomplete`). Both include localized `error.message`, `error.details.required_fields`, `error.details.next_step: "open_original_receipt_or_invoice"`, and `messages`. `required_fields` includes `patient_id` whenever a valid internal 64-hex `expected_revision` is not supplied.
- Service rejections from [ReceiptAllocation](../app/Services/ReceiptAllocation.php) return the conflict HTTP status (`400`, `403`, `409`, or `503`) with `error.code` set to the lowercase reason (including `receipt_links_disabled`, `receipt_links_schema_required`, `receipt_classification_required`, `receipt_ambiguous_refund`, `receipt_classified_separate_income`, `receipt_evidence_mismatch`, `receipt_invalid_amount`, `receipt_refund_exceeded`, `receipt_partially_refunded`, `receipt_restricted`, `refund_proof_incomplete`, `settlement_not_found`, and `settlement_stale`), `error.details.reason`, `error.details.next_step: "open_original_receipt_or_invoice"`, and localized `messages.receipt`. Unclassified domain rejections return HTTP `409` (`receipt_refund_rejected`).
