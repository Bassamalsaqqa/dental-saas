# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) contains the full acceptance brief and the earlier task appendix. [Installed state](PROJECT_STATE.md) and the [runbook](OPERATIONS_RUNBOOK.md) govern releases. See the [dated evidence](https://github.com/Bassamalsaqqa/dental-saas/blob/34745821fb3e9e921345bc422f6cad1038067879/docs/WORK_PROGRAM.md) for reproductions, test commands, measurements, historical decisions and handoffs.

## Release status

[December 19 release](PROJECT_STATE.md) is live at `5b69670e`, tree `eaee996c0dcaf988a871ff9d7c89f7bfae720872`. GitHub has one branch, `main`, and five retained tags. Issue 29 closed after integration and verification. No open GitHub issues or pull requests at handoff. The release and the full product acceptance criteria have different scopes.

- **Release evidence.** The fresh encrypted checkpoint restored privately. The source update preserved all 10,334 rows, 74 tables and 87 migration records. Seventeen signed-in pages passed in both languages under maintenance and again after reopening. Ten served assets matched across 30 URLs. The live tree and recovery tree were checked independently of the page tests. No new features were activated.
- **Scope.** The installed tree contains 2,439 tracked paths across app (846), system (655), tests (494), docs (196), public (167), scripts (46) and other locations (35). Compared with `0935a8ce`, 16 paths were added and 92 modified, with 3,886 insertions and 701 deletions. Of these, 2,284 insertions were tests. Application and public files grew by 880 lines net. New files were three isolated staff services, one clinic argument parser and twelve test or fixture files. This census cannot establish behavioral coverage.
- **Verification boundary.** Independent source review accepted the release corrections. Isolated `--workspace`, `--routes` and `--workflows` passed again at `ef936f02`. The follow-up changed CLI handling, tests and documentation only. Independent review matched all 13 paths and the release and recovery trees. The additional booking and payment checks below ran on private synthetic data using the installed application source. Keep live staff messaging off pending identity, consent and delivery evidence.

- **Clinic isolation.** Direct settings reads now check the active clinic before using cached settings. Fresh models avoid carrying global scope into tenant reads. The direct-read regression failed before the fix. The clinic context probe and 72 synthetic booking and document renders passed. Authenticated switching remains open.
- **Reception and clinical workflows.** Bilingual browser fixtures cover Today, registration during booking, stock selection, long history navigation and chart display. Independent clinical mapping, physical device and representative operator acceptance remain open.
- **Finance.** Both CSV purposes require explicit report and export grants at each admission. The isolated CSV run passed 3 tests and 3,781 assertions. The [presenter check](../tests/regression/StudioFinancePresenterBoundaryStandalone.php) compares the original 72 protected methods at the transaction-only endpoint, then pins the successor and verifies the two exact CSV edits against the working file. This establishes source identity. Focused input, currency, navigation, treasury and Arabic checks passed 38 tests and 562 assertions with the missing storage dependency restored in the SQLite fixture. The isolated runner with `--finance-boundary` passed 12 tests and 499 assertions covering dated accounting, settlement evidence, clinical selection, charge edits, stock movements and supplier balances. This is targeted coverage of the successor, not proof of equivalence for every historical method.
- **Messaging.** [WhatsApp status and pilot checklist](WHATSAPP_CURRENT_STATE.md) cover patient withdrawals, rolling limits, offline staff commands and three staged definitions. Neither staff storage nor provider-call history is certified on production. Keep live activation gated.
- **Verification.** Run `python3 -B scripts/verify_milestone.py --details` to reconcile the 136 tasks, 27 findings, 40 journeys and 12 controls. Use `--files` for the Git index. Counts establish coverage of the register only.

## Local verification of the release

