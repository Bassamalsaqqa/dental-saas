# Changelog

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
