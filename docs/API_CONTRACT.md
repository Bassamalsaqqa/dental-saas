# API Contract v1 (Stateless)

## 2026-10-15 — Public Bearer authority hardening

`/api/v1/*` requires a valid Bearer token owned by an active global account and strict positive-decimal `X-Clinic-Id`. Zero, signs, fractions, scientific notation and overflow are rejected. The clinic, membership and tenant role must be active and eligible for that clinic; subscription and exact route permission are enforced. Browser cookies, session clinic and web impersonation cannot supply missing membership or platform bypass. Authorization failure is JSON; runtime context is cleared on denial and after the request. Unavailable authorization returns JSON 503 rather than preserving stale authority.

Tenant authority is `clinic_users.role_id`; historical global tenant roles and unscoped overrides cannot extend it. Route filter declarations use supported comma-separated `permission:module,action`. Public search payloads remain unchanged. First-party web controls now use `/api/search/*` with session authority; this does not broaden public API delegation or existing app API patient CRUD impersonation.


Status: Active
Scope: `/api/v1/*`
Authority: This contract is the source of truth for v1 behavior.

Hard rule: `/api/v1/*` MUST NOT return redirects or HTML and MUST NOT use 404 concealment for auth/tenant/entitlement failures.

Superseded API contracts remain available through Git history. This file is authoritative.

---

## 1) Authentication (Bearer)

Required header:
- `Authorization: Bearer <token>`

Rules:
- Cookies are ignored for auth decisions on `/api/v1/*`.
- Missing or invalid Bearer -> 401 JSON (pre-controller).

---

## 2) Tenant Context (Header)

Required header:
- `X-Clinic-Id: <integer clinic_id>`

Validation (pre-controller, ApiV1AuthFilter):
- Missing -> 422 `tenant_context_missing`
- Non-integer / malformed -> 422 `tenant_context_invalid`
- Clinic not found -> 422 `tenant_context_invalid`
- Authenticated user not a member -> 403 `tenant_context_forbidden`
- Clinic disabled/suspended -> 403 `tenant_context_forbidden`

---

## 3) Subscription Standing (Date Window)

Enforcement point: ApiV1AuthFilter pre-controller via PlanGuard standing checks.

Locked model:
- status values: active | paused | canceled | expired
- Trial is date-based via start_at/end_at (no trialing status).
- end_at is exclusive.
- No grace window is implemented.

Standing decision:
- Valid only if status==active AND within (start_at/end_at) window.
- Invalid standing -> 403 `subscription_inactive`

---

## 4) Permissions (RBAC)

Enforced by PermissionFilter on the route:
- Missing permission -> 403 `forbidden` (pre-controller)

---

## 5) ActorContext (Audit Attribution Contract)

Purpose: audit integrity across stateless and session contexts.

Precedence (locked):
- API v1: bearer context (user_id + token_id)
- Web: session user_id
- Jobs/CLI: system actor

Required fields (minimum):
- actor_user_id
- actor_type: session | bearer | system
- actor_token_id (nullable)
- clinic_id (nullable)
- route, method
- ip, ua

Rule: actor_user_id=0 is forbidden unless actor_type=system with explicit reason_code.

---

## 6) Error Semantics (Canonical)

API MUST NOT use 404 concealment for:
- authentication
- tenant context
- subscription standing
- RBAC
- quota limits
- feature flags

Status mapping:
- 401: `unauthenticated`
- 422: `tenant_context_missing` / `tenant_context_invalid`
- 403: `tenant_context_forbidden` / `subscription_inactive` / `forbidden` / `feature_disabled`
- 429: `plan_quota_exceeded` (and `rate_limited` reserved)
- 409: `signed_clinical_note_immutable` when a signed Examination is targeted by update/delete

Error JSON shape:
```json
{
  "error": {
    "code": "unauthenticated",
    "message": "Authentication required.",
    "details": {}
  }
}
```

The six unsupported Bearer mutations (POST to `patients` or `examinations`, PUT or DELETE to either resource by ID) retain the legacy CodeIgniter 501 response with numeric `status` and `error` fields and text in `messages.error`. Treat HTTP 501 as unsupported and never parse the localized message. Authentication, clinic, subscription and permission failures precede record lookup. Authorized examination updates and deletes still return 404 for concealed records and 409 for signed notes before reaching the unsupported operation. These controller errors also use the legacy envelope. The first-party session API is separate.

For the standard envelope, clients MUST use `error.code` and MUST NOT parse `error.message`.

---

## 7) Non-Goals

- No CSRF requirements for `/api/v1/*`.
- No session initiation, no cookie auth.
- No redirects (including to login or clinic select).
- No API v2 in this phase.

## 8) Related Contracts

- Control plane entitlements: `docs/SaaS/CP-01_CONTROL_PLANE_ENTITLEMENTS_CONTRACT.md`
- Tenant context mechanics: `docs/SaaS/TENANT_CONTEXT_CONTRACT.md`
