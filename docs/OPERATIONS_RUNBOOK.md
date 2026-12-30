# Operations Runbook

Check [PROJECT_STATE](PROJECT_STATE.md) first. Never rerun completed migrations. Earlier helpers and pre-expansion source are unsafe for the expanded DB. Detailed historical prose: `git show cb6d572d:docs/OPERATIONS_RUNBOOK.md`.

## Diagnostic containment

Keep `display_errors`/`display_startup_errors` off, production env, `CI_DEBUG` off, toolbar/auto-routing off, and private `writable/logs`. Both entry paths suppress early display; CI4 development boot deliberately re-enables it. Incompatible runtimes return generic 503; never probe by downgrading live hosts. In private synthetic harnesses expect `FRAMEWORK_EXCEPTION_FAILED`, `FRAMEWORK_DB_*`, or `SENSITIVE_DIAGNOSTIC_SUPPRESSED`—keep raw traces/bodies out of tickets. Application filtering cannot protect upstream logs or arbitrary free text.

## Database

Isolated disposable environments only (never production or local business MySQL `democa_dental_saas` on `:3306`):

```powershell
php spark migrate
php spark migrate:rollback
# Authorized named business dump only (untracked, UTF-8 without BOM/CREATE DATABASE):
cmd /c "\"C:\xampp\mysql\bin\mysqldump.exe\" -h 127.0.0.1 -P 3306 -u root --default-character-set=utf8mb4 --routines --triggers --events --single-transaction --skip-lock-tables --set-charset --no-create-db democa_dental_saas > democa_dental_saas_schema_superadmin.sql"
```

### WalkInArrival release preflight

[WalkInArrival](../app/Database/Proposals/WalkInArrival.php) remains outside discovery and requires separate approval. Queue support checks column presence only. Inspect the target appointments definition before release. Require nullable `provider_user_id`, `room_id`, `chair_name` and `room_name_snapshot`. The proposed `walk_in_arrived_at` must be exactly `DATETIME NULL DEFAULT NULL` with no automatic update. Reject incompatible existing definitions. An absent arrival column means legacy admission only until an approved rollout. Compare existing bookings before and after. Preserve all rows and resource assignments and leave legacy arrival values null.

Before rollback, pause admissions and reconcile every clinic. Block queue-unaware code while any arrived walk-in has an arrival timestamp and both resource IDs null. Investigate partially assigned records. Resolve waiting visits with queue-aware workflows and retain original clinic-local arrivals through chair assignment and recovery. Keep the column and evidence. The proposal refuses destructive `down()`.

## Build and Verification

```powershell
php spark routes
php vendor/phpunit/phpunit/phpunit --no-coverage --no-logging --do-not-cache-result <inspected-db-free-file>
bash scripts/ci/saas_guardrails.sh   # do not rebuild pinned Tailwind CSS (see README.md)
rg -n "innerHTML|outerHTML|insertAdjacentHTML|\.html\(" app/Views
php spark routes | findstr /I "controlplane app-api api/v1 api/search"
```

## WhatsApp

Read-only health: `whatsapp:ops-check` (pass `--clinic-id` or omit for global). Never use the real queue as a test. Omitting `--clinic-id` when queueing selects **all clinics**. As of `5b69670e`, both ID formats are supported and bare, malformed or repeated IDs fail before scheduling. Dispatch sends older pending/stale backlog oldest-first—verify the reported scope, counts and ledger, and approve the full eligible backlog first. See [WHATSAPP_CURRENT_STATE](WHATSAPP_CURRENT_STATE.md).

```bash
[[ ${CLINIC_ID:-} =~ ^[1-9][0-9]*$ ]] && php spark whatsapp:queue-product-flows --clinic-id "$CLINIC_ID"
[[ ${CLINIC_ID:-} =~ ^[1-9][0-9]*$ ]] && php spark notifications:dispatch --clinic-id "$CLINIC_ID" --channel whatsapp
```

| Command | Safety rule |
| --- | --- |
| `whatsapp:seed-local-test` | Synthetic dev/testing only; never Hostinger. |
| `tenant:run-job` | Verified clinic + authorized job; consumes quota / can deliver. |
| `attachments:derive` | Approved clinic batches only; check lock/results. |
| `contracts:signing-recovery` | Reports by default; reconciliation needs approval + journals. |
| `rbac:sync` | Global role writes need separate authorization + grant diff. |
| `exports:prune` | Physical deletion disabled (exits nonzero). |

