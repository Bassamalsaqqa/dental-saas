# Current improvement work

## December 1 roadmap — checkpoint 2026-12-03

Owner authorizes functional repairs, acceptance, publication, controlled deployment and preservation-checked cleanup. Codex supervises supported Codex/AGY delegates; one application writer, isolated runtime ownership. Keep native CI4/PHP, Tailwind3/Studio, EN/AR/RTL. Full rewrite deferred; no GitHub CI.

**Source:** published `15af79dfce583a7b345b1ddbe56100e8b8acbea1` plus accepted contract-audit/concurrency, migration inventory and mode-warning follow-up on `release/production-20261017`. Resulting commit/tree is recorded in the private publication receipt; publication does not mean deployment.

**Production:** read-only refreshed December 2: `3cb232b2ad2b5bdb9d4f28f4b4dff592818f49b8`, tree `49b45c80923d8bff9c897caaf133ab09aef69a6c`, expected root `.htaccess` overlay only. PHP8.3.37/MariaDB11.8.9,68 InnoDB tables,79 migrations. Clinics19/21/26 remain legacy/off. No production DDL or activation performed. Do not pull/reconfigure the historical live main checkout. See PROJECT_STATE and OPERATIONS_RUNBOOK.

## Accepted implementation

- P1: patient checked insert/audit/commit/rollback and uncertain-outcome recovery; independent patients.view encounter destination gate; stale-slot response CSRF generation guard.
- Clinic-scoped prescriptions and roles; membership/reference-aware deletion locks. Staff role/status editing, serializable EN/AR errors and actor/target separation. Shared identity stays read-only under existing authority.
- Doctor IDs from existing eligible clinic members; independent room IDs; clinic hours; doctor OR room conflict checks under canonical locks. Notes-only edits preserve retired assignments and evidence. Room create/rename/reactivate/retire uses impact proof, retained exceptions and atomic audit.
- Latest Issue29 comment7351327233: recorded room IDs/snapshots now reach Today, lists, calendar/inspector, details, print and patient history without per-row lookups. Optional patient projection fields are schema-guarded. Clinic-only settings use canonical mode and clearly disclose ignored advanced overrides; ordinary hours and rooms remain accessible. Advanced data is preserved.
- Clinic-only transition requires actual preview proof even with zero conflicts. Supervisor fixed a shared-validator compatibility bypass; real routed denial, successful apply, stale/replay/CSRF/authority guards passed.
- Profile/Role/Finance invalid-save errors are serializable; passwords never retained. Historical migration85 pins preserved with separately pinned room and actor sources; sandbox source inventory87, historical baseline77 unchanged.

## Acceptance evidence

Private0600 receipts under `~/.reception-acceptance-receipts/`; never commit runtime secrets or customer records.

- Prior published fixes: `qa_combined_gates_20261202.json`, `qa_final_compact_closeout_20261202.json`, `release_source_candidate_20261202.json`. Preserve original receipts/log prefixes and distinguish later appended runtime logs.
- Follow-up frozen source: `issue29_room_settings_handback_20261202.json`; subsequent supervisor proof and patient-projection repairs are captured in `test-narrow-final-20261202/receipt.json` (31 hashes).
- `test-final-20261202/handback.json`:19 Settings/room methods passed;2 patient-history failures were genuine projection defect. Supervisor repair recheck:3 tests/79 assertions, EN/AR snapshots after rename/retirement; queries386→386 and room queries9→9 for2→10 visits. No unresolved failure remains in those tested methods. Remaining-route probes5/35 passed.
- `test-resume-20261202/handback.json`: API patients25/111, API foundation19/66, salary/provider finance8/116. Previous cached HTTPS/date/fixture mistakes were harness issues, not application repairs. Clinical/files and provider/lab checks are recorded in `agy-independent-20261202/receipt.json`.
- Final canonical npm303 tests/2998 assertions plus JS checks passed; guardrails,26 PHP lints, JS syntax and diff checks passed. Supervisor separately passed projection5/54 and activation3/42.
- Performance: `test-final-20261202/performance-measurements.json`,63 samples over7 routes on small synthetic dataset1 patient/20 appointments/10 invoices. Patient uses fresh processes; no warm-cache or production capacity claim. Median queries dashboard273/patient462; permission and tenant-role resolution account for188/273 and338/462 respectively. `test-narrow-final-20261202/sql-family-analysis.json` identified the permission-query target; accepted joined-authority optimization results are below.
- Permission optimization: bounded fresh authority join replaces four model reads in `getTenantRoleId`; no request cache added because complete raw-write/transaction invalidation is not established. In-memory SQL + platform/permission mocks passed5 tests/49 assertions (actor/clinic/connection, immediate denial, role mutation, commit/rollback, global/impersonation/API); lint/guardrails/diff passed. Saved baseline retained without rerun. After runtime preflight stopped before startup: unexpected loopback3342 listener PID1511266; no connection, teardown or change to that unowned runtime. No routed gain claimed. Private0600 `permission-request-20261202/implementation-handback.json` records diff/hashes and method. Next: supervisor reconcile runtime ownership, then one owned3307 same-fixture seven-route after run + existing P0AuthorityReviewTest; compare complete results to retained baseline before acceptance.
- Dev npm security repair (`package-lock.json` only, `package.json` unchanged): updated `sucrase` `3.35.0` → `3.35.1` within `tailwindcss@3.4.17` (`^3.35.0`), replacing `glob@10.5.0` (`cross-spawn@7.0.6`, `minimatch@9.0.9`, `foreground-child@3.3.1`) with `tinyglobby@0.2.17` (`fdir@6.5.0`, `picomatch@4.0.7`). Isolated `0700` temp `npm ci --ignore-scripts` and `npm audit` passed with 0 vulnerabilities (down from 4: 1 critical, 3 moderate); temporary unminified/minified CSS builds matched baseline SHA256 (`dbab64b3...` / `347b85fb...`; historic pinned `public/assets/css/tailwind.css` unchanged at `3a51d2fffb54ae89fbb4188e3b1ddfc2bce09c7e81148adba78ce750b7fd801a`); `npm run test:js` passed. GitHub Dependabot alerts #33/#35/#36 require push to default branch for GitHub rescan closure; private0600 receipt `dependabot_repair_7bdd4a9d_20261202.json`.

