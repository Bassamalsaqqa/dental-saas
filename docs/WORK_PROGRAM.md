# Work Program

## Shared workflow correction — December 12

[PRODUCT.md](../PRODUCT.md) governs shared workflow defaults. Merged `45c34439` at `bc28dca5` and deployed 78 paths with owner authorization. No schema, feature or clinic setting changes. Checkpoint `denta-checkpoint-20261212T150219Z` passed socket-only restore of 73 tables, 84 migrations, 10,252 rows and 122 durable files. Temporary plaintext and test runtimes retired. Native lint, 100 packet checks, both under-gate comparisons, EN/AR routes, 14 served asset hashes and 13 authenticated normal pages passed. Gate revoked and cookies removed. Recovery tree `7377b7b3`.

361 PHP tests / 4,783 assertions, five JS suites, 25 isolated Finance tests / 454 assertions and guardrails passed. Synthetic checks covered six restricted roles, room creation, routine hours and reviewed conflicts. Two 100-row pages, all 1,200 seeded invoices in print and CSV and the 12,200 ILS balance reconciled. The [browser check](../tests/regression/StudioWorkflowBrowser.js) passed 48 cases across eight screens in EN/AR at 390, 768 and 1280 px. Restricted roles were denied prescriptions. A dedicated synthetic prescriber saw the populated registry, opened the Arabic record and reached print and edit actions. Full linguistic review, physical devices and every theme/role pairing remain unverified. No release step remains.

## Current installed release — December 12

Installed production is `bc28dca5571ffec7cd93e687c89ede58586f4a8a` (tree `f7f1884e71e069019e6a505377d4333e1550f2b0`), with 73 tables / 84 migration records and maintenance OFF (`NORMAL_OPERATION`). `linkedScheduleAmendments` and `employeeSalaryPayees` are ON; `manualAppointmentContacts` remains false. PHP is 8.3.37; observed MariaDB is 12.3.4. The dated Finance workspace, account statements, reasoned linked-visit corrections and optional employee salary accounts are live under existing permissions. Original signed records, treating-clinician attribution and financial receipts remain unchanged; historical salary names are never linked automatically.

## Issue 29 follow-up — December 12

[Review 7644937755](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7644937755). Patient and clinical pages require Finance access for financial history. Supplier balances use posted obligations, and inventory-only readers avoid financial lookups. Appointment search matches full names across both lists. Staff availability links follow doctor eligibility. Large patient ledgers defer detail until Finance opens, then show 50 rows at a time with full search and sort.

Verified 361 PHP tests / 4,783 assertions, five JS suites, 25 isolated Finance tests / 445 assertions and guardrails. Six synthetic roles covered access checks, including HTTP 200 for clinical readers without invoice data. All eight bilingual daily/all search cases passed. Browser checks included examination and treatment saves, availability, supplier payment preview and patient ledger navigation across English and Arabic desktop, tablet and mobile layouts. Supplier totals matched cancelled, discounted, taxed and scaled bills at 0, 80, 110 and 3,000 ILS respectively.

Warm loopback medians in ms against 4bb26822, 30 alternating pairs per path. The 300-bill supplier detail improved from 318.5 to 82.9 (928 to 28 SQL calls). A 1,206-row patient overview improved from 267.6 to 90.4 (4.53 MB to 334 KB) and patient-only access from 192.8 to 51.7. Opening Finance explicitly took 250.6 versus 266.2 and still transferred 3.22 MB. Patient queries rose from 94 to 105 for the Finance reader. These measurements precede the standalone partial count fix and do not establish production latency. Private QA evidence is in ~/.denta-dec12-perf-qa-cy6y0y24.

Merged `d266089e` at `a63d33c1` and deployed 38 files after 100 release checks and native PHP lint. Checkpoint `denta-checkpoint-20261212T100216Z` restored 10,244 rows and 105 durable files in isolation. The database and file streams were sequential. Comparisons under maintenance verified all rows, definitions, history and settings twice. Six pages passed in both languages. After reopening, 13 authenticated pages, four JavaScript hashes, CSS, API denial and containment passed. The gate was revoked and temporary cookies removed. The stopped QA copy was compared with its archive before retirement. Preserve the prior recovery source and current vault. Receipt at `~/.denta-release-a63d33c1/release-receipt.json`.