- **Registration.** The isolated runner with `--registration` passed nine tests and 92 assertions. An exact phone match to an active patient in the same clinic prompts Studio users with patient-view access to check before creating a separate record. A changed number invalidates the confirmation. Ten sandboxed Chromium runs in English and Arabic from 320 to 1366 px verified keyboard confirmation and removal of obsolete links without dropping other errors. This is advisory and preserves shared numbers and legacy clients. When booking permission is lost, the user reaches the saved profile or a fresh authorized registration form. Missing-room rejection preserves the original patient, booking fields and zero appointments. Scheduling and booking validation checks passed 19 tests and 370 assertions in memory. Sequential recovery and competing bookings are covered below. Normalized phone matching remains open.
- **API and database.** The [isolated runner](../tests/regression/administrator/run.py) with `--api` passed 44 tests and 180 assertions on MariaDB 11.8.6 covering session bootstrap, patient pagination, tenant switching and stateless denial. One earlier startup timed out before testing. The supervisor retired both copies.
- **Performance.** On the local PHP server, 30 warm requests per route and size passed the [collector](../tests/regression/perf-http/collect.py) response checks and before/after fixture comparison. Wall time median / p95 in ms for 100 then 10,000 directory entries (24 then 305 appointments) was 61/66 then 68/76 for patient overview, 60/63 then 75/88 for timeline, 25/26 then 25/28 for the provider shell and 27/28 then 75/107 for directory data. These 240 samples preceded supplier projection changes. After selecting only the supplier fields used by the directory, 30 further warm requests per size measured 22/25 and 68/82 ms. Both sizes retained 20 queries, matching response sizes and checked ordering. These separate local runs cannot establish a production speedup.
- **Keyboard.** The shared picker highlights the first or last option when opened by arrow key. Synthetic EN/AR tests covered Enter and Escape. On 100 choices, measured median time for 200 arrow presses fell from 22.3 to 6.2 ms in English and 14.3 to 6.9 ms in Arabic. Reception, search and WhatsApp settings browser fixtures passed.
- **Cleanup.** Verified all obsolete remote branch tips in main, retained local refs and the recovery bundle, and removed the three approved remote refs. Retired the seven approved disposable interruption rehearsal artifacts. The private directory shrank from 207,168,707 to 503,596 apparent bytes. Recovery tool and manifest checksums passed. Five tags remain.

### December 19 checks

