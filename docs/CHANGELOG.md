# Changelog

## 2026-12-07 — Production cutover of `38f8f12c` (Zero-DDL 70/82) & post-deploy housekeeping

- **Installed live at `https://denta.palsync.net`:** Zero-DDL source cutover installed `38f8f12c71bff36498d41037c425d83d8a9c50d4` (tree `78a28b34ea3de9a9b1f43ef9b4e35eeac40ab39a`) on PHP `8.3.37` / MariaDB `11.8.9`, preserving `70` InnoDB tables / `82` migrations (`schema_sha256=06272e74...`, `history_sha256=425fe733...`, `actor_nullable=YES`), `.env`, `.htaccess`, `public/.htaccess`, `public/index.php`, `tailwind.css` (`3a51d2ff`), and `main`/`origin/main` tracking (`/home/t3dev/.denta-release-38f8f12c/CUTOVER_HANDBACK_38f8f12c.md`). Subsequent docs-only housekeeping commits advance repository `HEAD` on `release/production-20261017` without changing installed `38f8f12c`.
- **Cutover & checkpoint verification:**
  - Off-host AEAD checkpoint `denta-checkpoint-20261207T143306Z` (`38bd446b...`, `38,441,003` B) passed isolated socket-only MariaDB `11.8.6` restore (`70` tables, `82` migrations, `10,147` rows, `96` durable manifest entries matched in `/home/t3dev/.denta-restore-verify-38f8f12c/restore_proof.json` and `teardown_proof.json`; sequential DB/files streams, not atomic).
  - Applied `82` manifest paths, verified `8` served assets + `/assets/js/select2-init.js` & `contextual-workspace.js` HTTP `200`, passed EN/LTR & AR/RTL `6`-route gated checks, released maintenance (`NORMAL_OPERATION`, gate secret revoked, probe `404`), and passed reopened authenticated read-only `GET` normal-workflow acceptance including `/appointment/create?date=2025-01-15` (no min-date blocker) and `/appointment/available-time-slots?date=2025-01-15&duration=30` (`31` slots, zero production writes; `/home/t3dev/.denta-operator-session-20261207T1439Z/normal-workflow-acceptance.json`).
  - **Review & open-item status:** Separate Dody read-only review remains **pending** (not claimed completed); `metadata-v2` local loopback HTTP gains remain scoped to `43.0%–61.2%` vs `6b490da7` (not production `50–80%`); evaluated clinics `19`/`21`/`26` remain `legacy`/OFF on genuine doctor/room/membership/future-visit blockers; GitHub Issue #29 read-only review comments `7485222922` / `7485228965` at `38f8f12c` are recorded in `WORK_PROGRAM.md` / `PROJECT_STATE.md` with no application source changes in this housekeeping commit.
- **Post-deploy preservation-checked cleanup:** Retired superseded Hostinger stages (`6ddc1fa7` before `448953be`, `447f00ce`, `3cb232b2`, `bc6d8e94`, `4c147808`, `.denta-targeted-scheduling-447f00ce*`) and non-protected `.denta-stage-20261017` entries (`556,027,904` allocated bytes freed after SHA-256 verification against `/home/t3dev/.denta-offhost-preservation-20261207/`), and locally retired `12` stale synthetic `data/` directories (preserving one canonical fixture `past-appointment-followup-20261207/data`), `6` `*_src` clones, `6` `parity_html*` directories, `101` `runtime` scratch/`__pycache__` directories, `2` empty `1802b8bd` placeholders, `2` expired Dec 6 cookies, and `52` `/tmp/denta*` test dirs (`2,659,291,136` allocated bytes freed after verified archiving in `/home/t3dev/.denta-local-synthetic-preservation-20261207/`), preserving all receipts, diffs, logs, screenshots, proofs, configs, keys, non-empty backups, saved `0600` credentials, stopped dev harness `.trial-harness-issue29-ee3b5ff36090`, and Owner UI assets.

## 2026-12-07 — Retrospective appointment entry & Issue #29 fail-closed reconciliation (installed at `38f8f12c`)