No rollout work remains for this review. If large ledger latency warrants another pass, measure the explicit Finance tab first. Physical devices, screen readers and real payment submissions in production were outside verification.

## December 12 release — measured against `f6ace786`

Merged `52f75fe5` into the GitHub default release branch at `a247a023`. Production reopened on that exact source at 05:02:21 UTC with the original front controller and unchanged configuration. The 92-path release included 24 verified removals. There was no DDL. Huda reviewed the source changes independently. Hostinger PHP 8.3 lint passed for 54 installed PHP files and six controls.

Checkpoint `denta-checkpoint-20261212T045917Z` passed an isolated restore of 73 tables, 84 migrations, 10,236 rows and 97 durable files. Database and file streams were sequential. Fresh comparisons under maintenance verified all 10,236 rows, table definitions, history and settings after application and after authenticated checks. Six routes passed in both languages. After reopening, 13 authenticated Arabic pages returned HTTP 200, four JS assets matched their source, the unauthenticated appointments API returned JSON 401, and three quarantined paths returned 404. The gate was revoked and disposable session files were retired.

The installed release and all vaults remain available. Retired 436,156 KiB of redundant Hostinger checkouts and bundles for four superseded stages after checking ancestry, references and off-host copies. Verified the local QA archive against 7,099 files before retiring the working copies. The interrupted QA runtime was already stopped. The private release receipt is at `~/.denta-release-a247a023/release-receipt.json`.

- Staff onboarding now explains doctor eligibility and links the selected clinician to availability. The existing role and provider profile rules decide bookability. Pauses and clinic scheduling mode still apply. Appointment search uses the returned patient fields. Calendar counts and report groups share the effective schedule. Eligible linked visits expose the correction action.
- The patient workspace directs a single outstanding invoice to payment and multiple invoices to the account statement. Other receipts remain separate. Choosing a supplier displays the linked name and clearing it restores manual entry. Provider splits use one cacheable script. Financial cutoff dates remain distinct.
- Provider lists authorize each type once per request. Odontogram summaries reuse the loaded rows. Six create/edit pairs share their page logic. Retired 24 unused views after checking references and kept active legacy routes. The coverage inventory records removals and pending surfaces without claiming visual acceptance.

### Measured response times

Local PHP 8.4 with warm OPcache and MariaDB 11.8 on loopback. Each row compares 30 alternating baseline and candidate pairs with the same synthetic records. The POST test separately scaled the directory to 100 suppliers and one clinical provider, returning 25 rows per page. Counts include harness checks. Each time cell gives median / p95 in ms.