- **Signed-in application.** The isolated runner with `--workspace` checked 41 destinations in each language on MariaDB 11.8.6, including clinic hours, WhatsApp, recent missed visits and creation forms for staff, roles, inventory, billing and visits. The fixture adds activity-log view permission when missing. Without that grant the operator was redirected. Foreign patients, suppliers, users and roles are synthetic. It requires the matching heading, language and direction, no SQL error or foreign fixture marker, fresh staff selection evidence and unchanged fixture snapshots. The earlier browser walkthrough covered 19 destinations at 360, 768 and 1280 px. Booking cancellation and two-level registration/search dismissal restored focus. No physical device or full save coverage follows from opening pages.
- **Routes and staff.** The isolated `--routes` probe matched synthetic paths for 281 GET, 15 HEAD, 269 POST, one PATCH, four PUT and 20 DELETE registrations. Removing the duplicate GET profile left the ordered method, pattern, name, handler and filter digest unchanged (`085c0d518a308394079c09f33fa26503a8a597f16f49ea4ed24df2d89eb42b0f`). Reflection checked public controller actions and required argument counts. No handler or filter execution is implied by that probe. Both signed-in profile renders passed. Staff directory pagination and eligibility passed 35 assertions in MariaDB. Synthetic staff forms and role boundaries passed 14 tests with 123 assertions.
- **Visit recovery.** The dashboard count now links to the corresponding 30 clinic days of cancelled and missed visits. Staff with booking rights can choose a new slot for the same patient. A successful simulated booking preserves the all-visits filter and page. Nine focused suites passed 96 tests and 1,181 assertions including visit transitions, resource conflicts, checkout, permissions and presentation. The `--workflows` run passed 42 tests and 516 assertions including web/API post-commit failure, slot advice, handoff, procedure history and correction restrictions, documentation and accepted care queues, stock movement and report snapshot consistency. A routed intake retained one patient after a 422 occupied-slot refusal. The corrected booking at 10:30 preserved the original visit and created one visit for the new patient.
- **Concurrent booking.** The [two-process test](../tests/unit/PhaseBConcurrencyTest.php) passed 25 assertions with `--booking-race` against the installed application source on isolated MariaDB 11.8.6. The old fixture omitted a room, so both requests returned `ROOM_REQUIRED`. With an active room, an independent connection confirmed both workers waiting on the same clinic lock. Exactly one booking persisted with the requested patient, provider, room, date, time and duration. The other request returned `SLOT_UNAVAILABLE`. The runner stopped its services and retired temporary storage. Duplicate-request replay and simultaneous rescheduling remain outside this check.
- **Intake through payment.** The [routed workflow](../tests/unit/FinanceSalaryWorkflowHttpTest.php) in `--finance-boundary` registered a new synthetic patient alongside an existing one. The new patient’s booking, treatment, procedure, stock cost, charge and invoice stayed linked. Two units were used, leaving three. A dated 100 ILS cash receipt cleared the invoice and a 20 ILS cash payout cleared the doctor’s share. Repeating each submission returned the same settlement result and the original receipt ID. The fixture verified one receipt per operation. Partial payments, refunds and other currencies were outside this specific journey.
- **Dashboard.** Thirty warm local HTTP samples per case before and after the restricted patient read change gave median/p95 times of 56.27/76.37 → 57.80/71.36 ms with view permission and 52.07/67.33 → 45.31/58.86 ms without. Response sizes stayed 59,445 and 34,590 bytes respectively. Allowed requests held at 61 queries. Restricted requests went from 61 to 62 but no longer fetch recent patients. The primary gain is data minimization.
- **Language and runtime.** All 5,905 keys in 24 groups passed the locale check after removing six auth exceptions. The framework upload checks, 48 proxy assertions, 11 fake transport assertions, offline Composer validation and npm lock listing passed. No dependency change or current advisory assessment. The historical transport harness now models quota admission on each POST. A startup race exposed an absent PID file after the listener bound. The isolated runner now waits within the original deadline and retains the owner and PID checks. All 22 collector tests passed.
- **Staff.** The signed-in application confirmed the selected clinic and refused a different clinic in both languages. Synthetic commands and a private MariaDB test covered read aliases, permission loss, revocation and rollback on lease expiry. The queue checks below exercised the notification ledger. Enrollment, authoritative sender ownership, patient overlap checks on live records and staff delivery remain outside the release.

- **Clinical records.** The signed-in `--history` cases passed 4 tests and 162 assertions. Before the fix, an unrelated edit erased earlier text when a hidden answer was omitted. Omitted answers and unchanged details now preserve the locked narrative. Explicit changes still regenerate the summary. The locked record rejects reassignment when it contains health history. An intervening tab cannot consume another note’s three-minute, single-use validation retry. Recovery preserves the validated return destination and rechecks active clinic selection and patient-view permission for an alternate patient on an unlinked note without health history. Earlier patient summaries have distinct EN/AR labels. The [browser check](../tests/regression/ExaminationDetailsOffline.cjs) exercises hidden details, search cancellation, switching patients, clearing and resetting. No signed-note changes. Alert display on other screens still needs a clinical access decision.
- **Inventory.** The three table actions share request parsing. The inventory controller is 58 lines shorter than at `f7aaacc4`. The overall patch adds code, mainly staff functionality and regression coverage. [SQLite parity](../tests/standalone/InventoryTableParity.php) covers GET/POST, literal zero, ties, paging and clinic scope. Thirty warm local samples per page before and after removing redundant reads gave low stock 20 → 19 queries and median/p95 24.43/25.30 → 23.62/24.45 ms, usage history 19 → 18 and 24.43/24.81 → 23.03/24.44 ms. Response sizes stayed 23,676 and 25,067 bytes respectively. These are page loads, excluding data requests. A different clinic timezone verified midnight on the catalogue, detail, expired list and statistics routes. The list includes inactive items while the count includes only active ones. The 390 px EN/AR browser replay used signed-in HTML and simulated delayed data to verify the refreshed badge and count, including a failed refresh and retry. Receipt capture accepts lot and expiry, but the expired list reads the item date. Batch reconciliation and near-expiry rules remain open. Supplier links and contacted state do not establish purchase orders or scanning demand.
- **Queue recovery.** Isolated `--dispatch` passed 1,751 assertions on MariaDB 11.8.6. The staff command worker enqueued through the existing notification service. A blocked receipt, interrupted write and expired lease left no new notification or charge. A replacement worker completed once. A competing connection took the last slot under both locking modes. One mode rejected the stale read with 1020 and the other returned the current count. Neither charged twice. When the staff worker won first, the ordinary enqueue’s conditional increment refused the previously seen slot. Absent and unrelated session clinics were restored. Temporary staff tables, synthetic identities and recording transport only. No production enrollment or delivery.

