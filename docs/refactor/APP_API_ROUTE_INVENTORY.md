# Session App API routes

## Implemented

[Routes.php](../../app/Config/Routes.php) registers 12 method/path pairs under `/app-api/v1/`. Apply [HTTPS, session, CSRF and JSON rules](../APP_API_CONTRACT.md#app-api-vs-public-api). All writes require CSRF. Patient routes require active tenant membership, subscription and the listed permissions. Preserve JSON 404 for missing or foreign patients.

| Method | Relative path | Access or behavior |
| --- | --- | --- |
| GET | `csrf` | Token refresh before or after login |
| GET | `bootstrap` | Session, clinic, permissions and features |
| POST | `auth/login` | Session login |
| POST | `auth/logout` | Authenticated logout |
| POST | `clinic/switch` | Validate membership and regenerate session |
| GET | `patients` | `patients:view` |
| GET | `patients/{id}` | `patients:view`, strong ETag |
| POST | `patients` | `patients:create`, server-owned clinic |
| PATCH | `patients/{id}` | `patients:edit`, [optional If-Match](../APP_API_CONTRACT.md#optional-conditional-edits) |
| GET | `patients/{id}/history/appointments` | `patients:view` and `appointments:view` |
| GET | `patients/{id}/history/examinations` | `patients:view` and `examinations:view` |
| GET | `patients/{id}/history/treatments` | `patients:view` and `treatments:view` |

## Not implemented

Beyond the three [read-only histories](../APP_API_CONTRACT.md#2026-10-22---bounded-patient-module-histories-development), there are no patient sections, deletion, workspace aggregate, timeline, attachments or standalone modules. `/controlplane-app-api/v1/*` remains reserved. Keep public Bearer routes, web search and page AJAX separate. [React integration](LOVABLE_STRATEGY_CODEX.md) requires approval.