| Workflow | First baseline | First candidate | SQL calls before → after | Repeat baseline | Repeat candidate |
| --- | ---: | ---: | ---: | ---: | ---: |
| Appointment desk | 48.3 / 68.6 | 44.5 / 65.0 | 47 → 41 | 28.7 / 33.2 | 30.3 / 35.9 |
| Calendar | 54.8 / 78.6 | 51.2 / 74.0 | 58 → 51 | 34.9 / 41.8 | 33.2 / 39.8 |
| Calendar events | 34.7 / 50.1 | 31.5 / 48.1 | 29 → 29 | 21.7 / 29.0 | 23.1 / 28.5 |
| Appointment edit | 47.2 / 62.4 | 42.1 / 64.1 | 53 → 50 | 29.6 / 36.8 | 30.9 / 39.2 |
| Patient | 89.6 / 120.8 | 86.7 / 117.8 | 103 → 94 | 55.7 / 67.0 | 59.9 / 72.3 |
| Finance | 42.7 / 61.1 | 43.6 / 61.4 | 39 → 39 | 26.8 / 44.3 | 29.4 / 42.2 |
| Finance stats | 63.2 / 82.7 | 59.6 / 84.2 | 36 → 36 | 39.6 / 68.0 | 40.3 / 54.2 |
| Patient statement | 66.1 / 93.4 | 63.2 / 103.4 | 55 → 55 | 44.8 / 60.0 | 45.1 / 63.0 |
| Reports | 62.6 / 100.2 | 61.1 / 88.4 | 63 → 59 | 37.9 / 51.0 | 40.0 / 55.7 |
| Provider directory | 44.4 / 66.8 | 33.3 / 49.3 | 40 → 25 | 25.8 / 37.5 | 22.0 / 28.6 |
| Provider stats | 29.6 / 42.4 | 30.2 / 39.3 | 30 → 27 | 19.8 / 29.1 | 19.6 / 30.4 |
| Report chart | 46.1 / 60.2 | 47.7 / 61.9 | 47 → 46 | 29.5 / 39.1 | 30.8 / 39.4 |
| Report detail | 43.4 / 55.2 | 47.4 / 55.5 | 47 → 46 | 29.3 / 46.3 | 32.8 / 43.4 |
| Directory data POST | 656.1 / 854.6 | 38.8 / 53.3 | 930 → 24 | — | — |
| Clinic hours | 40.0 / 43.2 | 29.1 / 30.4 | 81 → 43 | — | — |
| Clinic profile | 30.9 / 34.8 | 22.0 / 23.7 | 59 → 28 | — | — |

Only the scaled directory crossed 80% median reduction (94.1%). Patient HTML fell by 22,735 bytes before loading the separate script. Small changes were near the roughly 3.5 ms baseline variation. Report detail medians and statement p95 increased in both runs. The repeat on a fresh copy also showed a slower patient median despite less HTML and fewer queries. The runs show considerable variation. Settings and the scaled POST were measured separately once. These samples cannot establish production capacity.

### Verification and remaining scope

- Canonical `npm test` passed 358 PHP tests / 4,734 assertions and five JS suites. Isolated settings, odontogram and salary HTTP suites plus tenant backup containment passed 49 distinct tests / 674 assertions. The two backup advisory tests now follow the backup tab link and check both surfaces for forbidden actions in English and Arabic. Changed PHP and JS syntax checks, SaaS guardrails and diff checks passed.
- The historical frontend rebuild guard against `29dce746` reports 89 source differences. They include changes to Providers and Odontogram from this work. No views remain unregistered. Keep the historical pins intact.
- Settings loads subscription, kiosk, availability and channel data only for the selected tab. All 20 paired settings links returned HTTP 200. After port, token and asset timestamp normalization, 19 matched and hours showed the planned doctor controls.
- Browser checks covered English and Arabic desktop, tablet and mobile before the final search and count changes. Both split drawers calculated correctly. Directory filters, payment targets, booking forms, inventory and selected doctor settings were inspected. Final paired HTTP checks covered the updated sources. The fixture lacked dashboard, clinical creation, staff profile and view-only coverage. A separate PHP rendering probe with stubbed nested views compared controller-facing form controls and scripts for all six pairs and linked correction mode, allowing explicit non-submit button types. The availability partial disabled view-only controls and omitted submission. The first QA runtime exited unexpectedly and its processes were verified absent. A fresh isolated run completed, stopped cleanly and archived its synthetic database with file verification.
- Private settings and repeat evidence lives in `/home/t3dev/.denta-dec12-perf-settings-CcXYh95D`. Initial evidence lives in `~/.denta-dec12-perf-root-0kdHQG9Y` and `~/.denta-dec12-perf-0p5rr925/QA_HANDOFF.md`. The subsequent Issue 29 follow-up above expanded role and clinical coverage. Larger-ledger statement and report detail samples showed little change.

## December 10 campaign completed