- Published and subsequently installed (`38f8f12c`) retrospective appointment entry and Issue #29 fail-closed reconciliation on `release/production-20261017` on top of `metadata-v2` (`4c147808`), Batch 1/2/3 (`b9938478`), and `6b490da7` (no performance expansion):
  - **Create vs reschedule temporal policy:** Ordinary **new** appointment creation (`id === null`) and creation slot advice (`AppointmentSchedulingService`, `Appointment.php`, `Api/Appointment.php`, `Studio` booking/calendar/quick-drawer views and JS) permit valid past (yesterday / earlier today) and ongoing (`start < now < end`) intervals across normal entry points and `legacy` / `advanced` / `clinic_only` modes without adding permissions, clinic settings, lookback cutoffs, migrations, or separate workflows. **Rescheduling** (`id !== null`) and edit slot advice remain strictly **upcoming-only**, and existing historical/in-progress notes-only edit locks (`PAST_APPOINTMENT_LOCKED` / HTTP `409`), clinical/financial locks, working hours, overlap/DST checks, tenant isolation, and clinic-first locking remain unchanged. See reconciled [scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).
  - **Truthful recording, queue safety & procedure contract:** Recording timestamps (`created_at`, `created_by`, activity logs) record actual wall-clock time and actor (never backdated), with zero automatic clinical completion, financial records, or stale `appointment_confirmation` notifications (`WhatsAppWorkflowService` skips `APPOINTMENT_IN_PAST`; `ClinicWorkflowClaimService` rejects started confirmation claims while preserving explicit follow-up workflows without an invented age cutoff). Accepted-procedure scheduling (`clinical_procedure_id`) remains strictly **upcoming-only** (`PROCEDURE_REQUIRES_UPCOMING` localized EN/AR error; `TreatmentProcedureIntegrationService::scheduleAcceptedProcedure()` uses fail-closed `ClinicSchedulingSettings::timezone()` without a server-timezone fallback).
  - **Visibility, fail-closed booking mode & diagnostic privacy:** `AppointmentModel::getNextAppointmentForPatient()` and `PatientWorkspaceHistoryService::summary()` exclude past and earlier-today visits (`appointment_date` + `appointment_time >= now`), while patient timeline, appointment lists (`?date=`, `?view=all`), calendar/dayboard redirects, and `/api/v1/appointments` (`date` / `from` / `to` filters) surface retrospective visits on their actual appointment date. Unknown initial scheduling mode fails closed unavailable (never `legacy`) in `ProviderDirectoryService::getBookingContextForPresentation()`, and diagnostic error logs in `Finance.php` and `PermissionService.php` emit structured event/exception-class fields without raw `$e->getMessage()`.
- **Verification & attribution:**
  - **Codex supervisor acceptance** (`/home/t3dev/.reception-acceptance-receipts/past-appointment-followup-20261207/supervisor_acceptance.json`): matched all `37` final source/test SHA-256 hashes unchanged, independently inspected core create-vs-update temporal guards, slot intent, confirmation enqueue/claim checks, truthful timestamps, visibility/date filters, historical locks, fail-closed booking mode, diagnostic privacy diff, and timezone-fallback removal, and passed `49` standalone workflow checks (`ClinicWorkflowStandalone.php`), `26` privacy/context tests (`901` assertions across `B09DiagnosticPrivacyTest.php` `16`/`693` and `MetadataV2PreflightAndBookingContextTest.php` `10`/`208`), and `git diff --check`. Separate Dody read-only review remains **pending** (not claimed completed).
  - **Luong preserved runtime & browser receipts** (`/home/t3dev/.reception-acceptance-receipts/past-appointment-qa-20261207/final_handback_receipt.json` and `/home/t3dev/.reception-acceptance-receipts/past-appointment-followup-20261207/final_handback_receipt.json`; not independently repeated by Codex): canonical serial `npm test` (`343` PHPUnit tests / `3,958` assertions across `26` files + `5` JS suites), `scripts/ci/saas_guardrails.sh` (`0` DOM sinks in `app/Views`), isolated MariaDB `127.0.0.1:3307` (`democa_dental_saas_test`) focused suites after the timezone fix (`TreatmentProcedureIntegrationServiceTest` `7`/`36`, `PR3IndependentTemporalTest` `12`/`167`, `PhaseBClinicalAtomicityTest` `3`/`14`, `PhaseBBackendTest` `7`/`52`), prior unchanged `3`-mode (`clinic_only` / `advanced` / `legacy`) session/Bearer HTTP matrix, all **four EN/AR desktop/mobile browser viewports** (`EN 1280x800`, `AR/RTL 390x844`, `AR/RTL 1280x800`, `EN 390x844`, `0` horizontal overflow, `>=44px` touch targets), and the explicit **retrospective `120.00` ILS clinical/sign/treatment/invoice/payment journey** on appointment `#247` (`2026-12-06`, patient `#296`, truthful `2026-12-07` recording timestamps, `0` notifications, `14` activity logs, checkout `422 charges_uninvoiced` and invoice balance guards verified, completed without override). Physical touch hardware, screen readers, native OS zoom, and live external WhatsApp delivery remain unverified.
