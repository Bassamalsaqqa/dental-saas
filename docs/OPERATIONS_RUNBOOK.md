# Operations Runbook

Current production: [PROJECT_STATE](PROJECT_STATE.md). Installed production is `567821b0d77ec0a5fd5ad26bf6ab712d165584a4` (tree `3459e9809c7b5a5a2575d3f08d77543f0117fa30`), released December 10, 2026 by source-only cutover. Maintenance is OFF (`NORMAL_OPERATION`); the database remains 70 tables / 82 migration records. PHP is 8.3.37; the current observed MariaDB version is 12.3.4. Both `linkedScheduleAmendments` and `employeeSalaryPayees` remain OFF, and their three staged tables are absent. The dated Finance homepage, corrected financial services, ordinary appointment editing and unlinked statements are live. Linked-visit amendments and employee salary associations remain staged, synthetically verified and separately controlled. Future packets must use installed `567821b0` / `3459e980` as their compatible source base. This source-only cutover has a prepared recovery restoring `6e869e85` / `e5a074fd` while the schema expansion remains absent. After an amendment or employee association exists, preserve compatible readers and fix forward; old95 operational rollback is unsafe. Production DDL and global activation require the separate exact-stage approval. Keep maintenance through all DDL, range-index creation, semantic postflight and fresh-reader checks; reject extra CHECK constraints and unknown drift. Global transaction inspection needs unavailable PROCESS privilege; visible connections were inspected, but global lock absence is not certified. Recheck activity and use bounded waits at the DDL gate.

## Database

The migration commands below are ONLY for explicitly authorized isolated disposable environments. At the 2026-11-05 checkpoint, local business MySQL was stopped and earlier synthetic environments retired; recheck readiness. Do not migrate production or the local business database as routine verification. The dump command requires separate authorization for its named business source; it is not a synthetic test command. This runbook does not authorize any of these actions.

```powershell
php spark migrate
php spark migrate:rollback
```

Canonical UTF-8 dump without `CREATE DATABASE`:

```powershell
cmd /c "\"C:\xampp\mysql\bin\mysqldump.exe\" -h 127.0.0.1 -P 3306 -u root --default-character-set=utf8mb4 --routines --triggers --events --single-transaction --skip-lock-tables --set-charset --no-create-db democa_dental_saas > democa_dental_saas_schema_superadmin.sql"
```

The dump must stay untracked. Its filename is not proof of release compatibility; the retained local dump predates this release. Regenerate only after separately authorized changes to its named business source. Synthetic test-fixture changes do not require exporting business data.

## Build and Verification

```powershell
php spark routes
# Run only an inspected database-free file until an isolated SQL target is verified:
php vendor/phpunit/phpunit/phpunit --no-coverage --no-logging --do-not-cache-result <file>
# Do not rebuild the pinned Tailwind release artifact during setup; see README.md.
bash scripts/ci/saas_guardrails.sh
```

Targeted safety scans:

```powershell
rg -n "innerHTML|outerHTML|insertAdjacentHTML|\.html\(" app/Views
php spark routes | findstr /I "controlplane app-api api/v1 api/search"
```

## WhatsApp

Queue/dispatch commands can create records or send real messages. Use them only for an explicitly authorized operational task against the verified target, never as routine readiness checks.

```powershell
php spark whatsapp:ops-check
php spark whatsapp:queue-product-flows
php spark notifications:dispatch --channel whatsapp
```

Queue product workflows before dispatch.

## Continuing on another machine

