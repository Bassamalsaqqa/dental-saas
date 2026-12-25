# Operations Runbook

Check [installed production and recovery](PROJECT_STATE.md) first. Do not repeat completed migrations. Earlier release helpers and pre-expansion source are unsafe for the expanded database.

## Diagnostic containment

Keep PHP display_errors and display_startup_errors off at the host, including before PHP can parse either front controller. Confirm production environment, CI_DEBUG off, toolbar absent, auto-routing off and private writable/logs available. Both entry paths suppress early display. CI4 development boot deliberately re-enables it. An incompatible runtime should return generic 503. Never downgrade a live host to probe this.

For release verification use an owned synthetic copy and the test preflight below. Check 404 on legacy diagnostic names, denied app source paths and guarded dashboard access. Verify the effective host overlay separately under release authorization. Do not expose diagnostic routes or submit sample creation or messaging. Inject synthetic failures only in a private harness. Expect FRAMEWORK_EXCEPTION_FAILED with cause flag and bounded class, FRAMEWORK_DB_* or SENSITIVE_DIAGNOSTIC_SUPPRESSED. Correlate by event and time. Keep raw exceptions, URLs, request bodies and traces out of support tickets. Check server/access logs and retention separately. Application filtering cannot protect upstream logs or arbitrary free text.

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

Only run queue or dispatch for an approved target with sending authorized. For a read-only health check, pass the approved clinic ID to `whatsapp:ops-check`. Omitting it reports global health. Never use the real queue as a test. The [pilot checklist](WHATSAPP_CURRENT_STATE.md) records the remaining prerequisites.

Omitting the clinic ID when queueing selects **all clinics**. Confirm the approved ID independently. Use the separate argument form below for compatibility with earlier releases. As of `5b69670e`, both ID formats are supported and bare, malformed or repeated IDs fail before scheduling.

Dispatch can send **older pending or stale WhatsApp messages** for the selected clinic, oldest first. Verify the reported scope, counts and ledger. Proceed only if the entire eligible backlog is authorized.

```bash
# Queue only, in the approved environment
[[ ${CLINIC_ID:-} =~ ^[1-9][0-9]*$ ]] && php spark whatsapp:queue-product-flows --clinic-id "$CLINIC_ID"
```

```bash
# Only after verifying the queue
[[ ${CLINIC_ID:-} =~ ^[1-9][0-9]*$ ]] && php spark notifications:dispatch --clinic-id "$CLINIC_ID" --channel whatsapp
```

### Other operational commands

| Command | Scope and checks |
| --- | --- |
| `whatsapp:seed-local-test` | Isolated synthetic targets only. It can write platform secrets and plan settings. Only development and testing environments are accepted. Never run on Hostinger. |
| `tenant:run-job` | Require a verified clinic and an authorized job. Check the job audit. Report reruns consume quota and notification jobs can deliver. |
| `attachments:derive` | Approved clinic batches only. Check the lock and results before resuming. |
| `contracts:signing-recovery` | Reports by default. Reconciliation requires approval and verified signing journals. |
| `rbac:sync` | Global role writes require separate authorization and grant comparison. |
| `exports:prune` | Physical deletion is disabled. The refusal returns a nonzero exit status. |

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
- **SSH** Use the verified operator alias `hostinger-accounting` on the original operator machine. On another machine verify host identity, user and destination independently.
- **Remote Repository Path**: `~/domains/palsync.net/public_html/denta`
- **Source** Develop on `main`. Deploy only an approved SHA and tree verified against [installed state](PROJECT_STATE.md).
- **Live checkout** Historical `main` tracks `origin/main`. Never pull, rename or reconfigure it. Verify the exact installed SHA, tree and protected overlay before any operation.
- **Framework**: CodeIgniter 4 (use `php spark`, **never** `php artisan`)
- **Credentials Policy**: Never store passwords, private keys, or API secrets in repository files, logs, or commits.

### Controlled Production Release