- **Cutover status:** Installed live at `https://denta.palsync.net` in the `2026-12-07` cutover above (`38f8f12c` / `78a28b34`, `NORMAL_OPERATION`); `metadata-v2` local loopback HTTP gains remain scoped to `43.0%–61.2%` vs `6b490da7` (no app-wide 50–80% claim); conditional clinic activation genuine blockers (`19`/`21`/`26`) and pending separate Dody read-only review remain open.

## 2026-12-06 — Final bounded metadata optimization accepted and published (not yet installed)

- Published final bounded `metadata-v2` optimization on `release/production-20261017` on top of Batch 1/2/3 (`b9938478`) and Issue #29 correctness baseline (`6b490da7`) (live production remains **unchanged** at `447f00ce`, 70 tables / 82 migrations, maintenance OFF; no further performance expansion):
  - `app/Services/ClinicRoomSchema.php`: batches `information_schema` `TABLES`, `COLUMNS`, and `TABLE_CONSTRAINTS` lookups across `clinics`, `appointments`, and `clinic_rooms` while preserving `resetDataCache()`, exact `SHOW INDEX` checks, and byte-identical `validateCatalog()` / static schema validators.
  - `app/Services/ProviderDirectoryService.php`: `getBookingContext()` reads `ClinicSchedulingSettings::implementedMode()`, checks `isSchemaReady()` once, delegates to private `fetchProvidersForClinic()`, handles `ROOM_SCHEMA_NOT_READY`, and reads `$settings->chairs($clinicId)` directly without changing `listForClinic()`, server authority, or fail-closed schema readiness.
  - `app/Views/appointment/calendar.php`, `doctor_dayboard.php`, `form_fields.php`, `studio_booking_fields.php`: skip redundant pre-call `isEnabled()` queries before `getBookingContext()`, falling back to `isEnabled()` in `catch` only when not already signaled by `DYNAMIC_SCHEDULING`.
  - Added `tests/unit/MetadataV2PreflightAndBookingContextTest.php` (`9` tests / `182` assertions, DB-free captured-catalog tests) to `package.json` canonical `npm test`. Installed migrations, `ClinicRoomDirectoryService`, `ClinicSchedulingSettings`, `PermissionService`, `BaseController`, `Finance`, and pinned `public/assets/css/tailwind.css` (`3a51d2ff`) remain byte-identical.
- **Verification & acceptance:**
  - Codex supervisor accepted the bounded patch (`/home/t3dev/.reception-acceptance-receipts/metadata-v2-20261206/supervisor_acceptance.json`): inspected the six-file app diff, matched all `15` handback SHA-256 hashes, proved `validateCatalog()` and static validators byte-identical, passed `MetadataV2PreflightAndBookingContextTest` (`9`/`182`), `scripts/ci/saas_guardrails.sh`, and `git diff --check`, and verified all nine paired HTTP median gain calculations. Separate AGY reviewers were unavailable (Luong/Huda quota; Dody Google verification), so no separate AGY acceptance is claimed.
  - Writer preserved receipts (`/home/t3dev/.reception-acceptance-receipts/metadata-v2-20261206/final_receipt.json`, attributed to Adam; not claimed independently repeated): canonical serial `npm test` (`339` PHPUnit tests / `3,774` assertions + `5` JS suites), DB-free authority (`70`/`1,163`), MariaDB `p0/phaseb` (`58`/`801`), native MariaDB `11.8.6` metadata parity + prefixed negative DDL (`63` checks), `34` role/locale HTML pages with `0` diffs, `31` future availability slots and `4` JSON stats/chart endpoints byte-equal vs `6b490da7` and `b9938478`, T3 preview EN/AR RTL checks (`0` console errors), and owned service teardown.
  - Actual local loopback HTTP median gains vs `6b490da7` (`43.0%–61.2%` TierB; excludes TLS, Apache/PHP-FPM concurrency, and production load): dashboard `47.9%`, appointment list `43.0%`, calendar `56.8%`, booking form `47.1%`, patient `59.0%`, finance `57.4%`, invoice detail `61.2%` (plus TierA dashboard `54.5%`, appointments `48.1%`). No app-wide 50–80% or production claim.
