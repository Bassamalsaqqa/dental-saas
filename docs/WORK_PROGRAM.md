# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) contains the full acceptance brief and the earlier task appendix. [Installed state](PROJECT_STATE.md) and the [runbook](OPERATIONS_RUNBOOK.md) govern releases. See the [dated evidence](https://github.com/Bassamalsaqqa/dental-saas/blob/34745821fb3e9e921345bc422f6cad1038067879/docs/WORK_PROGRAM.md) for reproductions, test commands, measurements, historical decisions and handoffs.

## Candidate since 29d91adc

[PR 32](https://github.com/Bassamalsaqqa/dental-saas/pull/32) began at `a58e321e`. The original review covered 273 templates. Reviewers traced the revised 280 at `67bd888f` in three groups of 93 patient and clinical, 89 financial, stock and settings, and 98 shared, platform and access files. Dormant and compatibility templates remain distinguishable from active routes. Source review cannot establish operator acceptance. [Installed state](PROJECT_STATE.md) records the deployment separately.

### Verification scope

The [administrator runner](../tests/regression/administrator/run.py) used fresh, ownership-checked copies of synthetic MariaDB 11.8.6 with private runtime storage. At `20fb3ff6` the 11 selections below passed 288 test executions and 21,743 assertions. Each run stopped its services and retired its scratch directory. The separate `--routes` check resolved 691 route targets, including 15 HEAD mappings. This establishes handler coverage only. The [Control Plane cases](../tests/unit/TenantDashboardSubscriptionTimezoneTest.php) passed another 4 tests and 98 assertions. No production data, real dispatch or schema changes were needed.

| Selection | Tests / assertions | Selection | Tests / assertions |
|---|---:|---|---:|
| `--workflows` | 109 / 3,369 | `--journeys` | 29 / 4,500 |
| `--history` | 7 / 786 | `--clinical-browser` | 46 / 2,180 |
| `--finance-boundary` | 34 / 3,597 | `--finance-csv` | 3 / 3,785 |
| `--registration` | 10 / 217 | `--booking-race` | 2 / 65 |
| `--whatsapp` | 3 / 105 | `--dispatch` | 1 / 2,959 |
| `--api` | 44 / 180 | | |

A separate rehearsal on the same source checked all 17 release page markers in English and Arabic on a temporary editor with financial report access. VERIFIED in the journey table applies only to the stated automated cases. The user trials, physical hardware, clinician review and activation decisions below remain separate.

### Booking evidence

- **Setup and capacity.** The tests saved clinic hours, created a room and a doctor without login, restored the draft after a language change, checked fresh availability and reopened a saved visit in the dayboard and calendar. One case kept sole resources. Another restored a second doctor, added two rooms and retired a booked room while retaining the original event. [Four simultaneous assignments](../tests/unit/PhaseBUpdatePreservationTest.php) kept separate identities. [Membership changes](../tests/unit/P0MembershipMutationReviewTest.php) and [stale advice](../tests/unit/PR3SameClinicSchedulingRaceTest.php) separated login from bookability and preserved departed doctors' records.
- **Reception.** [Routed intake](../tests/unit/PatientRegistrationNavigationRouteTest.php) verified exact shared-phone review, Arabic names, English partial names, ordinary phone and committed patient codes in both searches. [Browser interaction](../tests/regression/ReceptionOffline.cjs) used intercepted responses at 320, 390, 768, 769 and 1366 px in both languages. From a supplied slot with one doctor and room, staff selected a patient, chose the visit type and confirmed. The script counted three decisions after slot selection. This excludes typing and does not estimate human taps or time. A separate routed test saved the selected local time and default duration, then checked the persisted event. Arabic normalization and wider phone formats remain open.
- **Schedule.** [Ordinary entry and conflict recovery](../tests/unit/Issue29PostCommitAndSlotAdviceTest.php) retained the saved patient, permitted adjacent times and recorded the actual author and entry time for yesterday and ongoing visits without auto-completion, charges or stale reminders. [Concurrent submissions](../tests/unit/PhaseBConcurrencyTest.php) had one booking winner. [Linked corrections](../tests/unit/AppointmentScheduleAmendmentSqlTest.php) preserved the original visit and examination, required a reason and revision, and verified calendar and API results after replay. [Stage changes](../tests/unit/AppointmentTransitionRoutingHttpTest.php) covered duplicate refusal, missed and cancelled visits, rebooking, same-day walk-in entry and checkout. Tests exercised one authorized editor through all stages, with role boundaries checked separately.

### Clinical evidence

- **Attribution and recovery.** [Clinical handoffs](../tests/unit/ClinicalHandoffWorkflowHttpTest.php), [prescriptions](../tests/unit/PrescriptionWorkflowTest.php) and [doctor identity](../tests/unit/DoctorIdentityWorkflowTest.php) distinguished creator, treating and scheduled doctors. Rejected edits, competing corrections and language changes retained patient and visit context. Before the last correction, an examination reassigned in another tab remained a Back target. Its clinic and current patient are now checked. Treatment and prescription edits retain their own detail page. A failed consent draft has an individual warning that another tab cannot consume.
- **History.** The [reported loss](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7865372989) was reproduced on unsigned notes. [Visit through addendum](../tests/unit/PatientWorkflowRoutingHttpTest.php) verified byte-preserved earlier narrative when structured answers changed or cleared, draft reopening, signing authority, a single signature, rejected edits and repeat signing, original hash, attributed addendum and EN/AR Details and Print after a rename. No historical reconstruction. A clinician without finance access changed contact information, then reopened unchanged history and alerts without invoice access. The new [alert panel](../tests/regression/ClinicalAlertsOffline.cjs) separates current positives and earlier history, clears on search and ignores stale results. A missing answer does not certify a negative assessment.
- **Treatment.** [Treatment details](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) incorrectly retained a second link after reassignment of an unsigned examination. The regression caught the link before the fix. All 26 assertions passed afterward, including permission revocation, restored access, reassignment and rejected edits. One planned procedure progressed through explicit acceptance, dedicated booking, queue removal, reasoned doctor correction and completion with one stock use and one charge. Completion includes the start transition. Replay left the ledger unchanged. Separate [role cases](../tests/unit/FinanceSalaryWorkflowHttpTest.php) exercised immediate start with combined or separate reception, clinician and cashier actors. The [chart interaction](../tests/regression/ChartEntryOffline.cjs) keeps uncertain selections and separates a successful save from a failed refresh. Qualified tooth, surface and physical print review remains open.
- **Consent and attachments.** [Staff signing](../tests/unit/ContractConsentWorkflowTest.php) covered viewer denial, empty ink, exact signed bytes, retry, conflicting submission, audit rollback and journal reconciliation. [Private files](../tests/unit/ClinicalFileAuthorizationTest.php) covered multipart upload, interrupted confirmation, rollback, quota, retry, EN/AR inline and download access, and cross-clinic refusal for the tested PNG and PDF cases. Physical kiosk and the wider imaging matrix remain open.

### Finance and stock evidence

- **Checkout and settlement.** Checkout covered no-charge, seeded unpaid and paid records, acknowledgements, reason and replay. Actual posting ran in the [finance workflows](../tests/unit/FinanceSalaryWorkflowHttpTest.php). An ILS 123.45 invoice less 6.78 gave 116.67. Cash 37.89 and bank transfer 54.32 left 78.78 then 24.46. Both receipts, stored accounts, screen and bilingual print agreed. A separate 0.30 receipt, −0.10 refund and −0.20 void netted zero. [Contending payments](../tests/unit/FinanceSettlementConcurrencyTest.php) proved one receipt on replay, stale refusal and changed-term rejection. Invalid new dates were rejected after resolving prior requests. Combined checkout remains off.
- **Statements and payroll.** Screen, print and CSV reconciled 502 documents and events, 3,514 ILS closing, a USD-only filter and unavailable historical units. The same employee had 250 paid and 550 due in ILS, a new 62.50 USD outstanding and a separate 20 ILS share paid. The outside allocation did not enter staff totals. [Treasury and reports](../tests/unit/ClinicTreasuryReconciliationTest.php) compared three cutoffs, both transfer legs, safe cash, bank, checks and five owner figures to independent amounts. Report readers without export rights were denied. [Report scope](../tests/standalone/ReportWorkspace.php) retained applied dates and filters, rejected incomplete ranges and malformed patient IDs, and separated financial access through download. Historical reports without reliable scope require the stricter grant.
- **Stock.** [Item movements](../tests/unit/InventoryMovementLedgerTest.php) and the finance cases reconciled opening, receipts, adjustments, usage, unit, shortage rejection, audit rollback and denied writes. Two simultaneous withdrawals of two from five left one in the item and lot. Reorder added only to the preferred supplier draft without changing stock. A separate stock receipt led to a single unpaid 24 ILS bill, a dated 10 ILS payment and 14 outstanding in both statement and supplier history. [Lot checks](../tests/standalone/InventoryBatchBalances.php) retained 70 from 100 less 30 through later receipts. Mixed withdrawals and unexplained gaps require review. Depletion closes earlier lots. The active-positive queues and historical list preserve their own filters and page. No guessed lot allocation, re-costing or historical rewrite.

### Workspace and performance

- **Reach.** The [signed-in check](../tests/regression/administrator/WorkspaceReflow.cjs) passed 41 routes per language and four additional applied-report variants. All 360 combinations at 1366, 768, 390 and 320 px, including doubled root text at 320, passed the document, main and toolbar width checks. At 390 × 844 in Arabic the top of Receive payment moved from 1,138 to 252 px. The first form action moved from 2,677 to 782 px for general finance, 2,146 to 730 for examination, 1,346 to 782 for treatment, 1,344 to 782 for prescription and 7,669 to 782 for roles. The WhatsApp **status** reached 381 px. These are local unscrolled positions. The status is separate from Save. [Role review](../tests/regression/RolePermissionsOffline.cjs), [stock controls](../tests/regression/InventorySupplierPicker.cjs), [availability through conflicts](../tests/regression/ReceptionOffline.cjs), [filtered record returns](../tests/regression/PatientHistoryOffline.cjs) and [directory cards](../tests/regression/PatientDirectoryOffline.cjs) had separate interactions with synthetic responses. Native zoom, every nested value and physical touch remain outside the width check.
- **Speed.** [Paired comparisons](../tests/regression/perf-http/README.md#signed-in-browser-comparison) used 3,120 samples per run. The last comparison at `f31d7616` reduced the median of the four first-open profile medians from 471 to 267 ms for the directory and from 366 to 291 ms for the timeline. Searching the directory went from 366 to 282 ms and patient suggestions from 356 to 256 ms. Examination first-open rose from 142 to 150 ms, with two additional queries. Staff alert access stays fresh. Signed-in mobile hardware and end-user timings remain open.
- **Server measurements.** [2,400 authenticated GETs](../tests/regression/perf-http/README.md#pr-32-follow-up) on the 20-page fixture had zero failures. Overall median response times barely changed between samples. With [100,000 stock movements](../tests/regression/perf-http/README.md#inventory-catalogue-and-alerts), catalogue and alert medians fell from 332 to 86 ms and 2,819 to 116 ms. The alert total excluded 50 empty items and 50 obsolete dates. The 50 review items remained visible.
- **Size.** The shared [clinical registry](../app/Views/components/studio_clinical_registry.php) reduced two templates from 22,472 to 14,742 bytes in the extraction comparison. All 48 normalised synthetic outputs agreed. The 100-entry timeline sample fell from 1,999 to 600 descendants. Active Studio inventory and clinical forms use the native pickers. Preserve legacy consumers, signed evidence, public paths and the pinned Tailwind build.

### Communications and administration

[Dispatch tests](../tests/regression/administrator/OfflineDispatchSql.php) checked signed intake and deferred authorization. A 100 ILS cash payment and 200 card gave 100 cash or 300 gross across methods. Refunds, voids, costs and transfers do not become new receipts. A changed currency could invalidate a previously confirmed amount before delivery. Appointment summaries count effective appointments for the clinic day. Opening tomorrow's calendar makes no promise of free slots. [Clinic setup](../tests/regression/WhatsAppClinicSettings.cjs) exercised saved and missing configuration, pause, contact options, opt-out and keyboard. Platform changes separated template drafts from persisted readiness, supported all switches off, retained the disabled staff assistant and required an explicit replacement term. Clinic entry checks subscription standing. A blocked administrator session has an audited exit. The [pilot checklist](WHATSAPP_CURRENT_STATE.md#staff-assistant-pilot-checklist) still requires separate approval, verified deployment settings, identity, consent and observed delivery.

## Release status

[Project state](PROJECT_STATE.md) owns the installed commit, verification and checkpoint. The candidate is source-only. No migration, messaging, combined checkout or historical rewrite belongs to this work. [Recovery changes after reopening](OPERATIONS_RUNBOOK.md#pr-32-source-recovery) protect earlier narratives and access to stored reports. The [previous register](https://github.com/Bassamalsaqqa/dental-saas/blob/5d7ebac97678b236c6fcc09e6dd1105caac7df23/docs/WORK_PROGRAM.md) retains the original release checks and intermediate measurements.

## Local verification of the release

Run `python3 -B scripts/verify_milestone.py --details` for the 136 tasks, 27 findings, 40 journeys and 12 controls. Use `--files` for the Git inventory. A valid index proves that the rows are accounted for. It cannot establish release readiness.

### December 19 checks

[Guarded database and workflow results](#verification-scope) supersede the earlier counts for this candidate. The sandbox dry run previously identified 77 included and 13 excluded definitions for baseline mode. Only that baseline has physical bootstrap evidence. Keep all-source mode and staged definitions out of ordinary verification.

### Remaining product evidence

- **BASE-06/07, ENG-05.** Reproduced reports include lost rebooking context, unsigned narrative loss and missing sandbox constraints. No measured complaint frequency. Public descriptions from [WePalestine](https://www.wepalestine.com/en), [WeCare](https://wecaresys.io/ar) and [CareStack](https://carestack.com/dental-software/features/patient-kiosk) identify import, booking and kiosk workflows for comparison. These are vendor descriptions. No comparative task times, operator confidence, pricing or demand for a patient portal are established.
- **COM-02, REL-06.** The registered inventory template import is not a patient, balance or attachment migration. No consented source sample or accepted duplicate and reconciliation rules. Clinic backup guidance and scoped exports do not establish a support SLA or full portability. No public claims or launch approval.
- **DX-02, PERF-09.** The existing Finance and Patient controllers and both legacy layouts still need parity checks before extraction. Hostinger PHP CLI 8.3.38 reported 512 MB memory, 5,000 input variables and 256 MB upload and POST limits. OPcache was enabled in configuration and disabled for CLI. Public HTTP/2 Brotli samples transferred 33,969 of 293,433 Tailwind bytes and 5,316 of 18,094 picker bytes. Web runtime limits, cache headroom, cron ownership and concurrent load remain unverified.
- **DX-07.** Reviewed nine Spark commands, three tenant jobs and 46 scripts. The [recording regression](../tests/standalone/NotificationCommands.php) reproduced an equals-form ID selecting all clinics and a bare option selecting clinic 1. The CLI correction validates both ID formats, rejects ambiguous options, preserves explicit refusal audits and blocks the local seed outside development and testing. Thirty-five isolated subprocess cases verified CodeIgniter console return codes with recording services. No live jobs, SQL or provider calls. Omitted clinic scope still queues globally by design. Require authorization for the entire eligible backlog before dispatch. End-to-end cron coverage remains open.

Next, observe an older Arabic-speaking manager handling a synthetic shared-phone family, a moved visit, check-in, partial payment, balance explanation and messaging status. Have a clinician review history, draft, treatment and print. Repeat with an English-speaking operator and separate cashier. Record time, help, wrong turns, mistaken identity, amounts and duplicate effects on a real phone and clinic workstation. Stop on a serious error and retest coached tasks. Verify tooth orientation, surfaces, medication names and paper output with a clinician. No messaging activation or prescribing defaults are implied.

## Issue 29 verification

[Developer sandbox #29](https://github.com/Bassamalsaqqa/dental-saas/issues/29) closed after integration and independent verification of the isolated baseline. The [sandbox executor](../scripts/DeveloperSandboxExecutor.php) now clears stale column metadata between migrations, restores the missing roles constraint and checks all 12 required clinic relationships. The first physical trial had passed its count checks while missing 11 relationships. Both trial records remain private.

The physical bootstrap used the executor pinned at `c8acde8b`. Its checksum still matches the independent receipt. A fresh isolated MariaDB baseline passed eight stages. Independent checks verified the 90 pinned sources, 77 applied migrations, 69 tables and integrity checks, 37 foreign keys including all 12 targeted relationships, zero reported orphans, eight roles, 42 permissions, 161 mappings, 21 global and six clinic settings, and outbound lockdown. The isolated router rejected a missing private harness header with 403. Both authorized login forms returned 200. The offline trial controller suite passed 40 tests and 171 assertions.

For the original bootstrap, the archived install and server logs identify the same private data directory. The loopback listener PID matches MariaDB startup. Its audited developer target and marker match the run ID in the eight-stage journal. The original preboot and storage checks passed and outbound transport was locked down. The dedicated writable root and data directory are outside the repository, automated test donor and later role copy. A read-only recheck of the retained 0700 trial found 374 file paths for 372 files owned by the operator, no symlinks or nested mounts, and all hard links accounted for inside that trial. The normal shutdown and empty post-run listener record belong to this bootstrap. Its evidence remains private.

The role trial used a new private directory, a detached data copy with a matching fingerprint and disjoint file identities, separate writable paths and owned loopback listeners. Database isolation preflight passed before the trial. The executor at `bead4941` differs from the bootstrap executor only in the Default Clinic metadata. On that copy, 30 requests included seven CSRF-protected submissions in distinct manager and superadmin sessions. The manager retained the backfilled Default Clinic after a refused switch. Global entry and exit rotated the session, removed the superseded files and produced attributed audit events. Tenant and platform refusals and three cookie-only JSON API 401 responses passed. A separate CI4 file-handler test for the `df39cd35` correction covered automatic rotation after 301 seconds and confirmed removal of both the old and intermediate session files. Both listeners stopped, the database socket and PID file were released, donor bytes and repository writable metadata stayed unchanged and no prior target was reused. This covers the isolated production-baseline mode. Impersonation transitions, all-source execution, exhaustive schema equivalence and live parity were outside the trial.

## Task index

Only **VERIFIED** counts as complete. **IN_PROGRESS** records partial evidence, **INVESTIGATING** records an open question, and **BLOCKED** identifies missing access, people or equipment. **OPEN** includes pending activation decisions. **READY** means an implementation awaits verification. Priorities follow Revision C.

For VERIFIED or NOT_APPLICABLE, record the full source commit, linked evidence and the reviewed outcome, separated by ` · `. For NOT_APPLICABLE start the outcome with “Not applicable because”. For DEFERRED, link an Owner decision to its recorded heading or cite the applicable §12.2 or INV-06 demand gate, give the reason and a “Resume when” condition. Keep deferred and inapplicable items distinct from completions.

|Area|Tasks|State|Evidence or outstanding scope|
|---|---|---|---|
|Baseline|BASE-01 BASE-02 BASE-03 BASE-04 BASE-05|IN_PROGRESS|Tree census, route and page checks above. Full screen coverage, interviews and hands-on comparisons open|
|Baseline|BASE-06 BASE-07|INVESTIGATING|Tree census, route and page checks above. Full screen coverage, interviews and hands-on comparisons open|
|Boundaries|SEC-01 SEC-02 SEC-03 SEC-04 SEC-05 SEC-06 SEC-07 SEC-08 SEC-09 SEC-10|IN_PROGRESS|Lock validation and runtime probes above. Supply chain review incomplete|
|Experience|UX-02 UX-03 UX-04 UX-05 UX-06 UX-07 UX-08 UX-09 UX-10|IN_PROGRESS|Locale parity, Studio search, session picker, report paging, movement ledger, drawer recovery and print|
|Experience|UX-01|BLOCKED|Consenting older staff, a clinician and a clinic owner are needed for observed uncoached tasks.|
|Clinic|OPS-01 OPS-02 OPS-03 OPS-04 OPS-05 OPS-06 OPS-07 OPS-08 OPS-09 OPS-10|IN_PROGRESS|Setup, walk-in entry, contention, conflict recovery and correction checked above. Operator trial and full schedule matrix remain open.|
|Patients|PAT-01 PAT-02 PAT-03 PAT-04 PAT-05 PAT-06 PAT-07|IN_PROGRESS|Document and history fixtures, attachment recovery, patient-linked withdrawal. Alert access and display checked. Clinician confirmation of interpretation remains open.|
|Clinical|CLN-01|VERIFIED|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Standalone and linked clinician attribution, actor separation, protected evidence and stale correction refusal.|
|Clinical|CLN-03|VERIFIED|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Examination signing, addendum, immutable signed history and bilingual detail and print.|
|Clinical|CLN-02 CLN-04 CLN-05 CLN-06 CLN-07 CLN-09 CLN-11|IN_PROGRESS|Recovery and lifecycle evidence above. Wider interruption, clinical policy, chart and kiosk evidence in [clinical state](CLINICAL_CURRENT_STATE.md).|
|Clinical|CLN-08 CLN-10|INVESTIGATING|Procedure transitions, terminal refusal and queues above. See [clinical gaps](CLINICAL_CURRENT_STATE.md) for signature and imaging decisions|
|Money|FIN-01 FIN-02 FIN-03 FIN-04 FIN-05 FIN-06 FIN-07 FIN-08 FIN-09 FIN-14|IN_PROGRESS|Treasury and dated reports above. [Accounting gaps](FINANCE_CURRENT_STATE.md) require policy and reconciliation|
|Money|FIN-10 FIN-11|INVESTIGATING|Treasury and dated reports above. [Accounting gaps](FINANCE_CURRENT_STATE.md) require policy and reconciliation|
|Money|FIN-12|DEFERRED|Revision C §12.2 · No validated demand or approved rules for claims, split balances, denials, write-offs and settlement. · Resume when a clinic confirms demand and supplies an authorized claim and denial workflow.|
|Money|FIN-13|OPEN|Combined checkout needs a separate policy, schema and activation decision.|
|Stock|INV-02|VERIFIED|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Stored balances and movements agreed after contention, rollback, retry and denied operations.|
|Stock|INV-01 INV-03 INV-04 INV-05|IN_PROGRESS|Active expiry and review, reorder, supplier settlement and ledger checks above. Mixed consumption and correction policy remain open.|
|Stock|INV-06|DEFERRED|Revision C INV-06 · No validated requirement for barcode scanning, purchase orders, price history or stocktaking. Existing receipt reconciliation remains in INV-02. · Resume when a clinic demonstrates the procurement workflow and supplies stock and accounting acceptance examples.|
|Administration|ADM-01 ADM-02 ADM-03 ADM-04 ADM-05 ADM-06 ADM-07 ADM-08 ADM-09 ADM-10|IN_PROGRESS|Platform entry and activity export fixtures, login and localized account text. Live role and recovery journeys open|
|Interfaces|API-01 API-02 API-03 API-04|IN_PROGRESS|Session pagination, stateless denial. [Public](API_CONTRACT.md) and [app](APP_API_CONTRACT.md) contracts require consumer reconciliation|
|Interfaces|API-05|INVESTIGATING|Session pagination, stateless denial. [Public](API_CONTRACT.md) and [app](APP_API_CONTRACT.md) contracts require consumer reconciliation|
|Mobile|MOB-02|IN_PROGRESS|Interrupted intake and blocked asset fixtures. Separate React source identified, support unresolved. Native deferred per §12.2|
|Mobile|MOB-03|INVESTIGATING|Interrupted intake and blocked asset fixtures. Separate React source identified, support unresolved. Native deferred per §12.2|
|Mobile|MOB-01|BLOCKED|Representative physical devices and authorized connectivity trials are missing.|
|Engagement|ENG-01 ENG-02 ENG-04|IN_PROGRESS|Missed visit review and clinical queues only. Contact history and recall incomplete. Portal demand-gated per §12.2|
|Engagement|ENG-05|DEFERRED|Revision C §12.2 · No validated demand or approved scope for online appointment requests, patient access to records or estimates. · Resume when a pilot clinic provides request volume, current workaround and an approved privacy scope.|
|Engagement|ENG-06|IN_PROGRESS|C07 isolated enrollment, signed commands, scoped summaries and recording delivery passed. Real consent and monitored operation remain open.|
|Engagement|ENG-03|IN_PROGRESS|Isolated WhatsApp setup and queue checks. Live channel activation requires separate approval.|
|Performance|PERF-01 PERF-02 PERF-03 PERF-04 PERF-05 PERF-06 PERF-07 PERF-08 PERF-09 PERF-10|IN_PROGRESS|Collector, local latency, host CLI and transfer samples. Shared-host budgets outstanding|
|Engineering|DX-01 DX-02 DX-03 DX-04 DX-05 DX-06 DX-07 DX-08 DX-09|IN_PROGRESS|[Bundled runtime](FRAMEWORK_SECURITY_UPGRADE_2026-10-18.md) and verified deployment. Command inventory above, isolated invocation coverage incomplete|
|Operations|REL-02 REL-03 REL-04 REL-05|IN_PROGRESS|Diagnostic privacy, verified restore and source release. Incident response and continuity drills open|
|Operations|REL-01|VERIFIED|c8acde8bd133874b357fecac447e8e1897d49362 · [Issue 29 verification](WORK_PROGRAM.md#issue-29-verification) · Isolated bootstrap only. Physical constraints, RBAC, pins, isolation, outbound lockdown and teardown checked. Later session tests and all-source mode excluded.|
|Operations|REL-06|INVESTIGATING|Diagnostic privacy, verified restore and source release. Incident response and continuity drills open|
|Market|COM-01|IN_PROGRESS|Clinic hours and missing-room recovery. §12.2 needs pilot feedback, commercial terms and permission for public claims|
|Market|COM-02|IN_PROGRESS|Assisted patient intake verified above. Consented formats, linked histories, totals and restore tests outstanding.|
|Market|COM-03 COM-04 COM-05 COM-06|INVESTIGATING|Clinic hours and missing-room recovery. §12.2 needs pilot feedback, commercial terms and permission for public claims|
|Quality|QA-01 QA-02 QA-03 QA-05 QA-06|IN_PROGRESS|Installed tree verified. Full journey and operator certification open|
|Quality|QA-04|BLOCKED|Human acceptance requires uncoached representative staff. Automated workflow coverage continues under QA-01 and QA-02.|

## Finding index

|Finding|Disposition and evidence boundary|
|---|---|
|F01|IN_PROGRESS · SEC-02 global POST conversion at 5101d1ce, remaining GET/HEAD map open.|
|F02|IN_PROGRESS · PERF-02 legacy imports removed at cf2d4c0c. December 18 gates checked offline on legacy layouts and visit-linked prescriptions. Full waterfall open.|
|F03|IN_PROGRESS · FIN-06 statement batches at 4de4ea33 and follow-ups, full-history scaling open.|
|F04|IN_PROGRESS · FIN-01 decimal cases and December 17 Owner precision decision, preserve historical rates.|
|F05|IN_PROGRESS · SEC-01 CI 4.7.7 at f3031454, release compatibility open.|
|F06|IN_PROGRESS · PERF-03 offline shell and icon budgets in linked evidence. Remote fonts, full routes and DX-03 remain open.|
|F07|INVESTIGATING · DX-02 Finance, Patient and layouts need tested extraction boundaries.|
|F08|IN_PROGRESS · SEC-04 CLI gates and local 404 checks, host rules unresolved.|
|F09|IN_PROGRESS · PERF-08 content versions at 1bf5b7c9, candidate CDN parity gated.|
|F10|INVESTIGATING · FIN-10–12 allocation, reconciliation and insurance gaps in [finance state](FINANCE_CURRENT_STATE.md) lack accepted support.|
|F11|IN_PROGRESS · CLN-06/08/10 correction, expanded chart and referral gaps in [clinical state](CLINICAL_CURRENT_STATE.md) remain open.|
|F12|INVESTIGATING · API-03 [session contract](APP_API_CONTRACT.md) and compiled client need supported-consumer evidence. No Android assumption.|
|F13|IN_PROGRESS · QA-01/02 scoped manifests in linked evidence, no full-suite inference.|
|F14|BLOCKED · UX-01 consented Arabic-first and low-confidence operators, physical touch and assistive technology outstanding.|
|F15|OPEN · ENG-03 synthetic confirmation and invoice checks in linked evidence. Live transport status and monitored pilot pending.|
|F16|IN_PROGRESS · PAT-03 matched history and limits in linked evidence.|
|F17|IN_PROGRESS · PERF-05 mixed directory and read parity in linked evidence.|
|F18|IN_PROGRESS · ENG-04 exact phone, shared selection and consent at c979b3ac, large-registry cost open.|
|F19|IN_PROGRESS · UX-04 and CLN-05 scoped recovery and persisted treatment checks passed. Ordinary stock-bearing edit replay remains open.|
|F20|IN_PROGRESS · PERF-05 detail hydration removed with offline parity. Picker scale and SQL measurements open.|
|F21|IN_PROGRESS · PAT-01/02 registration and exact shared-phone review exercised on isolated SQL. Operator acceptance open.|
|F22|IN_PROGRESS · OPS-01 day list, keyboard, stage transitions and missed-visit return covered. Representative operator observation pending.|
|F23|IN_PROGRESS · PAT-01 permission loss and rejected booking draft covered above. Sequential recovery and two competing creates verified on MariaDB. Duplicate-request replay remains open.|
|F24|IN_PROGRESS · ADM-03 tenant backup denial and support guidance at be9882f7.|
|F25|IN_PROGRESS · ADM-03 fallback removal at be9882f7. Offline booking and print coverage in linked evidence. Browser and messaging verification open.|
|F26|IN_PROGRESS · CLN-04 keyboard, 32 keys, frozen history and print HTML checked. Refresh failure and partial batches have isolated browser coverage. Clinical validation pending.|
|F27|IN_PROGRESS · SEC-04 Examination and Dashboard diagnostic sweep in linked evidence, local routing scope only.|

## Supplemental index

|IDs|State|Task anchors|Evidence boundary or gap|
|---|---|---|---|
|C01|IN_PROGRESS|BASE-01 BASE-06|Installed and recovery commits verified. Historical feedback incomplete|
|C02|INVESTIGATING|REL-01|[Coordination rules](../AGENTS.md) updated, AGY live invocation unverified|
|C03|BLOCKED|UX-01|Representative bilingual operator trials outstanding|
|C04|IN_PROGRESS|FIN-01 FIN-03 FIN-13|Posting and reversal replay, native balances, account history, exact reports and checkout guards passed. Combined checkout stays off.|
|C05|IN_PROGRESS|PERF-01 PERF-02|Paired browser and HTTP records above. Real hardware, delivery conditions and full workflow timing outstanding.|
|C06|IN_PROGRESS|ENG-03|EN/AR activation and support review paths, saved choices and opt-out verified offline. Live channel and pilot unverified|
|C07|IN_PROGRESS|ENG-06|Authenticated linking, signed intake, quota, recovery and synthetic receipts verified above. Approved identity source and live delivery gated|
|C08|IN_PROGRESS|SEC-02 SEC-07|Print and file controls only, full boundary matrix open|
|C09|IN_PROGRESS|BASE-02|Installed tree count and measured delta above. Full ownership and retention review incomplete|
|C10|IN_PROGRESS|REL-03|PR 30 preserved both histories on main, installed tree verified|
|C11|IN_PROGRESS|BASE-01|One worktree and one remote branch, verified restore teardown, recovery evidence retained|
|C12|IN_PROGRESS|QA-06|Independent source and release evidence checks passed for this release. Full product acceptance remains open|
|J01 J02|IN_PROGRESS|SEC-05 ADM-04|Signed-in access and switching slices, reset and isolation matrix incomplete|
|J03|VERIFIED|OPS-05 OPS-06 COM-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · First no-login doctor and sole room, saved hours and confirmed first booking.|
|J04|VERIFIED|OPS-02 OPS-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Room retirement preserved history. Parallel capacity verified with four doctors and rooms.|
|J05|VERIFIED|PAT-01 PAT-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · English and Arabic search, shared phone and retained booking. Browser save responses simulated.|
|J06|VERIFIED|OPS-02 OPS-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Three scripted decisions after slot selection. Saved resource and duration matched the reopened calendar.|
|J07|VERIFIED|OPS-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Doctor and room contention, adjacency and one winner. Stale slot feedback used intercepted responses.|
|J08|VERIFIED|OPS-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Scheduled date and entry audit stayed distinct. No stale confirmation, charge or visit completion.|
|J09|VERIFIED|OPS-04 OPS-10|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Revisions and original evidence survived refusal, replay and calendar reload.|
|J10|VERIFIED|OPS-08 ENG-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Cancelled and missed visits rebooked once. Walk-in used same-day patient booking.|
|J11|VERIFIED|OPS-01 OPS-09|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · One appointment editor progressed through the stages. Separate checks enforced role boundaries.|
|J12|VERIFIED|OPS-06 SEC-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Login suspension kept bookability. Departure removed eligibility and retained history.|
|J13|VERIFIED|PAT-03 PAT-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Clinician changed contact details without changing history or seeing restricted finance.|
|J14|VERIFIED|CLN-01 CLN-02 CLN-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Booking, draft, signature, correction, original hash and bilingual print reconciled.|
|J15|VERIFIED|CLN-01 CLN-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · New visit-free records required an eligible doctor distinct from creator identity.|
|J16|IN_PROGRESS|CLN-04 PERF-04|Keyboard chart recovery and simulated interruptions passed. Clinical orientation, surfaces and physical print review remain open.|
|J17|VERIFIED|CLN-05 CLN-06 CLN-11 INV-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · One procedure, reasoned correction, stock and charge through completion replay. Separate start-now coverage.|
|J18|VERIFIED|CLN-09 ENG-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Staff consent preserved signed content through retry and recovery. Kiosk covered separately by J33.|
|J19|VERIFIED|PAT-06 SEC-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · PNG and PDF upload, preview, failure recovery, private download and tenant refusal.|
|J20|VERIFIED|OPS-09 FIN-04 FIN-13|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · No-charge and seeded invoice checkout reconciled. Posting tested separately. Combined flow stays off.|
|J21|VERIFIED|FIN-01 FIN-02 FIN-03 FIN-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Two partial receipts, separate accounts and 24.46 ILS remaining on screen and print.|
|J22|VERIFIED|FIN-03 FIN-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Payment contention and reversal evidence reconciled to the cent. Changed retry terms denied.|
|J23|VERIFIED|FIN-06|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Full and filtered statements agreed across paging, print and CSV, including unknowns and current actions.|
|J24|VERIFIED|FIN-07 FIN-08 OPS-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · ILS and USD salaries stayed separate from shares. Paid, unpaid and guest histories matched.|
|J25|VERIFIED|FIN-07 INV-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Stock, bill, cash, supplier and 14 ILS unpaid reconciled without duplicate expense.|
|J26|VERIFIED|FIN-09 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Three dated treasury views matched both transfer legs and external movements.|
|J27|VERIFIED|INV-01 INV-02 INV-03 INV-04 INV-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Movement balances, expiry, shortages, race, rollback and preferred reorder reconciled.|
|J28|VERIFIED|FIN-05 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Five dated figures, recorded currencies and export permission verified against independent expectations.|
|J29 J30 J31|IN_PROGRESS|ADM-01 ADM-03 ADM-05|Role edits, settings and platform entry only|
|J32|IN_PROGRESS|ENG-03|Synthetic only, live activation separate|
|J33 J34|IN_PROGRESS|ENG-04 API-01|Kiosk and API boundary checks, client matrix incomplete|
|J35|BLOCKED|MOB-01|Physical network interruption trial missing|
|J36|IN_PROGRESS|COM-02|Synthetic patient preview, rejection and operator reconciliation tested. Full history, provenance and rollback unverified.|
|J37|IN_PROGRESS|BASE-03|Isolated CSV file and replay checks passed, production delivery pending|
|J38|VERIFIED|REL-01 REL-02 REL-03 QA-05|5b69670e66b9287d8d977738744dfb45576346ed · [Recovery and evidence](PROJECT_STATE.md#recovery-and-evidence) · December 19 release only. Private restore, exact trees, schema and 30 asset URLs checked.|
|J39|IN_PROGRESS|PERF-01 PERF-05 PERF-07|Twenty HTML routes, paired patient work and stock measurements above. Remaining save-to-confirm, physical and human timings outstanding.|
|J40|INVESTIGATING|COM-04|Supported demo and public claims unverified|