- Appointment creation accepts retrospective dates through existing workflows. Authorized ordinary edits allow past, ongoing and future corrections. Linked/arrived visits use reasoned amendments under existing appointment-edit authority; completed visits retain completed status and do not reserve future working capacity. Signed records, original treating clinician and financial receipts remain unchanged.
- Finance presents received, paid, recorded funds, patients owe and clinic owes using canonical dated evidence. Reports and statements share the corrected projections, complete totals independent of pagination, honest currency/history uncertainty and current settlement paths. Recording a bill does not silently pay it; receipt replay and uncertain-write recovery remain protected.
- Searchable dated patient, supplier, provider and salary statements reuse existing payment services with print/CSV. Optional explicit employees and salary links are enabled; old free-text payees remain unlinked. Inventory receipt-to-bill reuse prevents duplicate bills without turning stock receipt into a payment.
- The exact two additive migrations completed once: 73 tables / 84 history records. The native parent compatibility and metadata JOIN performance blockers were resolved without changing customer parent columns or weakening validation. Both global flags passed separate activation checks; manual appointment contacts remain OFF. No further performance campaign, speculative accounting features or broad redesign is open.

## December 10 verification and operating limits

Root independently reviewed the source diff, metadata fixtures, 127 sealed preparation artifacts, packet checksums, physical recovery, exact ENV variants and single-pin guards. Root passed 5 tests / 646 assertions; Huda preserved 353 canonical PHP tests / 4,688 assertions, five JS suites, 28 isolated SQL tests / 440 assertions and 100 private release-generator checks. Earlier independent financial raw-record reconciliation, actual synthetic saves, concurrency/commit-fault tests and EN/AR desktop/mobile journeys remain preserved evidence.

The final fresh maintenance baseline and normal-mode audit preserved all 10,207 current rows, all 73 table definitions/all 84 history records, settings and protected files. Only the two approved ENV feature lines changed (0600). Affected authenticated EN/AR page medians were roughly 0.23–0.26 seconds rather than 1.22–2.19 seconds; bounded network-inclusive checks are not capacity or app-wide 50–80% claims. Historical 43.0–61.2% gains remain local loopback measurements only.

Normal EN desktop/AR mobile full-navigation employee-directory and optional salary-picker checks passed; no production forms were submitted. The operator has only clinic 19 access and no eligible linked visit, so live linked-reason GET/save could not be exercised; accepted synthetic write/clinical/financial evidence covers it without fabricating production records or widening access. Physical devices, screen readers and live third-party delivery remain outside coverage. Global PROCESS privilege was unavailable; bounded visible DB/process checks do not prove global worker absence. SQL/files backup streams are sequential, not atomic.

## Current recovery and evidence

Use installed `bc28dca5` / `f7f1884e`, actual 73/84 schema/history and the matching current ENV guard for future exact-source packets. Both staged migrations are already applied. Old 70/82 helpers and pre-expansion source rollback must not be used. Preserve evidence tables and compatible readers; fix forward without rewriting clinical/financial history.

December 10 private evidence: `/home/t3dev/.denta-release-f3849e74-phase73_84/` (root GO, review inventory, preparation/source and activation receipts); `/home/t3dev/recovery-backup-dental-f3849e74/` (candidate-bound encrypted checkpoint); separate `/home/t3dev/recovery-keys-dental-f3849e74/`; `/home/t3dev/.denta-restore-verify-f3849e74-phase73_84/` (actual 73/84/10,207 rows/125 durable files restore and plaintext teardown). Original DDL preservation and stopped-attempt receipts remain in `/home/t3dev/.denta-release-97b1cb6f/ddl-execution/`. Never commit credentials, records, dumps, cookies or recovery keys.

## December 10 housekeeping and remaining work

Root archived, verified and retired only the stopped `.denta-metadata-fix-_b8ejqyr/{data,runtime}` synthetic directories: 162,639,872 allocated bytes, zero process references; donor and all test proofs preserved. Receipt `/home/t3dev/.denta-cleanup-metadata-20261210/receipt.json`. Earlier December 10 retirements preserved their archives/receipts: root Finance synthetic 185,241,600 bytes, staged rehearsal 325,189,632 bytes and remote duplicate 6e clone/bundle 111,550,464 bytes. December 7/8 totals below are historical, not repeated cleanup.

