# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) contains the full acceptance brief and the earlier task appendix. [Installed state](PROJECT_STATE.md) and the [runbook](OPERATIONS_RUNBOOK.md) govern releases. See the [dated evidence](https://github.com/Bassamalsaqqa/dental-saas/blob/34745821fb3e9e921345bc422f6cad1038067879/docs/WORK_PROGRAM.md) for reproductions, test commands, measurements, historical decisions and handoffs.

## Release status

[December 18 release](PROJECT_STATE.md) is live in normal operation. GitHub defaults to `main`. The source-only deployment preserved both histories, data, schema and feature settings. The next verification is the isolated clean bootstrap for issue 29.

- **Clinic isolation.** Direct settings reads now check the active clinic before using cached settings. Fresh models avoid carrying global scope into tenant reads. The direct-read regression failed before the fix. The clinic context probe and 72 synthetic booking and document renders passed. Authenticated switching remains open.
- **Reception and clinical workflows.** Bilingual browser fixtures cover Today, registration during booking, stock selection, long history navigation and chart display. Independent clinical mapping, physical device and representative operator acceptance remain open.
- **Finance.** Both CSV purposes require explicit report and export grants at each admission. The isolated CSV run passed 3 tests and 3,781 assertions. The original finance presenter boundary still fails after historical controller changes. Preserve its pin pending successor evidence.
- **Messaging.** [WhatsApp status and pilot checklist](WHATSAPP_CURRENT_STATE.md) cover patient withdrawals, rolling limits, offline staff commands and three staged definitions. Neither staff storage nor provider-call history is certified on production. Keep live activation gated.
- **Verification.** Run `python3 -B scripts/verify_milestone.py --details` to reconcile the 136 tasks, 27 findings, 40 journeys and 12 controls. Use `--files` for the Git index. Counts establish coverage of the register only.

## Issue 29 verification