- **Status & pending gates:** Saved genuine operator credentials (`0600` outside Git) work against live `https://denta.palsync.net`; conditional clinic activation genuine blockers (`19`/`21`/`26`) remain unchanged. Refreshed final release packet/checkpoint export for this exact candidate, deployment cutover, and preservation-checked cleanup remain pending under existing Owner authorization (no new release packet or checkpoint has been generated yet).

## 2026-12-06 — Accepted Batch 1/2/3 intermediate performance baseline published (not yet installed)

- Published accepted Batch 1/2/3 intermediate performance optimization on `release/production-20261017` on top of Issue #29 correctness baseline `6b490da7` (live production remains **unchanged** at `447f00ce`, 70 tables / 82 migrations; exact intermediate commit identity recorded in Git history; serves as the new reference for remaining timing tests):
  - **Batch 1 (unused hydration & lazy SVG):** Removed unused `stats`/`recent_examinations`/`monthly_revenue` controller view queries in `Appointment::index()`, `Dashboard::index()`, and `Finance::index()` (preserving independent stats/chart endpoints), and skipped loading `odontogram.svg` in `app/Views/patient/show.php` when `$odontogram` is empty while preserving exact SVG bytes when populated.
  - **Batch 2/3 (scoped presentation-only permission checker):** Added `app/Libraries/ViewPermissionScope.php`, `BaseController::view()` single-render `try`/`finally` scope lifecycle, `PermissionService::createPresentationChecker()` (reusing existing canonical authority reads with zero cross-render/request/session/API cache), and `app/Views/layouts/partials/view_permissions.php` (`$v4Can`) across view templates, leaving server/API/controller/filter authorization and financial replay logic unchanged.
  - **Tests & canonical suite:** Updated `tests/unit/FinanceSalaryProviderAccountingTest.php`, added `Batch1UnusedHydrationAndMiniSvgTest.php`, `Batch2ViewPermissionMemoizationTest.php`, and `Batch3ViewPermissionScopeParityTest.php` to `package.json` canonical `npm test`, and added non-canonical `tests/unit/Batch3ViewPermissionMariaDbMatrixTest.php` (kept outside the canonical DB-free unit suite).
- **Independent QA acceptance & measured limits:** Canonical serial `npm test` passed (`330` PHPUnit tests / `3,592` assertions + `5` JS suites), authority `5/49` + P0 review `8/47` passed, SQLite matrix `4/157` and native MariaDB matrix `1/296` passed, 30 role/locale HTML pages showed zero normalized diff, 31 future availability slots matched exactly, finance/dashboard stats and clinical SVG parity passed, and all 24 non-ledger final hashes matched unchanged (`/home/t3dev/.reception-acceptance-receipts/qa-perf-batch3-20261206/source_hashes_final.json`). Measured independent HTTP medians vs `6b490da7` (**LOOPBACK synthetic, no FPM/TLS/prod**): finance `55.0%`, invoice detail `51.2%`, patient `47.7%` (~48%), dashboard `41.2%`, appointments `36.4%`. No app-wide 50–80% claim or production capacity claim; writer raw parity script inaccuracies (`parity_report` normalization/availability parsing and writer `54.9%` patient figure) are superseded by independent QA (raw receipts retained).
- **Status & pending gates:** Saved genuine operator credentials (`0600` outside Git) authenticate against live `https://denta.palsync.net` (normal re-auth applies if session expires). More bounded metadata optimization (`metadata-v2` private proposal, no app writes) is under private preparation toward ~50% on dashboard/booking. Final performance acceptance, final release packet/checkpoint refresh, deployment, and cleanup remain pending (under existing Owner authorization; no new approval needed).