Owner authorizes source integration and production deployment separately. Do not execute a release from this runbook alone.

1. Reconcile exact live SHA/tree with the approved release ref. Inspect hooks and deployment triggers read-only; do not assume a push is harmless.
2. Confirm explicit Hostinger PHP runtime `/opt/alt/php83/usr/bin/php`, installed table and migration inventory from PROJECT_STATE, current ENV flags and exact installed schema/history. The two staged evidence migrations are already applied; do not rerun them. Clinic managers supply missing doctors and rooms before their first new booking. Do not infer resources or switch flags. No blanket `spark migrate`, dependency installation or GitHub Actions.
3. Adapt a private generator copy and regression suite for the actual base, approved candidate, compatible recovery tree and current guards. Verify ref, manifest, checksums, source hashes, native PHP lint, ownership and destination preflight. Require a fresh candidate-bound off-host checkpoint (at most 24 hours old) and a verified socket-only restore including plaintext teardown. Verify the capture start time, unbound manifest and exactly one helper checksum before binding, then independently verify the bound packet before maintenance. SQL and file streams are sequential. Keep preimages in private 0700 directories with 0600 files.
4. Preserve `.env`, both rewrite files, writable storage, uploads, data and quarantine. Only the known root `.htaccess` overlay is expected. The PR24 quarantine deletions are already committed. Never reuse their former deletion allowance. Authenticate privately. Verify public 503 and admitted requests, check visible workers and capture the current baseline under maintenance. Pass an absolute private stage path for capture and verification because the acceptance helper changes its working directory to the application root.
5. Execute only the reviewed exact-SHA helper with release-specific authorization. Use umask 0022 for source checkout and restore 0077 for private work. No archive overwrite, Git reset, protected-file replacement, broad chmod or local SQL import. Verify HEAD, tree, source bytes and 0644 web assets.
6. For an authorized expansion, verify original data and source before DDL. Apply only the reviewed migration versions under the gate, verify their schema and history, compare every previous row and definition excluding only intended schema changes, and verify again after authenticated checks. A source recovery helper pinned to the old schema is ineligible after DDL. Keep maintenance active on failure and reconcile partial state before continuing.
7. On source-only releases compare all rows, definitions, migration history, settings and protected files before and after authenticated EN/AR checks. Require verified postflight before releasing maintenance. Check HTTP 200 and served JS/CSS hashes including `select2-init.js` and `contextual-workspace.js`. Compare origin and served bytes before a scoped CDN purge and recheck.
8. Confirm normal operation, gate revocation and API denial semantics. Require physical absence of `_debug_diff.txt`, `index_public.php` and `redirect.php` plus public 403/404 after reopening. A 503 during maintenance proves only the gate. Persist each session rotation, restore the original locale, sign out with CSRF-protected POST and retain private evidence. Verify rollback against the recovery tree’s own page markers and assets.

### Rollback Guidance