[Developer sandbox #29](https://github.com/Bassamalsaqqa/dental-saas/issues/29) remains open. The focused offline checks passed 17 tests and 62 assertions. The provider-call definition now sits alongside the staff definitions outside automatic discovery. All 90 hashes match the unchanged manifest. The ordinary migration tree matches installed source. Focused manifest, pinned source and outbound checks passed 13 tests and 137 assertions. Clean bootstrap and live schema compatibility remain unverified.

## Task index

Each ID has one primary disposition. **I** means OPEN with inventory only, including adjacent work without task-level proof. **S** means INVESTIGATING from source or records. **E** means IN_PROGRESS with bounded checks in the linked evidence. **H** means BLOCKED on people or physical devices. **G** means OPEN behind a separate operational or activation gate. Unsupported capabilities stay open for decisions. Individual checks do not establish whole-task acceptance. Priorities follow the brief (42 P0, 79 P1, 14 P2, one P3).

|Area|E|S|I|H / G|Evidence or outstanding scope|
|---|---|---|---|---|---|
|Baseline|BASE-03|BASE-01 BASE-02 BASE-04|BASE-05 BASE-06 BASE-07| |Census in linked evidence, dictionary and customer evidence open|
|Boundaries|SEC-01 SEC-02 SEC-03 SEC-04 SEC-05 SEC-06 SEC-07 SEC-08 SEC-09| |SEC-10| |Framework, confirmations, subscription, diagnostics limited kiosk abuse controls and clinical file references|
|Experience|UX-02 UX-03 UX-04 UX-05 UX-06 UX-07 UX-08 UX-09 UX-10| | |H UX-01|Locale parity, Studio search, session picker, report paging, movement ledger, drawer recovery and print|
|Clinic|OPS-02 OPS-04 OPS-06 OPS-07| |OPS-01 OPS-03 OPS-05 OPS-08 OPS-09 OPS-10| |Scheduling replay, DoctorIdentityWorkflow and doctor workspace|
|Patients|PAT-03 PAT-04| |PAT-01 PAT-02 PAT-05 PAT-06 PAT-07| |History oracle and deletion locks at c78a03f5|
|Clinical|CLN-01 CLN-03 CLN-04 CLN-07 CLN-09| |CLN-02 CLN-05 CLN-06 CLN-08 CLN-10 CLN-11| |Handoff, addenda, chart print, expiry, signed consent|
|Money|FIN-01 FIN-02 FIN-03 FIN-04 FIN-05 FIN-06 FIN-07 FIN-08| |FIN-09 FIN-10 FIN-11 FIN-12 FIN-14|G FIN-13|FX, charge edits, voids, dated statements, expenses and payout parity|
|Stock|INV-02 INV-03| |INV-01 INV-04 INV-05 INV-06| |Movement provenance and clinical usage writes|
|Administration|ADM-01 ADM-02 ADM-03 ADM-04 ADM-05 ADM-06 ADM-07| |ADM-08 ADM-09 ADM-10| |Named permissions, settings help, switching, global role and subscription checks|
|Interfaces|API-01 API-02| |API-03 API-04 API-05| |Bearer and session subscription tests, AppApiPatients|
|Mobile| | |MOB-02 MOB-03|H MOB-01|Real network interruption and client strategy open|
|Engagement|ENG-04 ENG-06| |ENG-01 ENG-02 ENG-05|G ENG-03|Supervised kiosk, see C07 for revised assistant scope|
|Performance|PERF-01 PERF-02 PERF-03 PERF-04 PERF-05 PERF-06 PERF-07 PERF-08| |PERF-09 PERF-10| |HTTP samples, chart exports, local asset versions and menu key handling|
|Engineering|DX-03| |DX-01 DX-02 DX-04 DX-05 DX-06 DX-07 DX-08 DX-09| |CLI diagnostic containment only|
|Operations|REL-01 REL-02 REL-03| |REL-04 REL-05 REL-06| |December 18 restore, source release and HTTP checks|
|Market| | |COM-01 COM-02 COM-03 COM-04 COM-05 COM-06| |Scope decisions in §12.2, no market validation|
|Quality|QA-01 QA-02 QA-03 QA-05| |QA-06|H QA-04|Selected replay and independent review only, final preservation open|

## Finding index

|Finding|Disposition and evidence boundary|
|---|---|
|F01|E · SEC-02 global POST conversion at 5101d1ce, remaining GET/HEAD map open.|
|F02|E · PERF-02 legacy imports removed at cf2d4c0c. December 18 gates checked offline on legacy layouts and visit-linked prescriptions. Full waterfall open.|
|F03|E · FIN-06 statement batches at 4de4ea33 and follow-ups, full-history scaling open.|
|F04|E · FIN-01 decimal cases and December 17 Owner precision decision, preserve historical rates.|
|F05|E · SEC-01 CI 4.7.7 at f3031454, release compatibility open.|
|F06|E · PERF-03 offline shell and icon budgets in linked evidence. Remote fonts, full routes and DX-03 remain open.|
|F07|I · DX-02 Finance, Patient and layouts need tested extraction boundaries.|
|F08|E · SEC-04 CLI gates and local 404 checks, host rules unresolved.|
|F09|E · PERF-08 content versions at 1bf5b7c9, candidate CDN parity gated.|
|F10|I · FIN-10–12 allocation, reconciliation and insurance gaps in [finance state](FINANCE_CURRENT_STATE.md) lack accepted support.|
|F11|I · CLN-06/08/10 correction, expanded chart and referral gaps in [clinical state](CLINICAL_CURRENT_STATE.md) remain open.|
|F12|I · API-03 [session contract](APP_API_CONTRACT.md) and compiled client need supported-consumer evidence. No Android assumption.|
|F13|E · QA-01/02 scoped manifests in linked evidence, no full-suite inference.|
|F14|H · UX-01 consented Arabic-first and low-confidence operators, physical touch and assistive technology outstanding.|
|F15|G · ENG-03 synthetic confirmation and invoice checks in linked evidence. Live transport status and monitored pilot pending.|
|F16|E · PAT-03 matched history and limits in linked evidence.|
|F17|E · PERF-05 mixed directory and read parity in linked evidence.|
|F18|E · ENG-04 exact phone, shared selection and consent at c979b3ac, large-registry cost open.|
|F19|E · UX-04 full-page validation recovery covered offline. CLN-05 stock bounds, clinical policy and persisted retry open.|
|F20|E · PERF-05 detail hydration removed with offline parity. Picker scale and SQL measurements open.|
|F21|E · PAT-01/02 registration recovery covered offline. Observed friction and duplicate checks open.|
|F22|E · OPS-01 responsive list and keyboard checks in linked evidence. Transition and persisted return work open.|
|F23|E · PAT-01 permission and intent presentation covered above. Failed booking recovery open.|
|F24|E · ADM-03 tenant backup denial and support guidance at be9882f7.|
|F25|E · ADM-03 fallback removal at be9882f7. Offline booking and print coverage in linked evidence. Browser and messaging verification open.|
|F26|E · CLN-04 offline keyboard entry, localized tooth identity and disabled bulk controls in linked evidence. Synthetic 32-key display parity passed including frozen history and print HTML. Clinical and surface validation open.|
|F27|E · SEC-04 Examination and Dashboard diagnostic sweep in linked evidence, local routing scope only.|

## Supplemental index

|IDs|State|Task anchors|Evidence boundary or gap|
|---|---|---|---|
|C01|S|BASE-01 BASE-06|Baseline in linked evidence, historical review incomplete|
|C02|S|REL-01|[Coordination rules](../AGENTS.md) updated, AGY live invocation unverified|
|C03|H|UX-01|Representative bilingual operator trials outstanding|
|C04|E|FIN-01 FIN-03 FIN-13|Decimal and reversal slices only, checkout gated|
|C05|E|PERF-01 PERF-02|Historical timings only, current device baseline missing|
|C06|G|ENG-03|Clinic setup checked offline in linked evidence, live delivery and pilot unverified|
|C07|E|ENG-06|Offline shortcuts, synthetic enrollment and handoff only, durable identity and pilot outstanding|
|C08|E|SEC-02 SEC-07|Print and file controls only, full boundary matrix open|
|C09|S|BASE-02|Index census in linked evidence, ownership and retention unresolved|
|C10|E|REL-03|PR 30 preserved both histories on main, installed tree verified|
|C11|E|BASE-01|One worktree, restore teardown verified, retain recovery evidence|
|C12|G|QA-06|Candidate certification and independent acceptance outstanding|
|J01 J02|E|SEC-05 ADM-04|Signed-in access and switching slices, reset and isolation matrix incomplete|
|J03 J04 J06 J09 J11 J12|E|OPS-02 OPS-04 OPS-06|Scheduling replay and doctor eligibility only, complete setup and handoff pending|
|J05|I|PAT-01 PAT-02|Duplicate and registration flows outstanding|
|J07 J08 J10|I|OPS-02 OPS-08|Conflict and visit-state journey evidence incomplete|
|J13|E|PAT-03|Mixed history fixture only|
|J14 J15 J16|E|CLN-01 CLN-04|Attribution and chart slices, full entry and recovery open|
|J17|I|CLN-05|Treatment lifecycle proof missing|
|J18 J19|E|CLN-09 SEC-07|Contract print and upload checks only|
|J20|G|FIN-13|Combined checkout remains off|
|J21 J22 J23 J24 J25|E|FIN-03 FIN-06 FIN-07 FIN-08|Payment, void, statement, payout and expense slices, reconciliation incomplete|
|J26|I|FIN-09|Treasury journey unproven|
|J27|E|INV-02 INV-03|Movement and usage checks only|
|J28|I|FIN-14|Owner totals journey outstanding|
|J29 J30 J31|E|ADM-01 ADM-03 ADM-05|Role edits, settings and platform entry only|
|J32|G|ENG-03|Synthetic only, live activation separate|
|J33 J34|E|ENG-04 API-01|Kiosk and API boundary checks, client matrix incomplete|
|J35|H|MOB-01|Physical network interruption trial missing|
|J36|I|BASE-05|Import and migration replay outstanding|
|J37|E|BASE-03|Isolated CSV file and replay checks passed, production delivery pending|
|J38|E|REL-02 REL-03|Fresh restore, protected entry transition and HTTP checks passed|
|J39|E|PERF-01|Historical HTTP samples only|
|J40|I|COM-04|Supported demo and public claims unverified|
