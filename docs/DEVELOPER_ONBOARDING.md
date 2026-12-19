# Developer Onboarding & Architecture Companion

<!-- proprietary-license-notice: Bassamalsaqqa -->
> **License:** Proprietary. Copyright (c) 2026 Bassamalsaqqa. All rights reserved. Third-party components retain their own licenses. See [LICENSE](../LICENSE) and [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).

Start with the [handover checklist](START_HERE.md#fresh-thread) and [local setup](../README.md#local-setup-and-continuing-on-another-machine).

## 1. Stack & Architecture Boundaries

- **Backend:** CodeIgniter 4 requires PHP 8.2+. The installed Hostinger CLI ran PHP 8.3.38 and local checks used PHP 8.4.29.
- **Presentation:** Native server-rendered PHP views (`app/Views`) with [Studio components](UI_STUDIO_COMPONENTS.md) ported from shadcn patterns and Tailwind CSS 3.
- **Controls and icons** use native Studio pickers and locally served Font Awesome Free 6.4.0 under `public/assets/vendor/fontawesome`. Historical `main_auth` and `main_control_plane` templates still reference external jQuery and Select2. Keep Studio independent of them and follow [asset policy](DECISIONS.md).
- **Database:** Check the [installed runtime](PROJECT_STATE.md). Local synthetic MariaDB 11.8.6 evidence does not imply cross-version schema parity.
- **Authentication & RBAC:** IonAuth handles session identity; `PermissionService` enforces tenant and platform permissions.
- **Session Management:** CodeIgniter FileHandler defaults to `writable/session/`, with cookie name `ci_session_saas`; verify runtime cookie settings and deployment overrides.
- **Pinned Stylesheet:** `public/assets/css/tailwind.css` is a reviewed, prebuilt artifact with exact SHA256:
  `3a51d2fffb54ae89fbb4188e3b1ddfc2bce09c7e81148adba78ce750b7fd801a`.
  Do not run routine asset builds; asset changes require temporary-directory verification.
- **Separate React/Lovable Frontend:**
  - [Shell source](https://github.com/Bassamalsaqqa/Dentacare-Shell/tree/b5212be0) has a matching deployment layout. The exact source of the installed build and its support status are unverified.
  - When cloned locally into `frontend/`, it is git-ignored and is **not** a Git submodule or subtree. The parent repository tracks zero files beneath `frontend/`.
  - Build invariants: Vite `base: '/app/'`, `outDir: '../public/app'`, `emptyOutDir: true`, `BrowserRouter basename="/app"`, locked via `package-lock.json`.
  - API contract for future integration (the inspected Shell client still uses mocks). Use only `/app-api/v1/*` using session cookies and CSRF tokens. React code must never use Supabase, client auth tokens (localStorage/sessionStorage), or Bearer auth. See [`docs/refactor/LOVABLE_STRATEGY_CODEX.md`](refactor/LOVABLE_STRATEGY_CODEX.md).

---

## 2. Release Truth & Git Reference

Use [PROJECT_STATE](PROJECT_STATE.md) for GitHub and Hostinger identities and [WORK_PROGRAM](WORK_PROGRAM.md) for open findings. A documentation commit can advance `main` without an application deployment.
- **Post-DDL Recovery Boundary:** Historical recovery ref `refs/recovery/447f00ce` (`fbfffc446b415a2d687f4b51ce1288b346b8be98`, old tree `49b45c80`) is preserved evidence only. After the December 13 expansion, pre-expansion source is unsafe. Preserve all evidence and use compatible 74/87 readers, the current ENV guard and a fresh verified checkpoint.

---

## 3. Setup & Environment Configuration

### Prerequisites
- PHP 8.2+ (CLI 8.3 verified) with extensions: `intl`, `mbstring`, `mysqli`, `curl`, `json`, `gd`, `openssl`, `xml`, `zip`.
- Composer 2.2+.
- Node/npm compatible with committed tooling lockfile; do not upgrade dependencies during setup.
- Git (Linux or Windows with Git Bash).
- Clean checkout hygiene: tracked files exclude `vendor/`, `node_modules/`, and transient artifacts; dependencies are installed locally via locked manifests.

### Setup Commands (Linux / macOS / Git Bash)
```bash
# 1. Clone repository on authoritative branch (if starting clean)
git clone --branch main https://github.com/Bassamalsaqqa/dental-saas.git
cd dental-saas

# 2. Install locked PHP dependencies (when authorized for local development)
composer install --no-interaction --no-scripts --no-plugins

# 3. Install locked root JavaScript tooling (when authorized for local tooling)
npm ci --ignore-scripts --no-fund

# 4. Optional: Install locked frontend dependencies (if frontend sub-repo is cloned)
if [ -f "frontend/package.json" ]; then
    (cd frontend && npm ci --ignore-scripts --no-fund)
fi

# 5. Initialize environment configuration
[ ! -f .env ] && cp .env.example .env
```

### Configuration Invariants
- Copy `.env.example` to `.env` **only** if `.env` does not already exist.
- `.env` holds private configuration: base URL, database connection, and encryption key (`app.encryption.key = hex2bin:...`).
- **No Blank-Password Defaults:** Authoritative connection settings must be explicitly configured for your local isolated database.
- Keep dormant features and outbound delivery disabled. Use actual Config/clinic-setting contracts for each feature, not invented environment flag names; do not run message dispatchers during setup.

---

## 4. Test Tiers & Execution Rules

Tests are strictly divided into database-free pure checks and isolated synthetic suites.

### Tier 1: Pure Unit Tests & Source Guardrails (Database-Free)
Safe for routine execution without a running database:

```bash
# Run SaaS guardrails (validates DOM sinks, group auth helpers, reviewed raw queries, fonts)
bash scripts/ci/saas_guardrails.sh

# Check for unapproved DOM sinks in views
rg -n "innerHTML|outerHTML|insertAdjacentHTML|\.html\(" app/Views

# Verify git whitespace formatting
git diff --check

# Run pure database-free test suite (when composer/npm dependencies are installed)
npm test
```

*Database Warning:* Do not run tests like `tests/unit/AppApiFoundationTest.php` in routine pure checks; their `setUp` initializes database connections. Only run files enumerated in `package.json` under `test:unit`.

### Tier 2: Isolated Synthetic SQL & HTTP Tests
- **Approved Target:** `scripts/TestDatabasePreflight.php` requires the exact schema `democa_dental_saas_test`, an approved loopback connection, disjoint business configuration, and live ownership checks.
- **Port Rules:** Business MySQL on port 3306 must remain **OFF**. Synthetic test listeners run on loopback port 3307.
- **Datadir Protection:** Port 3307 prior recovery datadir is strictly protected, not categorically disposable. This machine must independently prove synthetic database isolation (dedicated disposable schema, loopback binding, verified ownership, clean teardown) before running database-backed tests.
- **Lifecycle & Teardown:** Test runners must verify ownership, clean up synthetic fixtures, and shut down isolated test instances upon completion.
- On the prepared local test machine only, set `MARIADB_BASE` to the matching private MariaDB 11.8.6 `usr` directory. Run `python3 -B tests/regression/administrator/run.py --workspace` for bilingual signed-in HTTP checks, `--routes` for route and filter records (lines starting with `{"method"`), `--workflows` for focused SQL tests, `--history` for clinical preservation or `--dispatch` for isolated queue tests with fake transport. Run serially. The supervisor requires the pinned synthetic donor and free ports, then retires its own copy. Do not substitute an existing database.
- For `--workspace`, set `DENTA_WORKSPACE_BROWSER=1` to check inventory rollover, batch dates, the CSV and Settings navigation. `DENTA_WORKSPACE_REFLOW=1` checks HTML, toolbar and main content widths with local assets after shutdown. Both use Playwright Core and sandboxed Chromium. Run [HTTP sampling](../tests/regression/perf-http/README.md#signed-in-workspace) separately.
- **Focused DB-Backed Unit Command (outside canonical `npm test`):**
  ```bash
  php scripts/safe_test_runner.php --no-coverage --no-logging --do-not-cache-result tests/unit/Issue29PostCommitAndSlotAdviceTest.php
  ```

---

## 5. Local Synthetic Bootstrap & Known Gaps

`php scripts/DeveloperSandboxBootstrap.php --dry-run` prints an offline proposal derived from source. Confined worker, executor, and connection bridge (`scripts/DeveloperSandboxWorker.php`, `scripts/DeveloperSandboxExecutor.php`, `scripts/DeveloperSandboxConnectionBootstrap.php`) are merged for offline tool preservation; all apply/reset refusal and fail-closed security guards remain active. Execution requires separately reviewed explicit isolated-target authorization. Do not treat these tools as routine install steps.

The corrected synthetic baseline passed 77 of 90 reviewed migration definitions, with 13 explicitly excluded. Verification found 68 application tables and one ownership marker, 37 foreign keys and zero orphans in those relationships. All-source table verification remains unavailable. See [issue 29 evidence and limits](WORK_PROGRAM.md#issue-29-verification). Run repository preflight before SQL or HTTP writes.

- **Target Separation & Safety:** Developer schema `democa_dental_saas_dev` is distinct from automated test schema `democa_dental_saas_test`. Port 3306 remains OFF by policy; check loopback ports and ownership before starting a runtime. Test proofs and recovery vaults are preserved. A stopped synthetic datadir may be retired only after ownership/reference checks and a verified preservation archive. Never run blanket `php spark migrate` or import customer recovery dumps. Consult [`docs/WORK_PROGRAM.md`](WORK_PROGRAM.md).

---

## 6. Domain Authority & Security Invariants

Use the [tenant contract](SaaS/TENANT_CONTEXT_CONTRACT.md) for server-owned clinic scope and 403/404 denials. Control Plane requires superadmin and `global_mode=true`. Keep the impersonation banner visible and non-dismissible. Regenerate the session on exit. New raw tenant queries require explicit review. See [exact exceptions](SaaS/guardrails/raw-tenant-queries.allowlist).

Keep [public Bearer requests](API_CONTRACT.md) with `X-Clinic-Id` separate from [session App API requests](APP_API_CONTRACT.md#app-api-vs-public-api) with CSRF on writes. Both return JSON without redirects.

Follow [clinical evidence](CLINICAL_CURRENT_STATE.md), [charge and allocation ownership](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain) and [finance corrections](FINANCE_CURRENT_STATE.md). Preserve signed records, receipts, journals and service calculations. Keep provider compensation separate from supplier payables. A schema alone cannot authorize clinic transitions, theme persistence or delivery. Never assume delivery is mocked.

## 7. Release, Maintenance & Recovery Procedures

Publication, deployment, migrations and activation each need explicit Owner authorization. Follow the [controlled release](OPERATIONS_RUNBOOK.md#controlled-production-release) for the exact installed SHA/tree and approved ref. Only the reviewed release helper may update source. Never pull, merge manually or overwrite the checkout with an archive. Preserve `.env`, `.htaccess`, `public/.htaccess`, `public/uploads/` and `writable/`. Review any migration separately.

On failure keep maintenance in place and follow [rollback guidance](OPERATIONS_RUNBOOK.md#rollback-guidance). Prefer a compatible fix forward under the [post-expansion constraints](#2-release-truth--git-reference). Retain encrypted checkpoints and isolated restore proofs. Never restore an older business database over later activity.

## 8. Ownership & Asset Handover

The Owner grants repository and Hostinger hPanel/SSH access separately. Keep credentials, keys, session secrets and customer data out of Git. Transfer encrypted backups and `DentaPrivateRecovery` vaults only through private authenticated channels outside the repository.

Retain all `docs/ui-evidence/` records, including [UI acceptance](ui-evidence/product-ux/README.md). The historical `sucrase` update preserved `package.json` and pinned Tailwind bytes. That check recorded zero npm audit findings and GitHub alerts. Recheck before making a current advisory claim.

## 9. Key Documentation Map

[Start Here](START_HERE.md) indexes domain contracts, [architecture references](refactor/README.md) and [decisions](DECISIONS.md).