### Remaining product evidence

- **BASE-06/07, ENG-05.** Reproduced reports include lost rebooking context, unsigned narrative loss and missing sandbox constraints. No measured complaint frequency. Public descriptions from [WePalestine](https://www.wepalestine.com/en), [WeCare](https://wecaresys.io/ar) and [CareStack](https://carestack.com/dental-software/features/patient-kiosk) identify import, booking and kiosk workflows for comparison. These are vendor descriptions. No comparative task times, operator confidence, pricing or demand for a patient portal are established.
- **COM-02, REL-06.** The registered inventory template import is not a patient, balance or attachment migration. No consented source sample or accepted duplicate and reconciliation rules. Clinic backup guidance and scoped exports do not establish a support SLA or full portability. No public claims or launch approval.
- **DX-02, PERF-09.** The existing Finance and Patient controllers and both legacy layouts still need parity checks before extraction. Hostinger PHP CLI 8.3.38 reported 512 MB memory, 5,000 input variables and 256 MB upload and POST limits. OPcache was enabled in configuration and disabled for CLI. Public HTTP/2 Brotli samples transferred 33,969 of 293,433 Tailwind bytes and 5,316 of 18,094 picker bytes. Web runtime limits, cache headroom, cron ownership and concurrent load remain unverified.
- **DX-07.** Reviewed nine Spark commands, three tenant jobs and 46 scripts. The [recording regression](../tests/standalone/NotificationCommands.php) reproduced an equals-form ID selecting all clinics and a bare option selecting clinic 1. The CLI correction validates both ID formats, rejects ambiguous options, preserves explicit refusal audits and blocks the local seed outside development and testing. Thirty-five isolated subprocess cases verified CodeIgniter console return codes with recording services. No live jobs, SQL or provider calls. Omitted clinic scope still queues globally by design. Require authorization for the entire eligible backlog before dispatch. End-to-end cron coverage remains open.

The next acceptance step is an observed English and Arabic reception-to-doctor handoff with representative operators. Live messaging still requires separate approval.

## Issue 29 verification

[Developer sandbox #29](https://github.com/Bassamalsaqqa/dental-saas/issues/29) closed after integration and independent verification of the isolated baseline. The [sandbox executor](../scripts/DeveloperSandboxExecutor.php) now clears stale column metadata between migrations, restores the missing roles constraint and checks all 12 required clinic relationships. The first physical trial had passed its count checks while missing 11 relationships. Both trial records remain private.

A fresh isolated MariaDB baseline passed eight stages. Independent checks verified the 90 pinned sources, 77 applied migrations, 69 tables and integrity checks, 37 foreign keys including all 12 targeted relationships, zero reported orphans, eight roles, 42 permissions, 161 mappings, 21 global and six clinic settings, and outbound lockdown. The isolated router rejected a missing private harness header with 403. Both authorized login forms returned 200. The offline trial controller suite passed 40 tests and 171 assertions.

On a detached copy, 30 requests included seven CSRF-protected submissions in distinct manager and superadmin sessions. The manager retained the backfilled Default Clinic after a refused switch. Global entry and exit rotated the session, removed the superseded files and produced attributed audit events. Tenant and platform refusals and three cookie-only JSON API 401 responses passed. A separate CI4 file-handler test covered automatic rotation after 301 seconds and confirmed removal of both the old and intermediate session files. Both listeners stopped, the donor fingerprint stayed unchanged and no prior target was reused. This covers the isolated production-baseline mode. Impersonation transitions, all-source execution, exhaustive schema equivalence and live parity were outside the trial.

## Task index

Each ID has one primary disposition. **I** means OPEN with inventory only, including adjacent work without task-level proof. **S** means INVESTIGATING from source or records. **E** means IN_PROGRESS with bounded checks in the linked evidence. **H** means BLOCKED on people or physical devices. **G** means OPEN behind a separate operational or activation gate. Unsupported capabilities stay open for decisions. Individual checks do not establish whole-task acceptance. Priorities follow the brief (42 P0, 79 P1, 14 P2, one P3).

|Area|E|S|I|H / G|Evidence or outstanding scope|
|---|---|---|---|---|---|
|Baseline|BASE-01 BASE-02 BASE-03 BASE-04 BASE-05|BASE-06 BASE-07| | |Tree census, route and page checks above. Full screen coverage, interviews and hands-on comparisons open|
|Boundaries|SEC-01 SEC-02 SEC-03 SEC-04 SEC-05 SEC-06 SEC-07 SEC-08 SEC-09 SEC-10| | | |Lock validation and runtime probes above. Supply chain review incomplete|
|Experience|UX-02 UX-03 UX-04 UX-05 UX-06 UX-07 UX-08 UX-09 UX-10| | |H UX-01|Locale parity, Studio search, session picker, report paging, movement ledger, drawer recovery and print|
|Clinic|OPS-01 OPS-02 OPS-03 OPS-04 OPS-05 OPS-06 OPS-07 OPS-08 OPS-09 OPS-10| | | |Same-slot booking contention verified. Walk-in acceptance remains open|
|Patients|PAT-01 PAT-02 PAT-03 PAT-04 PAT-05 PAT-06 PAT-07| | | |Document and history fixtures, attachment recovery, patient-linked withdrawal. Clinical alert review open|
|Clinical|CLN-01 CLN-02 CLN-03 CLN-04 CLN-05 CLN-06 CLN-07 CLN-09 CLN-11|CLN-08 CLN-10| | |Procedure transitions, terminal refusal and queues above. See [clinical gaps](CLINICAL_CURRENT_STATE.md) for signature and imaging decisions|
|Money|FIN-01 FIN-02 FIN-03 FIN-04 FIN-05 FIN-06 FIN-07 FIN-08 FIN-09 FIN-14|FIN-10 FIN-11 FIN-12| |G FIN-13|Treasury and dated reports above. [Accounting gaps](FINANCE_CURRENT_STATE.md) require policy and reconciliation|
|Stock|INV-01 INV-02 INV-03 INV-04 INV-05|INV-06| | |Stock table parity and receipt review above. Batch reconciliation open|
|Administration|ADM-01 ADM-02 ADM-03 ADM-04 ADM-05 ADM-06 ADM-07 ADM-08 ADM-09 ADM-10| | | |Platform entry and activity export fixtures, login and localized account text. Live role and recovery journeys open|
|Interfaces|API-01 API-02 API-03 API-04|API-05| | |Session pagination, stateless denial. [Public](API_CONTRACT.md) and [app](APP_API_CONTRACT.md) contracts require consumer reconciliation|
|Mobile|MOB-02|MOB-03| |H MOB-01|Interrupted intake and blocked asset fixtures. Separate React source identified, support unresolved. Native deferred per §12.2|
|Engagement|ENG-01 ENG-02 ENG-04 ENG-06|ENG-05| |G ENG-03|Missed visit review and clinical queues only. Contact history and recall incomplete. Portal demand-gated per §12.2|
|Performance|PERF-01 PERF-02 PERF-03 PERF-04 PERF-05 PERF-06 PERF-07 PERF-08 PERF-09 PERF-10| | | |Collector, local latency, host CLI and transfer samples. Shared-host budgets outstanding|
|Engineering|DX-01 DX-02 DX-03 DX-04 DX-05 DX-06 DX-07 DX-08 DX-09| | | |[Bundled runtime](FRAMEWORK_SECURITY_UPGRADE_2026-10-18.md) and verified deployment. Command inventory above, isolated invocation coverage incomplete|
|Operations|REL-01 REL-02 REL-03 REL-04 REL-05|REL-06| | |Diagnostic privacy, verified restore and source release. Incident response and continuity drills open|
|Market|COM-01|COM-02 COM-03 COM-04 COM-05 COM-06| | |Clinic hours and missing-room recovery. §12.2 needs pilot feedback, commercial terms and permission for public claims|
|Quality|QA-01 QA-02 QA-03 QA-05 QA-06| | |H QA-04|Installed tree verified. Full journey and operator certification open|

## Finding index

|Finding|Disposition and evidence boundary|
|---|---|
|F01|E · SEC-02 global POST conversion at 5101d1ce, remaining GET/HEAD map open.|
|F02|E · PERF-02 legacy imports removed at cf2d4c0c. December 18 gates checked offline on legacy layouts and visit-linked prescriptions. Full waterfall open.|
|F03|E · FIN-06 statement batches at 4de4ea33 and follow-ups, full-history scaling open.|
|F04|E · FIN-01 decimal cases and December 17 Owner precision decision, preserve historical rates.|
|F05|E · SEC-01 CI 4.7.7 at f3031454, release compatibility open.|
|F06|E · PERF-03 offline shell and icon budgets in linked evidence. Remote fonts, full routes and DX-03 remain open.|
|F07|S · DX-02 Finance, Patient and layouts need tested extraction boundaries.|
|F08|E · SEC-04 CLI gates and local 404 checks, host rules unresolved.|
|F09|E · PERF-08 content versions at 1bf5b7c9, candidate CDN parity gated.|
|F10|S · FIN-10–12 allocation, reconciliation and insurance gaps in [finance state](FINANCE_CURRENT_STATE.md) lack accepted support.|
|F11|E · CLN-06/08/10 correction, expanded chart and referral gaps in [clinical state](CLINICAL_CURRENT_STATE.md) remain open.|
|F12|S · API-03 [session contract](APP_API_CONTRACT.md) and compiled client need supported-consumer evidence. No Android assumption.|
|F13|E · QA-01/02 scoped manifests in linked evidence, no full-suite inference.|
|F14|H · UX-01 consented Arabic-first and low-confidence operators, physical touch and assistive technology outstanding.|
|F15|G · ENG-03 synthetic confirmation and invoice checks in linked evidence. Live transport status and monitored pilot pending.|
|F16|E · PAT-03 matched history and limits in linked evidence.|
|F17|E · PERF-05 mixed directory and read parity in linked evidence.|
|F18|E · ENG-04 exact phone, shared selection and consent at c979b3ac, large-registry cost open.|
|F19|E · UX-04 full-page validation recovery covered offline. CLN-05 stock bounds, clinical policy and persisted retry open.|
|F20|E · PERF-05 detail hydration removed with offline parity. Picker scale and SQL measurements open.|
|F21|E · PAT-01/02 registration and exact shared-phone review exercised on isolated SQL. Operator acceptance open.|
|F22|E · OPS-01 responsive list and keyboard checks in linked evidence. Transition and persisted return work open.|
|F23|E · PAT-01 permission loss and rejected booking draft covered above. Sequential recovery and two competing creates verified on MariaDB. Duplicate-request replay remains open.|
|F24|E · ADM-03 tenant backup denial and support guidance at be9882f7.|
|F25|E · ADM-03 fallback removal at be9882f7. Offline booking and print coverage in linked evidence. Browser and messaging verification open.|
|F26|E · CLN-04 offline keyboard entry, localized tooth identity and disabled bulk controls in linked evidence. Synthetic 32-key display parity passed including frozen history and print HTML. Clinical and surface validation open.|
|F27|E · SEC-04 Examination and Dashboard diagnostic sweep in linked evidence, local routing scope only.|

## Supplemental index

|IDs|State|Task anchors|Evidence boundary or gap|
|---|---|---|---|
|C01|E|BASE-01 BASE-06|Installed and recovery commits verified. Historical feedback incomplete|
|C02|S|REL-01|[Coordination rules](../AGENTS.md) updated, AGY live invocation unverified|
|C03|H|UX-01|Representative bilingual operator trials outstanding|
|C04|E|FIN-01 FIN-03 FIN-13|Dated payment and payout replay, decimal and reversal checks. Combined checkout gated|
|C05|E|PERF-01 PERF-02|Warm loopback samples above, physical device baseline missing|
|C06|G|ENG-03|Clinic setup checked offline in linked evidence, live delivery and pilot unverified|
|C07|E|ENG-06|Authenticated clinic selection, signed synthetic commands and isolated worker, quota and recovery checks passed. Live enrollment and delivery gated|
|C08|E|SEC-02 SEC-07|Print and file controls only, full boundary matrix open|
|C09|E|BASE-02|Installed tree count and measured delta above. Full ownership and retention review incomplete|
|C10|E|REL-03|PR 30 preserved both histories on main, installed tree verified|
|C11|E|BASE-01|One worktree and one remote branch, verified restore teardown, recovery evidence retained|
|C12|E|QA-06|Independent source and release evidence checks passed for this release. Full product acceptance remains open|
|J01 J02|E|SEC-05 ADM-04|Signed-in access and switching slices, reset and isolation matrix incomplete|
|J03 J04 J06 J09 J11 J12|E|OPS-02 OPS-04 OPS-06|Scheduling replay and doctor eligibility only, complete setup and handoff pending|
|J05|E|PAT-01 PAT-02|Exact phone review and saved patient retention verified. Normalized matching open|
|J07 J08 J10|E|OPS-02 OPS-04 OPS-08|Same-slot competition on MariaDB, retrospective booking, missed visit filter and redirect. Walk-in acceptance open|
|J13|E|PAT-03|Mixed history fixture only|
|J14 J15 J16|E|CLN-01 CLN-04|Attribution and chart slices, full entry and recovery open|
|J17|E|CLN-05 CLN-06 CLN-11|Procedure history and queue tests above. Full lifecycle replay outstanding|
|J18 J19|E|CLN-09 SEC-07|Contract print and upload checks only|
|J20|G|FIN-13|Combined checkout remains off|
|J21 J22 J23 J24 J25|E|FIN-03 FIN-06 FIN-07 FIN-08|Payment, void, statement, payout and expense slices, reconciliation incomplete|
|J26|E|FIN-09|Dated receipts, refunds, transfers and noncash exclusions. Full treasury reconciliation open|
|J27|E|INV-02 INV-03|Stock use through treatment and billing, ledger checks. Batch reconciliation open|
|J28|E|FIN-14|Report snapshot and export parity. Independent owner totals outstanding|
|J29 J30 J31|E|ADM-01 ADM-03 ADM-05|Role edits, settings and platform entry only|
|J32|G|ENG-03|Synthetic only, live activation separate|
|J33 J34|E|ENG-04 API-01|Kiosk and API boundary checks, client matrix incomplete|
|J35|H|MOB-01|Physical network interruption trial missing|
|J36|S|COM-02|Import and migration replay outstanding|
|J37|E|BASE-03|Isolated CSV file and replay checks passed, production delivery pending|
|J38|E|REL-02 REL-03|Fresh restore, protected entry transition and HTTP checks passed|
|J39|E|PERF-01|Local warm HTTP samples above, field validation open|
|J40|S|COM-04|Supported demo and public claims unverified|