- Final signing/schema acceptance: `schema-rehearsal-20261203/routed-handback.json`5/112, `resume-handback.json`actor DDL/row preservation, and supervisor canonical components receipt. Kiosk audit records NULL user with explicit kiosk metadata; staff routes require actual authorized identity. Existing canonical users FK is retained where present; captured production has no actor FK and none is invented. Clinic lock precedes consistent capture, preserving concurrent complete winner/replay. Actor source SHA `a733d93ea2ad7df12d3cddf9063d4535392f8fa6607ba4ba6d8c4de0f2051e3d`; forward-only recovery preserves attribution. Old nonnullable schema fails kiosk before publication.
- Latest Issue29 comment7359858295: ordinary legacy Hours hides clinic-only readiness warnings; attempted clinic-only activation still fails server readiness. Real EN/AR GET/save/rejection passed. Current PHP303/3002 and all3canonicalJS scripts passed separately; npm wrapper and earlier host fork failures remain recorded, not mislabeled as full npm success. Runtime is stopped; business3306 and unrelated3342 untouched.

## Remaining execution gates

1. Publish accepted follow-up and record exact SHA/tree; refresh exact-SHA release package from actual commit, preserving accepted safeguards. Do not repeat completed review cycles.
2. Bounded whole-app matrix completed: clinical baseline/visit atomicity, signed notes/addenda, inventory consumption/overdraw/rollback/tenant-parent/COGS, signing races/faults, enabled synthetic kiosk and report appointment filters passed. Evidence `remaining-gates-20261202/handback.json`9/134 plus contract repair5/126 and final routed5/112. This does not certify every report/filter, storage fault or browser/mobile/keyboard path. Production features remain off.
3. Permission optimization accepted: four model reads replaced by one fresh joined authority read, no cache. Same-fixture five reproduced routes: queries40.7–45.2% lower; median latency12.3–18.3% lower. Dashboard273→162 queries, patient462→261. Independent authority8/47, focused5/49, npm303/2998+JS passed. `permission-after-independent-20261202/acceptance-receipt.json` records raw evidence and limits: small dataset, in-process dispatch, fresh patient processes; two historical-only baselines, calendar-events median latency4.7% higher. No production-capacity claim.
4. Bind production runner to exact provider→room→actor migration chain and rehearsed schema stages (79→82 history). Captured68-table baseline DDL matched exactly on local MariaDB11.8.6 versus production11.8.9; no customer rows imported. Provider/room expansion passed; actor relaxation preserved a nonempty row and existing absent FK, changed only nullability, second direct up was no-op. Existing private runner still needs final source alignment and fresh checkpoint. Never blanket migrate or force recorded migrations down.
5. Fresh recoverable encrypted off-host checkpoint, final PHP8.3 checks, protected fingerprints, maintenance/recovery, authenticated EN/AR postflight and exact source cutover. Production DDL and activation retain separately scoped gates. Preserve additive data and future visits; never map historical identities by labels.


## Simple booking policy

Existing active doctor/senior_doctor clinic roles suffice; no Owner staff list or extra qualification policy. Rooms may use doctor names or practical labels. Clinic hours govern clinic-only booking; no per-doctor setup required. Keep stable separate doctor/room IDs and original doctor payment identity. No financial or historical reinterpretation.

## Cleanup and preservation

- Supervisor local synthetic cleanup freed321417216 allocated bytes; original evidence retained (`supervisor_synthetic_cleanup_20261202.json`).
- Hostinger obsolete9aa89680/bc5dbaa6 staging copies retired after off-host restore and supervisor830-file SHA verification:830 files/122dirs,69124096 allocated bytes from pre-manifest blocks and verified absence. Private receipts in `~/.denta-offhost-preservation-20261202/`; live SHA/tree/protected/recovery guards unchanged. Supervisor independently confirmed target absence and installed SHA/tree.
- Retain active3cb232b2 staging, immediate recovery6ddc1fa7 and its448953be alternates provider,20261017 active exporter/protected inventory, containment/quarantine. Two apparent duplicate local checkpoints share one inode; deleting either saves0 archive blocks, so both retained.
- GitHub has2 branches/0 open PRs. Historical main has unique485a1982; four non-ancestor archive tags preserve unique work. Retain them. Further cleanup requires exact ownership/reference and preservation checks; customer/storage/evidence/licenses/Owner assets are not clutter.

## Invariants

Fail closed for auth, clinic membership, RBAC, entitlements and Control Plane separation. Bearer API and first-party CSRF/session contracts remain distinct. Preserve original clinical/signed evidence, financial receipts/calculations/replay/locking/audits. No business fixtures, migrations, resets, broad cleanup or dependency/Tailwind rebuild as routine tests. Inspect actual diffs and tests, not agent claims. Use the existing register and concise contracts; private operator evidence stays outside Git.