Follow the current [README setup](../README.md#local-setup-and-continuing-on-another-machine). Clone the default release branch, install exact locked dependencies and configure a new private local environment. Databases, uploads, encryption keys, recovery archives and owner-only reference assets are transferred separately when needed. Do not infer that Git clone provisions a compatible database or licenses automatic migrations.

## Local Runtime

- Path: `C:\xampp\htdocs\dental-saas`
- Database: resolve connection settings privately from the local environment. The historical business schema `democa_dental_saas` on port 3306 is not a disposable development/test baseline; do not assume root or a blank password. Keep that business service stopped during isolated verification.
- Session cookie: `ci_session_saas`
- Tenant login: `https://localhost/dental-saas/auth/login`
- Control plane: `https://localhost/dental-saas/controlplane`

Use `.env` as runtime truth.

## Hostinger Deployment

### Connection & Environment
- **SSH Endpoint**: `ssh -p 65002 u556956644@89.116.192.222` (or via configured SSH alias `hostinger-dalel`)
- **Remote Repository Path**: `~/domains/palsync.net/public_html/denta`
- **Branch**: `release/production-20261017` (exact approved SHA/tree; `main` is not deployment authority)
- **Observed checkout (2026-11-05)**: installed SHA/tree matches the approved release, but its local branch is `main` tracking `origin/main`. Do not pull historical main or change production tracking during inspection; use the exact approved source.
- **Framework**: CodeIgniter 4 (use `php spark`, **never** `php artisan`)
- **Credentials Policy**: Never store passwords, private keys, or API secrets in repository files, logs, or commits.

### Controlled Production Release

Owner authorizes source integration and production deployment separately. Do not execute a release from this runbook alone.

1. Reconcile exact live SHA/tree with the approved release ref. Inspect hooks and deployment triggers read-only; do not assume a push is harmless.
2. Confirm explicit Hostinger PHP runtime `/opt/alt/php83/usr/bin/php`, applied 70 tables / 82 migrations (provider scheduling, treatment rooms, and nullable kiosk actor installed), and exact unapplied migration list. Evaluated clinics remain legacy/off until authorized activation. No blanket `spark migrate`, dependency installation or GitHub Actions.
3. Verify fresh recoverable off-host backup and prior isolated restore evidence. DB/files backups are not atomic; report that limitation. Save private source preimages with mode0700 directories/mode0600 files.
4. Execute only the reviewed exact-SHA deployment helper with its release-specific authorization flag. Source checkout needs umask0022; restore private umask0077 afterward. No archive overwrite, Git reset, protected-file replacement or local SQL import.
5. Preserve `.env`, root/public `.htaccess`, writable storage, uploads and customer records. Check source hashes and exact HEAD/tree/ref. The historical PR24 transition from 9e1f8558 allowed exactly the known root `.htaccess` overlay plus the three intentional tracked quarantine deletions (`_debug_diff.txt`, `index_public.php`, `redirect.php`), pinned to verified hashes and private recovery receipts; reject every other change. After PR24 integration at 6505bac3, those deletions are committed and only the known `.htaccess` overlay remains dirty. Future preflight must use the actual installed baseline, not reuse the old deletion allowance.
6. Essential postflight: authenticated tenant workflow, EN/AR critical pages, HTTP200 for JS/CSS (including `select2-init.js` and `contextual-workspace.js`), mode0644 for changed web assets, protected hashes and schema/data-preservation evidence. Do not broadly chmod unrelated files.

While controlled maintenance is active, missing legacy URLs may correctly return 503. Verify their physical absence and probe them through the reviewed private verification path; require 403/404 again after reopening. Never interpret a closed maintenance response as completed public containment.

### Rollback Guidance

Future packets must use installed `567821b0` / `3459e980` as their compatible source base. This source-only cutover has a prepared recovery restoring `6e869e85` / `e5a074fd` while the schema expansion remains absent. After an amendment or employee association exists, preserve compatible readers and fix forward; old95 operational rollback is unsafe. Production DDL and global activation require the separate exact-stage approval. Keep maintenance through all DDL, range-index creation, semantic postflight and fresh-reader checks; reject extra CHECK constraints and unknown drift. Global transaction inspection needs unavailable PROCESS privilege; visible connections were inspected, but global lock absence is not certified. Recheck activity and use bounded waits at the DDL gate. Preserve quarantine, protected overlays, environment, storage and recovery evidence. Never force-push, blanket migrate, restore an older business database over new activity or automatically drop staged evidence.

## Troubleshooting

- Migration namespace/parse failures: verify UTF-8 without BOM.
- SQL “Unexpected character at position 1”: dump was UTF-16; regenerate with `cmd` redirection.
- Tenant 404: confirm session has valid `active_clinic_id`, `global_mode` is false, plan is active, and route permissions match.
- Control-plane 404: confirm `global_mode=true`, no active tenant, and superadmin authorization.
- Hostinger `/auth/login` 404: verify Apache rewrite support and `RewriteBase /`.
- Missing styles: check asset URLs, deployed file identity and the preserved prebuilt artifact. Do not rebuild Tailwind as a repair shortcut; follow README asset preservation.
- Bash `E_ACCESSDENIED` on Windows: run guardrails in a working local Git Bash/WSL environment (GitHub Actions are prohibited); do not report it as a passing check.

## Documentation QA

```powershell
$active = git ls-files README.md AGENTS.md gemini.md docs
$active.Count
rg -n "docs/SaaS/verification|docs/verification|docs/SaaS/logs|docs/DECISION_LOG|docs/IMPLEMENTATION_LOG" $active
$active | ForEach-Object {
  $text = [System.IO.File]::ReadAllText((Resolve-Path $_), [System.Text.Encoding]::UTF8)
  if ($text.Contains([char]0xFFFD)) { $_ }
}
```

Expected: no stale-path or replacement-character output. Active count is informational; `START_HERE.md` is the authoritative map.

## Treatment-type migration recovery constraints (already deployed in PR22)

The exact treatment migration shipped on 2026-10-30; see PROJECT_STATE.md. The following describes its historical controlled procedure and recovery constraints, not an instruction to rerun it. For a separately authorized new target, review/apply only `2026-10-29-120000_WidenTreatmentTypeStorage` using a pinned single-migration runner after explicit production authorization; never blanket `spark migrate` with other pending migrations. Preflight must verify exact source/schema/history, no unrecognized or empty historical keys, unchanged attributes/constraints/indexes, required DDL/LOCK TABLES privileges, disk headroom and certified fresh encrypted off-host recovery. Inspect long transactions/metadata-lock waiters and choose a low-activity window. The explicit WRITE lock blocks treatment-table reads/writes while COPY DDL and before/after checks run; lock wait is bounded at5seconds, original SQL mode/wait restored. Measured native44-row copy took2.35seconds, not a production SLA or proof of zero interruption.

After authorized DDL verify VARCHAR100, same charset/collation/null/default/index/FK definitions, exact preserved historical records and single migration-history entry. Run only essential authorized synthetic rehearsal writes/read-only live checks. Source rollback leaves the widened column and every new key intact; `down()` intentionally refuses destructive narrowing. Never restore an older DB over subsequent activity or rewrite stored keys. Theme/scheduling/WhatsApp/corrections/checkout/contacts/derivatives stayOFF. See [scoped treatment evidence](ui-evidence/product-ux/treatment-storage.json).

## December 10 staged evidence release gates

Root accepted the frozen application/test/staged source; Owner authorized publication and exact release preparation. Installed source is `567821b0` / `3459e980` with 70 tables / 82 history rows after the verified source-only cutover. Use a fresh final-commit packet/checkpoint and actual destination evidence, never a prior attestation. Source-only cutover retains both new-write flags false and executes zero DDL; staged files remain outside canonical discovery.

Before separately authorized DDL, inspect actual destination columns/types/null/defaults/encoding, engines, keys/order/uniqueness, restrictive tenant FKs, every CHECK name/expression (including unexpected checks on employee tables), SQL mode/version/prefix, row counts/history, transactions/metadata locks, privileges and headroom. Stop on unknown drift or extra CHECKs; never normalize destructively. Execute only the exact pinned `2026-12-09-190000_CreateClinicEmployeePayees` then `2026-12-09-190001_CreateAppointmentScheduleAmendments` with deliberate history reconciliation, never blanket migrate. Expected additive scope is three tables, two parent indexes, one amendment date-range index and two history rows (normally 73/84; verify).

Keep tenant/API/worker traffic quiescent under approved maintenance throughout both stages, including amendment CREATE through range-index creation, semantic postflight, metadata-cache invalidation and fresh-reader verification, even with write flags OFF. A present incomplete table can fail ordinary reader readiness. On interruption retain maintenance and reenter only the exact recognized partial stage or fix forward; preserve partial objects and original rows.

`linkedScheduleAmendments` and `employeeSalaryPayees` are global application flags. Separate activation approvals must reflect this scope; enable one at a time only after schema/consumer acceptance. Use read-only live acceptance and separately approved genuine operator writes; do not manufacture customer entries. Disabling flags stops new writes but retains evidence readers. Once amendment or employee association evidence exists, old `95f76e54` is unsafe as operational rollback: retain compatible readers and fix forward under maintenance. No down/drop, erased evidence, inferred salary linkage, original clinical/financial rewrite or older business DB restore is authorized. Empty additive objects do not confer deletion authority. See [current work register](WORK_PROGRAM.md).

## Reviewed staged execution preparation — awaiting explicit approvals

The private up-only operator preparation is at `/home/t3dev/.denta-staged-ops-prep-vbe_qo57/OPERATOR_HANDOFF.md`; root review is `ROOT_REVIEW.json`. The two exact staged classes, semantic schema, complete CHECK sets, parent/range indexes, old rows/history, reasoned amendment and optional employee-link policy remain unchanged. A real owned MariaDB rehearsal passed 83 tables / 86 history rows to 86 / 88, including idempotent reentry, partial index/history repair and denial cases. This synthetic inventory is not production: the proposed destination remains 70/82 to 73/84. Root added effective-flags-OFF and history-transaction-begin guards; four direct flag guard checks passed. No production DDL or activation ran.

Execution still requires separate Owner database and activation approval, a fresh checkpoint from installed `567821b0` with restore proof, native MariaDB 12.3.4 admission, actual maintenance and Denta worker quiescence, reviewed real environment/maintenance fingerprints, and authenticated schema-aware postflight at 73/84. The production binding deliberately rejects execution until those facts are supplied. Hostinger API listed two unrelated cron jobs and no Denta job; neither unavailable SSH crontab nor unavailable global PROCESS inspection certifies external-worker inactivity. Preserve unrelated applications. Approvals were requested separately; neither is inferred from source deployment.