Final documentation reconciliation and source-hash, guardrail, UTF-8 and link checks accompany the documentation/test-only closure push. The focused Finance access test and both owned synthetic retries were stopped, archive-verified and retired; donor and private proofs remain preserved at `/home/t3dev/.denta-finance-policy-uwa_61nt/`. Current release/vault/ENV preimages, all nonempty checkpoints/keys, unique proofs and Owner assets remain retained. No GitHub branch/tag deletion or issue closure is needed; historical main is preserved.

Clinics 19/21/26 advanced scheduling still has genuine doctor/room/membership/future-visit blockers listed below. These are separate from the enabled global amendment/employee features. Do not invent readiness or historical identity mappings. No additional Owner product decision is pending for this completed release. Latest Issue #29 review `7597771226` is satisfied by actual source/HTTP/recovery checks. Review `7589192596` is resolved by an explicit overview access policy and two focused synthetic regressions (24 SQL HTTP tests / 433 assertions passed); the selected policy keeps the five Finance overview figures under `finance:view` while detailed Reports and settlement/export guards remain separate.

## Earlier installed scope and preserved verification

- **Issue #29 three review findings addressed & released (`95f76e54`; GitHub comments `7485222922` / `7485228965`):**
  - **P2 — Truthful confirmed commit fallback:** `AppointmentSchedulingService::readTenantAppointment()` verifies the tenant-scoped row before `transCommit()`; once committed (`$committed = true`), a post-commit read failure logs `APPOINTMENT_POST_COMMIT_READ_FAILED` (exception class only) and returns `$verifiedAppointment` instead of rolling back or returning `EXECUTION_ERROR`. `Appointment::store()`/`update()` return HTTP `500` on AJAX `EXECUTION_ERROR`, and `studio-create-dialog.js` preserves the unconfirmed/uncertain-lock path.
  - **P3 — Procedure-linked future advice (without edit exclusion):** `Appointment::availableTimeSlots()`, `AppointmentSchedulingService::getAvailableSlots()`, `app/Views/appointment/create.php` (`old()` hidden field), `studio_booking_fields.php`, `studio-booking.js`, and `contextual-workspace.js` enforce strictly **upcoming-only** slot advice (`$upcomingOnly = $isEditAdvice || ($intent === 'upcoming')`) without edit exclusion (`$validExcludeId = null` unless `$isEditAdvice`), reject invalid positive integers (`INVALID_PROCEDURE`), and display `DoctorSchedulingOutcome.procedureRequiresUpcoming`.
  - **P3 — Uncertain modal actual submitted date:** `studio_create_dialog.php` (`data-reconcile-base`) and `studio-create-dialog.js` (`syncReconcileDate()`) sync `[data-create-reconcile]` to the submitted valid ISO `appointment_date` **before** `fetch` (restoring the default link on modal reset) while keeping the uncertain-write lock active on unconfirmed/HTTP `500`/`EXECUTION_ERROR` responses.
- **Retained prior accepted milestones installed at `95f76e54`:**
  - `38f8f12c` (`78a28b34`): retrospective ordinary new appointment creation (`id === null`) & creation slot advice vs strictly upcoming-only rescheduling (`id !== null`) and procedure linking (`PROCEDURE_REQUIRES_UPCOMING`), truthful wall-clock timestamps/logs with zero stale confirmations, Patient "Next Appointment" upcoming filter, fail-closed unknown booking mode, and exception-class-only diagnostic logs.
  - `447f00ce` + `d2004111` + `6b490da7` + `b9938478` + `4c147808`: provider scheduling, treatment rooms (`AddClinicSchedulingRooms`), nullable kiosk actor, doctor-picker/contextual targets, checkout-to-finance invoice context & `redirectAfterFinanceStoreCommit()`, scoped `$v4Can` (`ViewPermissionScope`), batched `ClinicRoomSchema::preflight()`, deduplicated `ProviderDirectoryService::getBookingContext()`, and pinned `public/assets/css/tailwind.css` (`3a51d2ff`).