## Continuing on another machine and local runtime

Follow [README setup](../README.md#local-setup-and-continuing-on-another-machine). Clone `main`, install locked deps, transfer DBs/uploads/keys/recovery privately. Local defaults (`C:\xampp\htdocs\dental-saas`, cookie `ci_session_saas`, login `https://localhost/dental-saas/auth/login`, control plane `/controlplane`, `.env` as runtime truth). Keep business MySQL stopped during isolated tests.

## Hostinger Deployment

- **SSH/Path:** alias `hostinger-accounting`, repo `~/domains/palsync.net/public_html/denta`, CI4 (`php spark`, never `php artisan`).
- **Source/Checkout:** deploy only an approved SHA/tree verified against [PROJECT_STATE](PROJECT_STATE.md). Live checkout tracks historical `origin/main`—never pull, reset, rename, or reconfigure it. No secrets in Git/logs.

### Controlled Production Release

Requires separate Owner authorization for source integration and production deployment (never from this runbook alone).

1. Reconcile live SHA/tree with approved ref and inspect hooks/triggers read-only. Complete the [independent operator handoff](#independent-release-operator) before maintenance.
2. Confirm PHP `/opt/alt/php83/usr/bin/php`, table/migration counts from [PROJECT_STATE](PROJECT_STATE.md), ENV flags, schema/history digests. Do not rerun applied migrations, blanket `spark migrate`, install deps, or enable GitHub Actions.
3. Adapt private generator/regression suite for actual base, candidate, recovery tree, and guards. Require fresh candidate-bound off-host checkpoint (`<=24h`), verified socket-only restore, and plaintext teardown; verify capture start, unbound manifest, helper checksum, then bound packet before maintenance. Store preimages `0700`/`0600`.
4. Preserve `.env`, both `.htaccess` files, uploads, storage, data, quarantine (only root `.htaccess` overlay expected). The PR24 quarantine deletions are already committed; never reuse their former deletion allowance. Verify public 503 + admitted requests, visible workers, baseline under maintenance using absolute stage path.
5. Run only the reviewed exact-SHA helper (`umask 0022` checkout, `0077` private). No archive overwrite, reset, protected replacement, broad chmod, or local SQL import. Verify HEAD/tree/bytes/`0644` web assets.
6. For authorized DDL: verify pre-DDL data/source, apply only reviewed versions under gate, verify schema/history/unchanged rows, re-verify after auth checks. Keep maintenance on failure. Old-schema recovery helpers become ineligible after DDL.
7. For source-only releases, compare all rows, DDL, history, settings and protected files before and after EN/AR checks. Account separately for authorized login, session and locale effects. Check HTTP 200 and served JS/CSS hashes (including `select2-init.js` and `contextual-workspace.js`) at bare and versioned URLs. If served bytes differ from origin, purge only the DENTA+ CDN scope and recheck.
8. Confirm normal operation, gate revocation, API `401`, retired files absent (`_debug_diff.txt`, `index_public.php`, `redirect.php` → 403/404). A 503 during maintenance proves only the gate. Persist each session rotation, restore original locale, CSRF logout, and retain private evidence. Verify rollback against the recovery tree’s own page markers and assets.

### Independent release operator

The application release administrator owns the deployment, maintenance controller, account policy, evidence and reopening. Hostinger support owns unavailable hosting services or account access. A hosting dashboard cannot reconcile application authentication. Keep the source transition, the controlled sign-in and the public check in one reviewed private release adapter. Never make that adapter a public HTTP endpoint.

Before closing the site, hand a second authorized operator the private packet location and its approved SHA-256 through the established private channel. Confirm the operator can access the workstation, approved hosting transport, credential vault and separately held checkpoint materials without this conversation. Run an isolated end-to-end rehearsal with that operator taking over after the original process ends. Confirm the independent monitoring service reaches the on-call operator. A missing adapter, rehearsal, receiver or independent access blocks entry.

Use the reviewed local checkout and Python 3 on the operator machine. Set `PACKET` to the absolute private directory and `SEAL` to the separately approved digest. Never derive approval from a file you are about to run. The [supervisor](../scripts/release_operator.py) checks custody and binding. The private adapter remains responsible for authorizing and locking operations, observing production and persisting receipts. An earlier packet cannot authorize a new revision.

```sh
python3 -IB scripts/release_operator.py preflight "$PACKET" "$SEAL"
python3 -IB scripts/release_operator.py status "$PACKET" "$SEAL"
```

Start the following command under the independent operations service **before** maintenance. It observes immediately and then at most every 15 seconds between observations. Route critical syslog messages and exit code 2 to the on-call administrator. Test that route on the isolated deployment. Use a five-minute alert threshold unless the approved release sets a different limit. The watcher never writes production or reopens on elapsed time.

```sh
python3 -IB scripts/release_operator.py watch "$PACKET" "$SEAL"
```

Only the designated writer may start the approved release with `deploy`. If it stops, first confirm the old writer has stopped and inspect `status`. Use the same packet for takeover.

```sh
python3 -IB scripts/release_operator.py recover "$PACKET" "$SEAL"
python3 -IB scripts/release_operator.py status "$PACKET" "$SEAL"
```

| Observed state | Required adapter behavior |
| --- | --- |
| `ready` | Recovery refuses to start a new release. Deployment requires fresh authorization, exact revision, backup, restore, monitored handoff and all preflight checks. |
| `held` | Resume only the proven journal boundary under the original lock and active gate. Require two stable observations and a valid checkpoint. |
| `interrupted_auth` | Close admission, preserve the failed trace, verify the scoped revocation decision, reconcile prior attempts and reauthenticate normally only when safe. Refuse ambiguous changes. |
| `public_pending` | Confirm the normal controller, sealed intent and revoked admission. Complete missing receipt and read-only public verification. Never repeat the switch or reclose. |
| `complete` | Verify the final receipts and public operation. Repeated recovery has no effect. |
| `hold` or failure | Preserve the state, stop writes and escalate to the application administrator. Reobserve before deciding. Never force the gate or restore a database for a source incident. |

#### Private packet contract

- Use a private owner-only directory (0700) outside the web root and Git. Use regular single-link 0600 files. The approved `release.json` binds full Git IDs `base`, `candidate`, `tree`, SHA-256 fields `adapter`, `rehearsal`, `checkpoint`, Unix seconds `captured`, `alert_after` in seconds and effective `session` fields `rotation`, `expiry`, `destroy`. Pin all private dependencies in the adapter. It must independently validate the authorization, checkpoint identity, age, restore, source manifest and exact review.
- Generate `rehearsal.json` from verified receipts. Bind the same base, candidate, tree, adapter and session values. Record observed `rotation_at` in seconds, boolean `predecessor_retained` and a `passed` map for every scenario in the supervisor. Test credential login separately from timed rotation, interrupted verification, logout, peer preservation, expiry, failed changes, takeover and postflight. Exercise the actual controller in isolation. A mock test alone cannot approve maintenance.
- The supervisor calls `adapter.py OPERATION SEAL` from the private directory. Support read-only `observe` and the bounded operations `deploy`, `resume`, `reconcile`, `postflight`. Verify the seal on both sides. Emit only JSON with `release` equal to the seal, a `state` from the table, boolean `maintenance` and durable Unix timestamp `entered` for maintenance or pending public verification. Return a hold on any missing proof. Recheck the state under lock before mutation. Save evidence before and after each transition. A timeout is an unknown outcome.
- Preserve the private enrollment principal and generation as protected storage. Verify their bytes and the enforcing reader on every release and return path. Never remove a policy to make login succeed. Record session modification times and hashed request evidence, including independent anonymous probes. File retention does not prove access. Expiry does not prove revocation.
- Run `python3 -IB tests/standalone/ReleaseOperator.py` to check supervisor behavior. The test uses isolated processes and a simulated adapter. A production adapter and active receiver must be verified for each release. [December 30 incident](release/2026-12-30-recovery.md) records the integrated rehearsal and its limits.

### Rollback Guidance

Pin installed commit/tree from [PROJECT_STATE](PROJECT_STATE.md), installed fingerprints, and current post-activation `.env` SHA-256 (`0600`, recorded privately in the release vault; pre-activation preimage retained alongside).

| Installed | Private recovery ref | Recovery tree |
|---|---|---|
| `e9219329` | Prior source `86013e25` (evidence only after reopening) | `8f03aff73bbd617106d208464937013d457d17d8` |
| `86013e25` | Prior source `a9f99281` (evidence only after reopening) | `4d342b783f75aadecaf11aeff79397f979e1d5e8` |
| `a9f99281` | Prior source `beb41075` (evidence only after reopening) | `2521a9e32df1820a5fdbf78e193b6d24221dc7d9` |
| `beb41075` | Prior source `9a69a87c` (evidence only after reopening) | `db5f3e4b69497177b74c9df678a019c95e3cc249` |
| `9a69a87c` | Vault object `3b0b011d` (pre-DDL evidence only) | `47a41725c634d3a6e4375b0c5e89341861b421f0` |
| `c2cd9906` | `refs/recovery/c2cd9906` | `5b98ed4162179cbf8ebec0484b9730e92f29717f` |
| `d10afd1b` | `refs/recovery/d10afd1b` | `eaee996c0dcaf988a871ff9d7c89f7bfae720872` |
| `5b69670e` | `refs/recovery/5b69670e` | `000f91bf4132cce98c9305b9f600c7a6d33db406` |
| `ef936f02` | `refs/recovery/ef936f02` | `dc9799531b4d77dcc9b04422844af07403e768c8` |
| `0935a8ce` | Dec 18 private packet | `111e13a212e947cdd0961ffb36b9ca89fa699c78` |
| `f475a10b` | `refs/recovery/f475a10b` | `f85fd2ce` |

Retain `~/.denta-release-next-f475a10b/`, `~/.denta-release-f475a10b/`, and the pinned MariaDB `12.3.4` runtime required by the `9a69a87c` restore-verification helper (3 binaries hash-verified). Private `refs/recovery/*` entries above reside in the private release vault rather than ordinary local clones. Pre-expansion tree `0ddaf268` is ineligible. Never reuse attestations; match named FKs by definition if MariaDB reorders them. Global `PROCESS` was unavailable—bounded checks cannot prove global inactivity.

### PR 34 receipt-link rollout and recovery

Live since Dec 25 (`2026-12-22-000001_LinkStandaloneReceipts`, batch 66; `financecheckout.receiptLinksEnabled = true`; combined checkout, invoice replacement, WhatsApp, and all unapplied migrations stay off or deferred). See [WORK_PROGRAM](WORK_PROGRAM.md#money-evidence-and-rollout) and [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c).

- **Switch (`403`) before schema (`503`):** `FinanceCheckout::$receiptLinksEnabled` defaults `false` (lowercase env key `financecheckout.receiptLinksEnabled`; camelCase is ignored). When `false`, all `apply`/`move`/`release`/`refund`/`void`/`classify` writes fail closed with **`403 RECEIPT_LINKS_DISABLED`** even if `finance_receipt_links` is absent; readers continue honoring posted rows. When `true`, writes require `2026-12-22-000001_LinkStandaloneReceipts` (`finance_receipt_links` matching `ReceiptAllocation::compatibleDefinition()`, plus `currency`, `amount_original`, and `exchange_rate` on `finance_payments`). Missing/incompatible schema (e.g., `2417a4bf` `CHECK (leg IN (1, 2))`) stops writes with **`503 RECEIPT_LINKS_SCHEMA_REQUIRED`** before mutating rows. Never alter an existing ledger in a request or run an old writer over populated links.
- **Auth, classification & locked terms:** Requires active clinic, active subscription, `finance:view` + `finance:edit` (web rejects global mode and unvalidated impersonation, and permits a validated Super Admin clinic visit). Unlinked earlier-day (`historical_unclassified`) or drifted (`classification_terms_changed`) receipts require Web classification before allocation/API refund (`409 receipt_classification_required`; `separate_income` returns `409 RECEIPT_CLASSIFIED_SEPARATE_INCOME`). After `receipt_classify`, `changesClassifiedTerms()` blocks edits to patient/amounts/currency/rate/method/account/dates (`409 CONFLICT` API; rolled-back error Web); notes-only stays allowed while unlinked.
- **Post-use recovery & restricted cases:** `down()` refuses destructive rollback. Normalize only trailing InnoDB `AUTO_INCREMENT=<n>` when comparing populated `SHOW CREATE TABLE`. After posting, pause writes (`financecheckout.receiptLinksEnabled = false` blocks new writes `403`; idempotent replays still return `200`), keep link-aware readers active, reconcile, and fix forward. `ReceiptAllocation::inspect()` restricts unlinked/unverified legacy payments (`has_unlinked_payments`), unverified currency (`currency_unverified`), and provider payouts (`has_provider_payouts`), and `ReceiptAllocation::ambiguousLegacyRefund()` blocks automatic correction/classification (`409 RECEIPT_AMBIGUOUS_REFUND`) for unlinked non-cancelled refunds not strictly prior in `id`, `paid_date`, `transaction_date`, and `created_at`. Leave these restricted for manual `clinic_manager` / `finance_editor` review.

### PR 44 source recovery

Preserve the encrypted off-host backup, separate key, source journal and reviewed preimages. Service reopened on `738c7cd7`. The rehearsed pre-write return is no longer a live rollback authorization. Preserve intervening activity and obtain fresh recovery evidence for a new release.

### PR 42 source recovery

[Service reopened at `e9219329`](PROJECT_STATE.md#december-28-sidebar-release-e9219329). Preserve the verified checkpoint, separate key and source journal. The pre-write return window has closed. For a presentation regression, verify the served asset hashes and pursue a reviewed forward fix. Never restore a financial database to undo a sidebar change.

For future gates, record private session modification times and effective expiry alongside the checkpoint. If session cleanup runs during verification, reconcile every removed file against the archived timestamps and verify all remaining sessions. Account separately for the authorized demo session. Require a new stable observation and stop for any unexplained change. Never recreate expired sessions. Verify revocation against the previously admitted route.

### PR 40 source recovery

[Production reopened at `86013e25`](PROJECT_STATE.md#december-28-release-86013e25). The pre-write return window is closed. Retain both encrypted checkpoints, their separate keys, the private release journal, source preimages and isolated restore proofs. If an incident arises, preserve intervening activity, pause affected writes under incident authority and compare with an isolated restoration. Reconcile payments, receipt links, balances, booking evidence, audit history and attachments before a separately authorized forward fix. Never replace live data with the pre-release backup or replay the maintenance operation.

### PR 38 source recovery

[Service reopened at `a9f99281`](PROJECT_STATE.md#december-27-release-a9f99281). The pre-write rollback window is closed. Preserve the encrypted checkpoint, separate recovery key, verified source and private restore evidence. If a discrepancy appears, pause affected writes under incident authority, capture intervening changes and compare against an isolated restore. Reconcile receipt replacements, expense replay, balances, audit history and file ownership before an authorized forward fix. Never downgrade the writer or replace live data with a checkpoint after actual or uncertain writes.

### PR 37 source recovery

[Production reopened at `beb41075`](PROJECT_STATE.md#december-26-release-beb41075) with receipt links enabled. Preserve the encrypted checkpoint and release evidence. The pre-write return window closed at reopening. If writes occurred or are uncertain, retain the current readers, reconcile receipts, payments, balances and audit history, and fix forward under separate authorization. Never restore an older dump over later activity.

### PR 35 source recovery

For the December 25 release only. Reopened at `9a69a87c` (75/88, batch 66, `receiptLinksEnabled = true`). Pre-DDL vault object `3b0b011dce7fac6abe943d8be20be6dcef0bb4b3` is evidence only. On incident: set `financecheckout.receiptLinksEnabled = false` (`0600`, preserving other `.env` lines), keep `9a69a87c` readers, reconcile `finance_receipt_links`/`finance_payments`/`finances`/`activity_logs`, fix forward under separate authorization. Never call `down()`, drop the ledger, revert to `c2cd9906` over classified/linked rows, or restore older DB dumps over newer activity.

### PR 33 source recovery

Preserve `refs/recovery/c2cd9906` and bundle as evidence; prior writer cannot handle partial subscription settlements. Fix forward. Hostinger-only backup exception expired. Exclude dormant role-name migration.

### PR 32 source recovery

Preserve `refs/recovery/d10afd1b` and bundle as evidence; prior writer at `5b69670e` can discard unsigned exam narratives and omits report checks. Pause writes and fix forward.

## Troubleshooting

- Migration parse error: verify UTF-8 without BOM. SQL pos-1 error: dump was UTF-16.
- Tenant 404: check `active_clinic_id`, `global_mode=false`, active plan, permissions. Control-plane 404: `global_mode=true`, no tenant, superadmin.
- Hostinger `/auth/login` 404: check Apache rewrite + `RewriteBase /`. Missing styles: verify asset URLs/pinned CSS (do not rebuild). Windows Bash `E_ACCESSDENIED`: run guardrails in Git Bash/WSL (no GitHub Actions).

## Documentation QA

```powershell
$active = git ls-files README.md AGENTS.md gemini.md docs
$active.Count
rg -n "docs/SaaS/verification|docs/verification|docs/SaaS/logs|docs/DECISION_LOG|docs/IMPLEMENTATION_LOG" $active
$active | ForEach-Object { $t = [IO.File]::ReadAllText((Resolve-Path $_), [Text.Encoding]::UTF8); if ($t.Contains([char]0xFFFD)) { $_ } }
```

Expect no stale paths or U+FFFD replacement chars (`START_HERE.md` is the authoritative map).

## Treatment-type migration recovery constraints (already deployed in PR22)

Shipped 2026-10-30 (`2026-10-29-120000_WidenTreatmentTypeStorage`); never rerun. Any new target requires separate authorization, standalone pinned runner, preflight for exact metadata/keys/privileges/disk/off-host restore, bounded 5s `WRITE` lock, and post-DDL check. `down()` refuses destructive narrowing; never restore an older DB over new activity. [Evidence](ui-evidence/product-ux/treatment-storage.json).

## December 10 staged evidence rollout (completed)

Reached 73/84 on Dec 10 with customer rows/history preserved; do not repeat. Historical receipts: `/home/t3dev/.denta-release-f3849e74-phase73_84/` and `git show cb6d572d:docs/OPERATIONS_RUNBOOK.md`.

## Historical booking currency review

Match the restored database session time zone to the installed session before comparing evidence. A TIMESTAMP can shift relative to a DATETIME even when the underlying data is unchanged. Verify the individual document and receipt units with the application readers before proposing any evidence.

For a bounded review the hosted service accepts an owner-only (0600), non-symlink JSON policy outside public_html at `dirname(ROOTPATH, 2)/.denta-booking-history.json`. Include a `documents` map of reviewed document IDs to `BookingEvidence::fingerprint` values alongside the interval fields below. The fingerprint covers the original document, ordered settlements, currency settings and booking events. Expenses always require a document pin. Check team-finance access for salaries. Retire the private policy after confirmation and reconciliation. Evidence never establishes payment purpose or authorizes allocation.

1. Keep `FinanceCheckout::bookingHistory` empty until the clinic and period have an independently approved source. Obtain separate authority for any access to actual records. Keep the customer identifier, evidence and recovery material private. A schema hash, current settings, printed tender or a rate of one does not prove the historical unit.
2. On an authorized isolated copy, a manager with finance view and edit rights should locate the transaction and exact receipt reference. Compare the original invoice, related receipts, refunds, voids and adjustments against dated finance audit events and the approved historical ledger. Record the timestamp storage zone and clinic zone for each affected date, including midnight crossings. Preserve the original amount, tender, rate and booking date.
3. For a supported interval, prepare a server-owned policy keyed by the exact clinic ID. Use `stored_zone`, `clinic_zone` and inclusive `ranges` with `clinic_id`, `from`, `through`, `unit` and a private source reference in `source`. Rehearse the policy on synthetic equivalents first. Do not infer adjacent intervals, silently merge conflicting ranges or replace verified foreign evidence. Leave unresolved groups read-only.
4. Review the whole group and reconcile known totals by unit, the patient statement, receipts and reports. Document the proposed effect and reason. Stop for any disagreement, closed period or changed revision. Real policy installation and real confirmation require separate approval and a verified recovery point.
5. If separately approved, use the application review with the authorized operator and clinic context. Confirm the exact reviewed revision once. Reopen the group after any interruption and check the append-only currency evidence, unchanged originals, patient account and reports before considering a retry. If the evidence proves wrong, stop further confirmations and preserve the audit trail for an approved corrective decision. Removing the policy prevents new proposals and does not reverse previously recorded events.