## 2026-12-06 — Issue #29 post-commit navigation & replay parity baseline published (not yet installed)

- Published bounded Issue #29 P1/P2/P3 + replay-destination parity correctness baseline on `release/production-20261017` (exact commit identity recorded in Git history; supersedes `d2004111` as deployable candidate; live production remains **unchanged** at `447f00ce`, 70 tables / 82 migrations):
  - Isolated post-commit navigation, lookup, and fallback from the monetary `try` block in `Finance::store()` via shared `redirectAfterFinanceStoreCommit()` across both initial checkout and idempotent replay (`Finance.checkoutAlreadyRecorded`), returning truthful success without `withInput()` on lookup/permission failures (`app/Controllers/Finance.php` SHA-256 `480a099597f83cbc5aa1b5d571337a151c652a386a561255801d6db7d028cd89`).
  - Enforced singular/plural `return_to` destination parity (`patients?`, `appointments?`, `examinations?`, `treatments?`, `finance`) for RBAC/clinic/patient/record checks, rejected arbitrary descendants and foreign/mismatched targets, and preserved safe fallback for `create+edit` without `finance.view`.
  - Updated line-only `docs/SaaS/guardrails/raw-tenant-queries.allowlist`, added `tests/unit/FinanceStorePostCommitNavigationTest.php` (SHA-256 `6005d5be14f677db72a3d8962d84061ff5b7e3693721fb93359cd399dab4c980`, isolated in-memory SQLite3), and added the focused PHP/JS suites to `package.json` canonical `npm test`. Pinned Tailwind CSS and other application/asset files preserved unchanged.
- Verification: serial canonical `npm test` (`316` PHPUnit tests / `3,232` assertions + 5 JS suites), focused `6` tests / `194` assertions, `scripts/ci/saas_guardrails.sh`, and independent MariaDB/HTTP/browser QA (`issue29-postcommit-verify-20261206` and `issue29-replay-followup-20261206`, zero replay deltas; owned services stopped).
- Status & next gates: saved genuine operator login works against live `https://denta.palsync.net` (no credential blocker). This commit serves as the measurable before-baseline for the Owner-requested 50–80% performance improvement (not yet measured; private prep ongoing). Release packet/checkpoint refresh and deployment remain pending until final performance acceptance.

## 2026-12-06 — Workflow candidate published, verified, and checkpointed (not yet installed)

- Published application candidate `d2004111eb5419da5f3513fc6ab4cf56190699a3` (tree `5a0ce7b9f5317b4054db20eec5399db9f8b2e280`) on `release/production-20261017` (not yet installed; live production unchanged at `447f00ce`, 70 tables / 82 migrations; subsequent documentation-only commits advance HEAD without altering application `d2004111`):
  - Doctor-picker edit/search/Escape cancellation preserves doctor, room, and time with zero availability requests; replacement and clear fire change.
  - Contextual booking dialog keeps the patient popup closed on initial focus and provides `>=44px` doctor/clear targets at `768`/`390`.
  - Checkout-to-finance initializes `transaction_type=invoice` with owned clinical charge lines, keeps checkbox selection intact while disabling hidden inputs across payment/refund type switches, and returns to the validated source visit.
- Verification: retains the `447f00ce` canonical baseline (303 PHP tests / 3,001 assertions + 3 JS suites) plus candidate focused checks (20 PHP tests / 67 assertions across `AppointmentCheckoutInvoiceContextTest` 7/37 and `FinanceModelTotalsGuardTest` 13/30, and both focused JS suites) and isolated synthetic T3 Preview EN/AR browser acceptance at `1280x800`, `768x900`, and `390x844` (`issue29-browser-verify-20261206/receipt.json`, 14 final hashes matched), including the reception-to-doctor journey (120.00 ILS invoice, 50+70 payments to zero balance, visit completion, HTML receipt/history/DB trace).
- Packet & recovery checkpoint verified: private handoff `/home/t3dev/.denta-release-d2004111/BOUND_HANDOFF_d2004111.json` (20 private artifact hashes; compatible 70/82 packet passed 84 local assertions) and fresh off-host AEAD checkpoint `denta-checkpoint-20261206T084548Z` passed socket-only MariaDB restore (70 tables, 82 migrations, 10,101 rows, all table counts/schema/145 durable manifest entries matched; plaintext restore teardown complete with proofs retained).
- Remaining blocker: Owner already approved deployment; only a working genuine production operator login (`0600` session cookie before maintenance — earlier HTTPS login attempt rejected supplied credentials; new secure credential card pending Owner) blocks cutover. Physical touch, screen readers, native zoom, and native PDF binary rendering remain unverified.