- **Verification attribution & boundaries:**
  - **Codex independent source acceptance & packet tests** (`/home/t3dev/.denta-issue29-proof-20261208/supervisor_acceptance.json`, `/home/t3dev/.denta-release-95f76e54/HANDBACK_95f76e54.md`): matched all `13` frozen source/test SHA-256 hashes (`/home/t3dev/.denta-issue29-proof-20261208/source_hashes.json`), independently reviewed commit boundary/guards/reconciliation, reran canonical DB-free `npm test` (**`344` PHPUnit tests / `3,982` assertions** across `26` files + **`5` JS suites**), `scripts/ci/saas_guardrails.sh`, and `git diff --check`, and passed **`91` adapted release-packet generator regression assertions** (`test_release_generator_and_packet.php` in `/home/t3dev/.denta-release-next-95f76e54/`). Prior `38f8f12c` Codex checks (`37` hashes, `49` standalone checks, `26`/`901` privacy/context assertions) remain preserved.
  - **Adam preserved runtime & browser proof attribution** (`/home/t3dev/.denta-issue29-proof-20261208/handback_receipt.json`; not independently repeated by Codex): isolated MariaDB (`127.0.0.1:3307`) via `scripts/safe_test_runner.php` including DB-backed `tests/unit/Issue29PostCommitAndSlotAdviceTest.php` (**`3` tests / `98` assertions**; kept outside canonical DB-free `npm test`), `PR3IndependentTemporalTest` (`12`/`167`), `PR2SlotAdviceReviewTest` (`8`/`87`), `PhaseBClinicalAtomicityTest` (`3`/`14`), `PhaseBUpdatePreservationTest` (`8`/`119`), `TreatmentProcedureIntegrationServiceTest` (`7`/`36`), `ClinicOnlyBookingTest` (`8`/`101`), `ClinicWorkflowStandalone.php` (`49` checks), and **four EN/AR desktop/mobile preview viewports** (`EN 1280x800`, `AR/RTL 390x844`, `AR/RTL 1280x800`, `EN 390x844`, `0` overflow).
  - **Luong preserved receipts (`38f8f12c` baseline; not independently repeated by Codex):** `/home/t3dev/.reception-acceptance-receipts/past-appointment-followup-20261207/final_handback_receipt.json` (`3`-mode HTTP matrix, four EN/AR viewports, retrospective `120.00` ILS appointment `#247` clinical-to-payment journey).
  - **Review status & unverified surfaces:** Separate **Dody read-only review failed due to quota** (no claim it passed). Physical touch hardware, screen readers, native OS zoom, live external WhatsApp delivery, native print/PDF binary rendering, and live activity-log page rendering remain unverified.
  - **Performance scope:** Retained `metadata-v2` local loopback HTTP median gains vs `6b490da7` are **`43.0%–61.2%` TierB** (`47.9%` dashboard, `43.0%` appointments, `56.8%` calendar, `47.1%` booking form, `59.0%` patient, `57.4%` finance, `61.2%` invoice detail; TierA dashboard `54.5%`, appointments `48.1%`) on local PHP `8.4.28` CLI server + MariaDB `11.8.6` — **not** a `50–80%` or production capacity claim (no performance reopening).

## Installed scheduling — Guarded activation blockers

| Clinic | Eligible doctors | Rooms | Future visits | Outcome |
| --- | ---: | ---: | ---: | --- |
|19|0|0|0|Legacy; genuine EN/AR preview rejected missing doctors.|
|21|0|0|0|Legacy; no doctors and operator lacks membership.|
|26|3|0|2|Legacy; operator lacks membership; both future visits lack doctor/room IDs.|

No rooms, activation proofs/audits, fake staff, self-granted memberships or guessed visit mappings were created. Remaining activation requires an authorized clinic operator and real readiness/visit resolution through existing workflows.

