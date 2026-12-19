# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) contains the full acceptance brief and the earlier task appendix. [Installed state](PROJECT_STATE.md) and the [runbook](OPERATIONS_RUNBOOK.md) govern releases. See the [dated evidence](https://github.com/Bassamalsaqqa/dental-saas/blob/34745821fb3e9e921345bc422f6cad1038067879/docs/WORK_PROGRAM.md) for reproductions, test commands, measurements, historical decisions and handoffs.

<a id="candidate-since-29d91adc"></a>

## Clinic workflows released in PR 32

[PR 32](https://github.com/Bassamalsaqqa/dental-saas/pull/32) started at `a58e321e` with 273 templates. At `67bd888f`, reviewers traced all 280, covering 93 clinical and patient files, 89 financial, stock and settings files and 98 shared, platform and access files. See the [test-by-test record at merge](https://github.com/Bassamalsaqqa/dental-saas/blob/d10afd1b2cef8c43ae1443edf703b31a16328044/docs/WORK_PROGRAM.md#verification-scope) for reproductions and limits.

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

- [Setup](../tests/unit/DoctorIdentityWorkflowTest.php) covered hours, a sole room and no-login doctor, language recovery, availability, saved calendars and retiring a booked room. [Parallel capacity](../tests/unit/PhaseBUpdatePreservationTest.php), [membership](../tests/unit/P0MembershipMutationReviewTest.php) and [stale advice](../tests/unit/PR3SameClinicSchedulingRaceTest.php) checked distinct identities and retained history.
- [Registration](../tests/unit/PatientRegistrationNavigationRouteTest.php) checked shared-phone review and both searches by Arabic name, partial English name and phone. [Scripted reception](../tests/regression/ReceptionOffline.cjs) took three decisions after a supplied slot with sole resources. Responses were simulated. Separate routes verified persistence. Wider phone formats and human timing remain open.
- [Ordinary visits](../tests/unit/Issue29PostCommitAndSlotAdviceTest.php) kept past and ongoing times separate from audit time. [Concurrent bookings](../tests/unit/PhaseBConcurrencyTest.php) had one winner. [Corrections](../tests/unit/AppointmentScheduleAmendmentSqlTest.php) preserved original records through replay. [Transitions](../tests/unit/AppointmentTransitionRoutingHttpTest.php) covered recovery, same-day booking and checkout with one editor. Role boundaries ran separately.

### Clinical evidence

- [Handoffs](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) and [prescriptions](../tests/unit/PrescriptionWorkflowTest.php) retained attribution, patient and visit across retries. The treatment regression reproduced a link to a reassigned examination and passed all 26 assertions after correction. A finance-restricted clinician updated contact details without changing history or seeing invoices.
- [Earlier narrative loss](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7865372989) was reproduced on unsigned notes. [Visit through addendum](../tests/unit/PatientWorkflowRoutingHttpTest.php) verified unchanged bytes after changed and cleared answers, signing authority, repeat refusal, original hash, correction and bilingual print after a rename. [Alerts](../tests/regression/ClinicalAlertsOffline.cjs) cleared on search and ignored stale results.
- One planned procedure reached acceptance, booking, queue removal, doctor correction and completion with one stock use and charge. Completion includes start. Replay preserved the ledger. [Separate roles](../tests/unit/FinanceSalaryWorkflowHttpTest.php) exercised immediate start. [Chart recovery](../tests/regression/ChartEntryOffline.cjs) distinguished saved changes from failed refreshes.
- [Staff signing](../tests/unit/ContractConsentWorkflowTest.php) checked viewer denial, blank ink, exact bytes, conflicting retries and journal recovery. [PNG/PDF checks](../tests/unit/ClinicalFileAuthorizationTest.php) covered multipart upload, lost confirmation, rollback, quota, private preview and download, and tenant denial. Physical kiosk and wider imaging acceptance remain open.

### Finance and stock evidence

- Checkout used no-charge visits and seeded invoices. [Actual posting](../tests/unit/FinanceSalaryWorkflowHttpTest.php) reconciled 123.45 ILS less 6.78, receipts of 37.89 cash and 54.32 by transfer, and 24.46 outstanding across both prints. A 0.30 receipt, −0.10 refund and −0.20 void netted zero. [Contending payments](../tests/unit/FinanceSettlementConcurrencyTest.php) verified one receipt, replay and stale refusal.
- Screen, print and CSV reconciled 502 documents and events, 3,514 ILS closing, USD filters and unknown units. One employee had 250 paid and 550 due in ILS, 62.50 USD due and a separate 20 ILS share paid. [Treasury](../tests/unit/ClinicTreasuryReconciliationTest.php) matched independent balances and five owner figures at three cutoffs. [Report checks](../tests/standalone/ReportWorkspace.php) enforced applied filters and separate financial and export grants.
- [Stock](../tests/unit/InventoryMovementLedgerTest.php) reconciled units, quantities, denial, shortage and rollback. Two withdrawals of two from five left one in the item and lot. Reorder changed only the preferred supplier draft. A 24 ILS bill less 10 paid left 14 in supplier history and statement. [Lot checks](../tests/standalone/InventoryBatchBalances.php) separated active expiry, uncertain allocation and history without re-costing.

### Workspace and performance

- [Signed-in reflow](../tests/regression/administrator/WorkspaceReflow.cjs) passed 360 checks across both languages at 1366, 768, 390 and 320 px, including doubled root text at 320. At 390 × 844 in Arabic, Receive payment moved from 1,138 to 252 px. The first action moved from 2,677 to 782 for finance, 2,146 to 730 for examination, 1,346 to 782 for treatment and 1,344 to 782 for prescription. WhatsApp **status** reached 381 px. These offsets exclude scrolling and do not prove physical usability.
- [Paired browser timings](../tests/regression/perf-http/README.md#signed-in-browser-comparison) at `f31d7616` used 3,120 observations. Median first-open times across four profiles fell from 471 to 267 ms for the directory and 366 to 291 for the timeline. Examination rose from 142 to 150 with fresh alert checks. [HTML timings](../tests/regression/perf-http/README.md#pr-32-follow-up) were nearly flat over 2,400 requests. With [100,000 stock movements](../tests/regression/perf-http/README.md#inventory-catalogue-and-alerts), catalogue and alert medians fell from 332 to 86 ms and 2,819 to 116 ms.
- [Registry extraction](../app/Views/components/studio_clinical_registry.php) reduced combined source from 22,472 to 14,742 bytes. All 48 normalized renders agreed. A 100-entry timeline fell from 1,999 to 600 descendants. Keep legacy consumers, public paths and pinned Tailwind.

### Communications and administration

[Isolated dispatch](../tests/regression/administrator/OfflineDispatchSql.php) checked signed intake, deferred authorization and 100 ILS physical cash versus 300 gross including card. [Clinic setup](../tests/regression/WhatsAppClinicSettings.cjs) covered saved choices, pause, opt-out and keyboard. Platform tests separated rejected drafts from readiness, allowed all switches off, required an explicit plan term and checked standing before clinic entry. [Staff activation](WHATSAPP_CURRENT_STATE.md#staff-assistant-pilot-checklist) still requires separate approval, verified identity, consent and observed delivery.

## Release status

[Project state](PROJECT_STATE.md) owns the installed commit, verification and checkpoint. PR 32 went live at `d10afd1b` on December 19. The 2,504 tracked files total 42,677,176 bytes, up from 2,439 files and 41,548,568 bytes at `5b69670e`. Changes cover 158 application paths, 39 public assets, 123 test paths, 14 documents and three scripts. Tests account for 919,632 of the 1,128,608 added bytes. The shared clinical registry shrank. The release changed source only. Staff messaging and combined checkout stayed disabled. No migration or historical rewrite ran. [Recovery after reopening](OPERATIONS_RUNBOOK.md#pr-32-source-recovery) must preserve earlier narratives and access to stored reports. The [previous register](https://github.com/Bassamalsaqqa/dental-saas/blob/5d7ebac97678b236c6fcc09e6dd1105caac7df23/docs/WORK_PROGRAM.md) retains the original release checks and intermediate measurements.

## Local verification of the release

Run `python3 -B scripts/verify_milestone.py --details` for the 136 tasks, 27 findings, 40 journeys and 12 controls. Use `--files` for the Git inventory. A valid index proves that the rows are accounted for. It cannot establish release readiness.

### December 19 checks

[Guarded database and workflow results](#verification-scope) apply to the application code in this release. The sandbox dry run previously identified 77 included and 13 excluded definitions for baseline mode. Only that baseline has physical bootstrap evidence. Keep all-source mode and staged definitions out of ordinary verification.

### Remaining product evidence

- **BASE-06/07, ENG-05, COM-02, REL-06.** The [earlier review](https://github.com/Bassamalsaqqa/dental-saas/blob/d10afd1b2cef8c43ae1443edf703b31a16328044/docs/WORK_PROGRAM.md#remaining-product-evidence) records reproductions and vendor descriptions. Frequency, competitive timings, portal demand, support terms and migration of consented patient records, balances and attachments remain unverified.
- **DX-02, PERF-09.** Establish parity before extracting Finance, Patient or the legacy layouts. CLI limits cannot establish web capacity. Cache headroom, cron ownership and concurrent load remain open.
- **DX-07.** Review covered nine Spark commands, three tenant jobs and 46 scripts. [Recording tests](../tests/standalone/NotificationCommands.php) covered 35 subprocess cases. Invalid clinic arguments now fail. Omission still selects all clinics. Authorize the full eligible backlog before dispatch. No live jobs or provider calls ran.

Next, observe an older Arabic-speaking manager handling a synthetic shared-phone family, a moved visit, check-in, partial payment, balance explanation and messaging status. Have a clinician check history, drafts, treatment, tooth orientation, surfaces, medicines and paper output. Repeat with an English speaker and separate cashier on real phones and workstations. Record time, help, wrong turns, identity or money errors and duplicate effects. Stop on serious error and retest coached tasks.

## Issue 29 verification

[Issue 29](https://github.com/Bassamalsaqqa/dental-saas/issues/29) closed after the [executor](../scripts/DeveloperSandboxExecutor.php) cleared stale column metadata and restored the missing roles constraint. Counts alone had missed 11 relationships. At `c8acde8b` eight stages verified 90 pinned sources, 77 applied migrations, 69 tables, 37 foreign keys including all 12 required clinic relationships, zero orphans, RBAC, settings, login, outbound lockdown and router isolation. Offline checks passed 40 tests and 171 assertions.

A separate role copy handled 30 requests including seven CSRF-protected submissions. Rejected switching preserved the clinic. Global transitions rotated sessions and retained audit events. Three API requests with cookies alone returned JSON 401. The `df39cd35` regression verified rotation after 301 seconds. Both listeners stopped and donor bytes remained unchanged. See the [bootstrap and ownership record](https://github.com/Bassamalsaqqa/dental-saas/blob/d10afd1b2cef8c43ae1443edf703b31a16328044/docs/WORK_PROGRAM.md#issue-29-verification). This trial excludes impersonation, all-source mode and live parity.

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
|Operations|REL-02 REL-04 REL-05|IN_PROGRESS|Verified restore and source release. Agree on recovery objectives and rehearse continuity and incident response.|
|Operations|REL-03|VERIFIED|d10afd1b2cef8c43ae1443edf703b31a16328044 · [Release checks](PROJECT_STATE.md#recovery-and-evidence) · Authorized source-only deployment. Preserved rows, schema, flags, protected files and original overlay. Verified page and CDN responses, API denial, recovery bundle, maintenance revocation and logout. No schema or activation authority.|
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
|F09|IN_PROGRESS · PERF-08. [Release checks](PROJECT_STATE.md#recovery-and-evidence) passed for 46 assets at 138 URLs after the site CDN refresh. Wider cache and old-page compatibility remain open.|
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
|C10|IN_PROGRESS|REL-03|PR 30 retained both histories. PR 32 merged with the approved tree, then shipped under maintenance. [Release record](PROJECT_STATE.md#recovery-and-evidence).|
|C11|IN_PROGRESS|BASE-01|One worktree, one remote branch and a local release pin alongside main. Six merged local branches and the remote review branch retired. Temporary restore data, operator cookies and duplicate checkouts removed. Recovery material and unique test evidence retained.|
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
|J38|VERIFIED|REL-01 REL-02 REL-03 QA-05|d10afd1b2cef8c43ae1443edf703b31a16328044 · [Recovery and evidence](PROJECT_STATE.md#recovery-and-evidence) · December 19 source release. Encrypted restore, teardown, exact live and recovery trees, 10,376 rows, 74 tables, 87 migration records, protected files, bilingual page markers and 138 asset URLs verified. No live rollback.|
|J39|IN_PROGRESS|PERF-01 PERF-05 PERF-07|Twenty HTML routes, paired patient work and stock measurements above. Remaining save-to-confirm, physical and human timings outstanding.|
|J40|INVESTIGATING|COM-04|Supported demo and public claims unverified|