## 2026-12-03 — Production release 447f00ce and 70/82 schema chain

- Published and installed `447f00ce9eae31732b25496ab74b3d20df607323` (tree `b49c9d99a07fce69e7228fc6178b7c8ca4a8c974`) at `https://denta.palsync.net` on PHP 8.3.37 / MariaDB 11.8.9, maintenance OFF.
- Applied the three Owner-approved migrations in order (provider scheduling, treatment rooms `AddClinicSchedulingRooms`, nullable kiosk audit actor), reaching 70 tables / 82 migrations while preserving existing records; post-DDL old-source rollback is unsafe (fix forward on compatible source).
- Evaluated clinics 19/21/26 remain `legacy` / OFF pending genuine doctor/room/operator readiness and future visit resolution; fresh off-host AEAD checkpoint `denta-checkpoint-20261203T072659Z` verified socket-only restore.

## 2026-11-06 ? PR24 finance and booking workflow release

- Merged/deployed 6505bac3: explicit staff salary entry, clearer expense states, provider-share basis/entry, balances/history navigation and legacy booking-column language. Existing financial writers/settings remain authoritative.
- Fixed provider settlement currency disclosure, late/cancelled settlement-context recovery and provider parent linkage in cash reporting; corrected EN/AR labels and mixed-currency separation.
- Preserved host rewrite overlays, pinned CSS, environment/storage, financial history and optional-feature boundaries. No migrations, dependency rebuild or live transaction test submissions. Obsolete public helpers remain privately quarantined/absent.
- Authenticated HTTP and EN/AR desktop/tablet/mobile entry/dialog postflight passed. This is scoped release evidence; remaining campaign work is in WORK_PROGRAM.

## 2026-11-02 — Post-release workspace and infrastructure housekeeping

- Reconciled the main local checkout with deployed PR #22, preserving unfinished September source in a named stash, verified private archives and Git bundles. Owner assets and all databases remain preserved.
- Closed six superseded PRs after ancestry verification; removed 35 obsolete remote branches, preserved three unique tips as archive tags, and selected the deployed release branch as repository default. Historical main is unchanged.
- Retired obsolete synthetic Hostinger environments after encrypted off-host archive verification; retained production recovery checkpoints, current release tooling and all live customer data/configuration.
- Reconciled active release documentation and exact-line guardrail references. No runtime code, dependencies, schema, production source or feature switches changed in this housekeeping patch.
- Dependency audit distinguishes zero Composer/runtime-npm advisories from three moderate npm build-tool findings and outstanding GitHub alert reconciliation. No blanket security-clearance claim.

## 2026-10-30 — PR #22 production release

- Installed `9e1f8558a85b4a8956cd26c1e36b4e6767fb00d7`, tree `f927a6e8f1fea30333388c4ed924e3f446a31561`, following exact-head APPROVED review #5712796846 and Owner authorization.
- Applied only treatment-storage compatibility and settlement-request identity migrations; preserved original table fingerprints and durable/configuration hashes. Fresh encrypted recovery restore and post-migration journal preservation passed. EN/AR read-only production checks passed; previously disclosed limitations remain in PROJECT_STATE.md.


## 2026-10-28 — Product-wide UX, workflow & theme system campaign (development only)