Future packets must pin the installed commit and tree in [PROJECT_STATE](PROJECT_STATE.md), actual installed fingerprints and the current post-activation `.env` SHA-256 (`0600`, recorded privately in the release vault; pre-activation `9a69a87c` preimage retained alongside it). Look up the bundle by its recovery commit in the release vault. Verify the current ref and bundle against the [release record](PROJECT_STATE.md#recovery-and-evidence).

| Installed release | Private recovery reference | Recovery tree |
|---|---|---|
| `9a69a87c` | Vault recovery object `3b0b011d` (pre-DDL evidence only) | `47a41725c634d3a6e4375b0c5e89341861b421f0` |
| `c2cd9906` | `refs/recovery/c2cd9906` | `5b98ed4162179cbf8ebec0484b9730e92f29717f` |
| `d10afd1b` | `refs/recovery/d10afd1b` | `eaee996c0dcaf988a871ff9d7c89f7bfae720872` |
| `5b69670e` | `refs/recovery/5b69670e` | `000f91bf4132cce98c9305b9f600c7a6d33db406` |
| `ef936f02` | `refs/recovery/ef936f02` | `dc9799531b4d77dcc9b04422844af07403e768c8` |
| `0935a8ce` | December 18 private packet | `111e13a212e947cdd0961ffb36b9ca89fa699c78` |
| `f475a10b` | `refs/recovery/f475a10b` | `f85fd2ce` |

Retain `~/.denta-release-next-f475a10b/` and `~/.denta-release-f475a10b/`. Also preserve the pinned MariaDB `12.3.4` runtime referenced by the `9a69a87c` restore-verification helper (restored from the retained verified package after cleanup, with all 3 binaries hash-verified). Do not remove it during routine cleanup. The pre-expansion tree `0ddaf268` is ineligible. Never reuse release attestations. Match named foreign keys by exact definition when MariaDB changes their order during isolated restore. Preserve protected overlays, storage, quarantine, keys and unique proofs. Global PROCESS inspection was unavailable. Bounded observations cannot establish global inactivity.

### PR 34 receipt-link rollout and recovery

See [the work register](WORK_PROGRAM.md#money-evidence-and-rollout) for isolated rehearsal scope and [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c) for the live December 25 deployment (`2026-12-22-000001_LinkStandaloneReceipts` applied in batch 66; `financecheckout.receiptLinksEnabled = true` in production `.env`; combined checkout, invoice replacement, WhatsApp, and 11 other pending migrations stay off/deferred). Future changes require separate authorization.

- **Write switch (`403`) vs missing schema (`503`):** [FinanceCheckout](../app/Config/FinanceCheckout.php) defaults `$receiptLinksEnabled = false` (env: `financecheckout.receiptLinksEnabled`; CI4 `BaseConfig` lowercases the short class prefix, so camelCase `financeCheckout.receiptLinksEnabled` is silently ignored). When `receiptLinksEnabled` is `false`, all new `apply`, `move`, `release`, `refund`, `void`, and `classify` writes fail closed with **`403 RECEIPT_LINKS_DISABLED`** — **even when `finance_receipt_links` is absent** (the switch check runs before the schema check). Readers (`ReceiptAllocation` history/voids, `StandaloneReceiptProjection`, and the read-only Web `finance/{id}` panel) continue honoring posted `finance_receipt_links` and classification state while paused.
- **Authorization, unlinked Web classification & API handoff:** `ReceiptAllocation` mutations and Web submissions (`POST finance/{id}/receipt-link`, opened from `GET finance/{id}#receipt-links`) require an active clinic, active subscription, and both `finance:view` and `finance:edit` (Web also rejects impersonation and `global_mode`). When writes are enabled, unlinked earlier-day receipts (`historical_unclassified`) or receipts whose terms drifted (`classification_terms_changed`) require explicit Web classification (`patient_advance` or `separate_income`) before allocation or API refund (`409 receipt_classification_required` on `POST /api/v1/finances`). Receipts classified as `separate_income` remain blocked from allocation/refund (`409 RECEIPT_CLASSIFIED_SEPARATE_INCOME`) unless reclassified while still unlinked.
- **Protected terms vs notes-only edits:** Once a receipt has a `receipt_classify` audit, `ReceiptAllocation::changesClassifiedTerms()` blocks edits to `patient_id`, amounts, currency/rate, payment method, liquidity account, and dates (`409 CONFLICT` on API `PUT /api/v1/finances/{id}`; rolled-back retry error on Web `Finance::update`), while notes-only edits remain allowed while unlinked.
- **Compatible schema prerequisite & early-draft stop (`503`):** When `receiptLinksEnabled` is **`true`**, writes require `2026-12-22-000001_LinkStandaloneReceipts` (`finance_receipt_links` matching `ReceiptAllocation::compatibleDefinition()`, plus `currency`, `amount_original`, and `exchange_rate` on `finance_payments`). Missing tables or earlier incompatible draft tables (such as pre-release `2417a4bf` with `CHECK (leg IN (1, 2))`) stop all writes with **`503 RECEIPT_LINKS_SCHEMA_REQUIRED`** before mutating any row. Never alter an existing ledger in a request or run an old writer over populated links.
- **After first use & forward recovery:** `LinkStandaloneReceipts::down()` refuses destructive rollback. Before the first link row is written, an empty table can stay in place while older code reads unchanged records. Once `finance_receipt_links` has posted rows (note InnoDB advances table-level `AUTO_INCREMENT=<n>` on `SHOW CREATE TABLE` after inserts; normalize only that trailing table option when verifying DDL parity), keep writes paused (`financecheckout.receiptLinksEnabled = false` blocks new writes `403`; idempotent replays still return `200`), keep link-aware readers active to preserve posted balances and history, reconcile posted links/payments/audits, and fix forward under separate authorization. Never roll back to an incompatible reader or restore an older database over subsequent activity.
- **Legacy incomplete proof & ambiguous refunds:** `ReceiptAllocation::inspect()` restricts unlinked/unverified legacy payments (`has_unlinked_payments`), unverified currency (`currency_unverified`), and provider payouts (`has_provider_payouts`), and `ReceiptAllocation::ambiguousLegacyRefund()` blocks automatic correction/classification (`409 RECEIPT_AMBIGUOUS_REFUND`) when a patient has an unlinked non-cancelled refund on the same day or later (not strictly prior in `id`, `paid_date`, `transaction_date`, and `created_at`). Leave these restricted for manual `clinic_manager` / `finance_editor` review.

### PR 35 source recovery

Production reopened at `9a69a87c` (`75` tables / `88` migrations, `batch=66`) with `financecheckout.receiptLinksEnabled = true`. The pre-DDL recovery object `3b0b011dce7fac6abe943d8be20be6dcef0bb4b3` in the private vault is retained as evidence only and is ineligible once DDL has executed. For any incident, pause new receipt writes via `financecheckout.receiptLinksEnabled = false` (mode `0600`, preserving all other `.env` lines), retain link-aware `9a69a87c` readers, reconcile `finance_receipt_links`, `finance_payments`, `finances`, and `activity_logs`, and fix forward under separate authorization. Never call `down()`, drop `finance_receipt_links`, revert to `c2cd9906` over classified/linked rows, or restore an older database dump over newer activity.

### PR 33 source recovery

After reopening at `c2cd9906`, preserve the recovery ref and bundle as evidence. The previous writer cannot safely handle new partial subscription settlements. Fix forward from the installed tree under separate authorization. The [Hostinger-only checkpoint exception](PROJECT_STATE.md#recovery-and-evidence) expired with this release. Future releases require a fresh checkpoint under the standard procedure. Exclude the dormant role-name migration from routine operations.

### PR 32 source recovery

Production reopened at `d10afd1b`. The opportunity to revert under uninterrupted maintenance has ended. Preserve `refs/recovery/d10afd1b` and its verified bundle for evidence. The previous writer at `5b69670e` can discard unsigned examination narratives. Its reader rejects `report_activity` and omits the current financial report checks. For an incident, keep affected writes paused and use a reviewed forward fix that preserves independent narratives, signed evidence, report access and current authorization. Never restore an earlier customer database to reverse a code change.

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

## December 10 staged evidence rollout (completed)

Both exact reviewed additive stages completed under maintenance, including parent/range indexes and native CHECK/FK/column/history validation. The December 10 rollout reached 73/84, with the original customer rows/history preserved. The first native parent-nullability guard stopped before DDL; the subsequent metadata slowdown was resolved by the reviewed equivalent-query source fix. Both feature flags then passed separate fresh-process preservation/read/timing checks before normal release. Do not repeat these stages. Historical controls and receipts are in `/home/t3dev/.denta-release-f3849e74-phase73_84/`; historical attempts remain evidence only. No broader schema change, unrelated feature activation, guessed historical identity or destructive recovery is authorized by this runbook.