## Recovery and post-deploy housekeeping

- Verified off-host AEAD checkpoints `denta-checkpoint-20261208T052414Z` (`95f76e54`), `denta-checkpoint-20261207T143306Z` (`38f8f12c`), and `denta-checkpoint-20261203T072659Z` (`447f00ce`) remain private with separated `0600` keys (`recovery-keys-dental-*`) and restore proofs (`.denta-restore-verify-*`).
- **December 7 full cleanup (completed, not repeated):** `556,027,904` allocated bytes freed on Hostinger (`.denta-offhost-preservation-20261207/`) and `2,659,291,136` allocated bytes freed locally (`.denta-local-synthetic-preservation-20261207/`, keeping one canonical fixture `past-appointment-followup-20261207/data` and stopped dev harness `.trial-harness-issue29-ee3b5ff36090`).
- **December 8 incremental post-cutover cleanup (completed):**
  - **Hostinger (`110,907,392` allocated bytes / `97,488,216` apparent bytes freed):** Verified no `alternates`, clean state, and ancestry into live `95f76e54`; archived all `91` unique files from `/home/u556956644/.denta-stage-candidate-38f8f12c` (`vault/`, `preimages/`, `recovery_f46e5947.bundle`, receipts, helpers, preimage) off-host to `/home/t3dev/.denta-offhost-preservation-20261208/hostinger_stage_38f8f12c_vault_receipts_helpers_20261208.tar.gz` (`28,778,455` B, `0600`, `sha256=499ede34...`) with 1-to-1 extraction & SHA-256 verification, then pruned **only** `candidate_repo` (`82,595,840` alloc / `69,182,868` apparent) and `denta_38f8f12c.bundle` (`28,311,552` alloc / `28,305,348` apparent), retaining `.denta-stage-candidate-38f8f12c/vault/`, receipts, helpers, `refs/recovery/38f8f12c`, `refs/recovery/95f76e54`, and the full `.denta-stage-candidate-95f76e54` stage.
  - **Local (`425,984` allocated bytes / `221,294` apparent bytes freed):** Retired `52` Dec 8 `/tmp/denta_*` unit-test temporary dirs while preserving `.denta-issue29-proof-20261208/`, `.denta-operator-session-20261208T0530Z/`, `.denta-release-95f76e54/`, `.denta-release-next-95f76e54/`, `.denta-restore-verify-95f76e54/`, checkpoints, keys, saved `0600` credentials, Owner UI assets, and unrelated active tasks. Receipt (`0600`): `/home/t3dev/.denta-offhost-preservation-20261208/incremental_cleanup_receipt_20261208.json`.
- Preserve historical `main` (`485a1982`) and four archive tags. Final GitHub read-only check: `2` branches (`main`, `release/production-20261017`), `0` open PRs.

## Private evidence map

Operator receipts are `0600` outside Git; never commit credentials/dumps/customer records. Main locations: `.denta-issue29-proof-20261208/` (`supervisor_acceptance.json`, `handback_receipt.json`, `source_hashes.json`); `.denta-release-95f76e54/` (`CUTOVER_HANDBACK_95f76e54.md`, `BOUND_HANDOFF_95f76e54.json`, `HANDBACK_95f76e54.md`); `.denta-restore-verify-95f76e54/`; `.denta-operator-session-20261208T0530Z/`; `.denta-release-next-95f76e54/`; `.denta-offhost-preservation-20261208/incremental_cleanup_receipt_20261208.json`; `.denta-release-38f8f12c/CUTOVER_HANDBACK_38f8f12c.md`; `.denta-restore-verify-38f8f12c/`; `.denta-operator-session-20261207T1439Z/`; `.denta-release-447f00ce/source-execution/source-cutover-handback.json`; `.reception-acceptance-receipts/past-appointment-followup-20261207/`; `.denta-local-synthetic-preservation-20261207/`; `.denta-offhost-preservation-20261207/`.