- Initialized development branch `feature/studio-workflows-themes-20261028` directly from verified deployed release `29dce746c0fc3be436b85a2c1a67fbbb41be3b55` (`release/production-20261017`).
- Bounded groundwork task: aligned active documentation (`PROJECT_STATE.md`, `START_HERE.md`, `CHANGELOG.md`) and compiled candidate cleanup inventories (`local-cleanup-candidates.csv`, `documentation-cleanup-candidates.csv`); zero deletions executed.
- Established P0 delivery boundaries under Master Brief `DentaPlus_StateOfTheArt_UX_Workflow_Theme_System_Codex_Master.md`: genuine platform Super Admin Control Plane entry (`/controlplane/enter`) and persistent responsive impersonation exit (`/controlplane/impersonation/exit`); auth screen fit in `studio_access.php`; production presentation cleanup (remove demo preview label and fix title-separator encoding); safe theme presets (modern/warm optional themes preserving Studio forest/sage default); continuous clinic journey refinements.
- Strict development boundary: development and review only. Zero live deployments, zero production schema migrations, and zero customer data mutations authorized.

## 2026-10-28 — Studio foundation & clinical corrections deployed release

- Deployed and verified commit `29dce746c0fc3be436b85a2c1a67fbbb41be3b55` (tree `188433ad669477aa0c6812acd09fcc3ecd2c67eb`) to production (`https://denta.palsync.net`) on branch `release/production-20261017`. PR #21 merged through authorized exact-SHA fast-forward; `main` remains historical `485a19824d08e35fcd1a2a68923c63ec265867ca`.
- Delivered unified forest/sage Studio shell (`studio-theme.css`, `app_drawer.php`/`app-drawer.js`, contextual action dialogs, money drawers, five-lane appointment dayboard, booking/calendar, settings, and Control Plane layout).
- Delivered four clinical corrections: contract-item preservation, historical-preview mapping/visibility, examination update durability, and explicit empty historical-snapshot/no-recorded-data handling.
- Source-only cutover on PHP 8.3.36 and MariaDB 11.8.9; 67 tables and 77 migration records preserved with zero schema migrations (7 pending migration files stay unapplied), zero Composer/npm dependency changes, zero GitHub Actions, and zero customer data rewrites.
- Independent review `5670330900` recorded with explicit COMMENTED / ACCEPTED disposition.
- Retained committed 293,433-byte Tailwind CSS artifact pinned at SHA256 `3a51d2fffb54ae89fbb4188e3b1ddfc2bce09c7e81148adba78ce750b7fd801a`.
- Active production entitlements: Core contracts and contract signatures remain ON (confirmed live by Owner); dynamic scheduling, WhatsApp, invoice corrections, checkout, contact history, and derivatives remain OFF.

## 2026-10-20 — M0 current release reconciliation (unintegrated candidate)

- Reconciled live and GitHub release `8499042` and tree `bcfa202`; corrected obsolete pre-alpha, main-deployment, and blanket-migration guidance.
- Recorded Stage 0 and settings fixes as deployed; scheduling remained OFF with pending migration excluded.
- Preserved read-only production metadata and prior recovery evidence outside source.

## 2026-10-15 — Pre-pilot schedule impact review workflow

- Merged independently approved PR #2 at `89ccda3e65a4a091ca850db72ff7b0e4c1e56f04`, matching approved HEAD `3bf46f96a653d266870d2aa6a783dcc96f493415` exactly. No deployment or activation.
- Implemented separate schedule-impact workflow; corrected proposal parsing, coherent locked snapshots, strict acknowledgment, compact verified audit storage, retained-visit freshness, and responsive EN/AR confirmation.
- Required reasoned dispositions for affected future visits while preserving appointments and clinical/finance links. Completed/past/clinical-locked visits cannot be excluded from slot advice.
- Addressed duplicate doctor name feedback in booking choices and dayboard columns, escaping patient option names/phone text and binding advisory exclusions to an authorized clinic-owned edit page with short-lived session proof.
- Prepared separate default-OFF doctor scheduling expansion: stable provider IDs, active clinic doctor columns, weekly/break/leave availability, serialized booking and settings writes, preserved historical appointment snapshots, and conservative unresolved-visit blocking. See [scheduling contract](SaaS/DOCTOR_SCHEDULING_CONTRACT.md).

## 2026-10-15 — P0 tenant identity and RBAC corrections

