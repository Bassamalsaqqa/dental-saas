# Developer onboarding

<!-- proprietary-license-notice: Bassamalsaqqa -->
> **License:** Proprietary. Copyright (c) 2026 Bassamalsaqqa. All rights reserved. Third-party components retain their own licenses. See [LICENSE](../LICENSE) and [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).

Start with the [handover checklist](START_HERE.md#fresh-thread) and [local setup](../README.md#local-setup-and-continuing-on-another-machine).

<a id="1-stack--architecture-boundaries"></a>

## Architecture boundaries

Trace a request through [routes](../app/Config/Routes.php), [filters](../app/Config/Filters.php), controller and service before changing [Studio views](UI_STUDIO_COMPONENTS.md). Use native PHP controls, local icons and Tailwind 3. Keep legacy jQuery and Select2 dependencies out of Studio.

- IonAuth authenticates web users. [PermissionService](../app/Services/PermissionService.php) authorizes actions. Fail closed on invalid identity, membership, role, clinic or entitlement. Scope tenant records and private file streams to the authorized clinic. Preserve [403/404 rules](SaaS/TENANT_CONTEXT_CONTRACT.md). New [raw tenant queries](SaaS/guardrails/raw-tenant-queries.allowlist) require explicit review.
- Control Plane requires active superadmin authority, `global_mode=true` and no active tenant. Governed impersonation runs in tenant mode. Keep its banner non-dismissible and regenerate the session on exit.
- [Sessions](../app/Config/Session.php) default to files in `writable/session/` and cookie `ci_session`. Verify overrides privately. The project expects `ci_session_saas`.
- Preserve signed [clinical evidence](CLINICAL_CURRENT_STATE.md), [receipts and journals](FINANCE_CURRENT_STATE.md), replay identity, locks and audit history. Services own calculations. Keep provider compensation separate from supplier payables.

| JSON interface | Authority |
| --- | --- |
| [Public `/api/v1/*`](API_CONTRACT.md) | Stateless Bearer plus `X-Clinic-Id`, validated through `ApiRuntimeContext` |
| [App `/app-api/v1/*`](APP_API_CONTRACT.md) | Same-origin session, server-owned `active_clinic_id` for tenant requests, CSRF on writes |
| [Web `/api/search/*`](APP_API_CONTRACT.md) | Read-only session search in the active clinic |

Return JSON without HTML or redirects. The [separate React client](refactor/LOVABLE_STRATEGY_CODEX.md) stays mock-only until integration is approved. Use only the App API for that client. Never add Supabase, browser-stored tokens or Bearer access. Keep `frontend/` ignored. Its build clears the tracked `public/app/` directory. The [inspected Shell](https://github.com/Bassamalsaqqa/Dentacare-Shell/tree/b5212be0) matches the layout, but installed provenance and support remain unverified.

<a id="4-test-tiers--execution-rules"></a>

## Verification

Inspect tests and bootstraps before execution. For source checks run `git diff --check` and `bash scripts/ci/saas_guardrails.sh`. With dependencies installed, `npm test` runs the [selected PHPUnit and JavaScript checks](../package.json). Avoid blanket PHPUnit runs. Even [AppApiFoundationTest](../tests/unit/AppApiFoundationTest.php) connects to a database in setup.

Run `php scripts/ci/frontend_rebuild_guard.php` with the full Git history. The default guard checks the fixed activation baseline `c2cd9906`, pinned application source, HEAD, index, working files and [view inventory](UI_CLINIC_DAY_COVERAGE.csv). See [project state](PROJECT_STATE.md) for the installed release. The first observed route is a sample. A pending row carries no acceptance. Update the source pin and inventory digest only after reviewing the next source diff and evidence. Use `--pr22` or `--pr33` for historical checks and `--final` for outstanding human acceptance. Run `python3 -B tests/regression/FrontendReleaseGuard.py` for the offline regression.

### Database isolation

Verify listener ownership and database identity on this machine. Keep business MySQL (`democa_dental_saas`, port 3306) stopped. Protect prior 3307 data directories and recovery vaults. A port number proves neither ownership nor disposability. Require a verified preservation archive and reference checks before any authorized retirement.

- **Development** uses `democa_dental_saas_dev` on `127.0.0.1:3307`. `php scripts/DeveloperSandboxBootstrap.php --dry-run` only proposes a plan. [Baseline checks](WORK_PROGRAM.md#issue-29-verification) covered a subset of migrations. Preserve [executor safeguards](../scripts/DeveloperSandboxExecutor.php). Execution needs separate target approval. Never reset or overwrite an existing database.
- **SQL and HTTP tests** require a disposable synthetic copy, loopback 3307, `democa_dental_saas_test`, separate business configuration and [repository preflight](../scripts/TestDatabasePreflight.php) including live ownership checks. Stop on any mismatch. For focused database tests use [the guarded runner](../scripts/safe_test_runner.php). Its `--check-only` can report an absent target as eligible for provisioning. That result cannot establish readiness.

On the prepared machine only, set `MARIADB_BASE` to the private MariaDB 11.8.6 `usr` directory. The [administrator runner](../tests/regression/administrator/run.py) requires its pinned synthetic donor and free ports 3307 and 57591. Run serially from the repository root.

```sh
python3 -B tests/regression/administrator/run.py --workspace
```

This checks signed-in English and Arabic pages. Optional `DENTA_WORKSPACE_BROWSER=1` exercises stock and settings. `DENTA_WORKSPACE_REFLOW=1` checks captured layouts after shutdown. Both require Playwright Core and sandboxed Chromium. Run [timings](../tests/regression/perf-http/README.md#signed-in-workspace) separately. Other selections include `--routes`, `--workflows`, `--history` and fake-transport `--dispatch`. Never use a real queue or assume delivery is mocked. Verify donor integrity, fixture cleanup and shutdown of owned services after each run.

## Release and recovery

Repository and Hostinger access are granted separately. Transfer secrets and encrypted `DentaPrivateRecovery` material privately outside Git and web roots. Keep keys separate. Follow [approval gates](../README.md#deployment) and the [controlled release](OPERATIONS_RUNBOOK.md#controlled-production-release). Verify the [installed SHA/tree and schema](PROJECT_STATE.md), approved ref, independent review, current ENV guard and a fresh restore-tested checkpoint. Only the reviewed helper may update production. Never pull, reset, merge manually or overwrite from an archive. Preserve `.env`, both rewrite files, uploads, writable storage and customer data.

On failure keep maintenance active. After reopening pause affected writes and [fix forward](OPERATIONS_RUNBOOK.md#pr-32-source-recovery). Never restore over later activity. Preserve pre-expansion `refs/recovery/447f00ce` (`fbfffc446b415a2d687f4b51ce1288b346b8be98`, tree prefix `49b45c80`) as evidence only. Recovery must support the expanded schema and current record semantics.