- Derived Control Plane user directory Super Admin label from active, unexpired canonical platform RBAC rather than authentication-group membership (`e43af245e7ab61cb46515f7664b6289def903d23`).
- Made validated active `clinic_users.role_id` the tenant role authority; retained historical global tenant grants and unscoped overrides without allowing tenant escalation.
- Required active, unexpired global platform RBAC, removing authentication-group fallback and runtime auto-promotion.
- Added checked clinic-serialized membership creation, role, status, and removal transactions with actor/context validation, rollback on audit/commit failure, last-manager/designated-admin protection, and isolated connection support.
- Denied tenant global identity/password edits through user-management and legacy aliases; retained Profile/recovery and verified self-password changes in English and Arabic.
- Separated strict public Bearer authority from validated first-party session search, enforcing JSON failures and preserving hosted subdirectories and drawer initialization.
- Normalized permission declarations to framework-supported comma arguments to prevent CI4.6 truncation. See [P0 review](SaaS/P0_IDENTITY_RBAC_REVIEW_2026-10-15.md).

## 2026-09-25 — Isolated test baseline & tooling safety hardening

- Guaranteed harness stack unwinding and `finally` cleanup in `scripts/verify_isolation_and_canary.php` via `VerificationFailureException` propagation, ensuring ownership marker and baseline schema restoration on assertion failures.
- Unified preflight safeguard policy in `scripts/TestDatabasePreflight.php`, enforcing loopback host checks (`127.0.0.1`, `localhost`), approved ports, driver checks, and disjoint business DB verification before connection.
- Standardized canonical migration replayability in `tests/_support/Database/LegacyBaseSchema.php`, encapsulating pre-migration foundation tables with `CREATE TABLE IF NOT EXISTS`.
- Verified fail-closed refusal of non-approved ports, non-MySQLi drivers, remote hosts, and business DB collisions.

## 2026-09-24 — Baseline evidence, program plan & tenant backup containment

- Contained P0 platform database backup exposure in the tenant plane: hard-denied `Settings::createBackup()`, `downloadBackup()`, and `restore()` with 404, preventing full-table database dumping from tenant web routes.
- Removed manual backup generation form, table list, and client-side download/restore scripts from `app/Views/settings/index.php`.
- Established `docs/refactor/DENTA_PLUS_HARDENING_PERFORMANCE_PROGRAM.md` as the single active modernization program plan linked in `docs/START_HERE.md`.

## 2026-09-15 — Subscription timezone contract & Control Plane onboarding

- Established canonical UTC persistence (`ClinicSubscriptionModel::nowUtc`) for all subscription lifecycle timestamps, resolving 3-hour local timezone mismatch.
- Unified `ControlPlaneSubscriptionService` governing subscription start, extend, cancel, date-update, and plan-request approval with mandatory concurrency tokens and explicit NULL sentinels.
- Hardened Control Plane onboarding to operate in global mode without tenant session, enforcing primary administrator designation and atomic defaults persistence.

## 2026-09-14 — Control Plane clinic administrator lifecycle & registry parity

- Implemented authoritative `ClinicAdminLifecycleService` with 5 canonical states (`healthy`, `disabled_user`, `inactive_membership`, `missing_authority`, `unassigned`).
- Enforced single primary clinic administrator per clinic via `designated_admin_user_id` setting with strict airlock preventing Super Admins from being assigned as clinic administrators.
- Added non-destructive reconciliation migration `2026-09-14-200000_EnsureControlPlaneInvoicesTables` and resilient error handling for missing invoice tables in clinic detail views.

## 2026-08-02 — Clinical documentation queues & signed examination notes

- Added tenant-scoped clinical documentation attention queues for completed unsigned examinations ("Ready to sign") and overdue drafts.
- Added one-time provider attestation for completed examination notes with immutable canonical JSON snapshot, SHA-256 fingerprint, and append-only addendum history.
- Added tenant-scoped queue for accepted Treatment procedures awaiting scheduled appointments, linking appointments atomically to procedure lifecycle.

## 2026-08-01 — Appointment checkout completion & explicit clinical linkage

- Completed appointment checkout completion contract: clean visits complete normally; visits with open clinical or financial items require explicit acknowledgement and reasoned audit logging.
- Added indexed `examinations.appointment_id` and fail-closed clinical appointment context service, propagating validated appointment context across Examination and Treatment workflows without duplicate forms.

Older implementation history is preserved in Git history. Current state is summarized in `PROJECT_STATE.md` and active module contracts.
