# Work program

## Revision B · December 17

[Owner brief](DENTA_MASTER_WORK_PROGRAM_REVISED.md) is the fixed acceptance reference. Update status only here. Sections 10–13 refine the tasks, with §12.2 controlling scope. Preserve the December 13 decisions below. The owner requested Bassam Codex specialist review, one implementation writer, verification, cleanup and a controlled release. No deployment, migration, activation or removal of recovery material in discovery.

All 136 IDs (42 P0, 79 P1, 14 P2, 1 P3) and F01–F27 are OPEN unless listed below. Coverage includes BASE-01–07, SEC-01–10, UX-01–10, OPS-01–10, PAT-01–07, CLN-01–11, FIN-01–14, INV-01–06, ADM-01–10, API-01–05, MOB-01–03, ENG-01–06, PERF-01–10, DX-01–09, REL-01–06, COM-01–06, QA-01–06.

- BASE-01/02/03, REL-01, QA-01 · IN_PROGRESS. Clean single checkout and remote default release matched `dbc136b2aaa2d101c7464c2c000771da3b313e0d`, tree `639af2f5`. Only three documentation files differ from the recorded installation `f475a10b`. Historical main has unique rights history. Local private census reconciled 2,155 tracked blobs including 653 upstream files and legacy Boot_temp.php. Classification does not certify content review. Baseline CLI resolved 554 route rows. Isolated copy of the stopped synthetic December 13 profile passed repository check-only on loopback 3307. Its 88 migration rows differ from 87 recorded on Hostinger. No live parity claim.
- SEC-02 / F01 · IN_PROGRESS. Bassam route review confirmed three global GET mutations and a conflicting tenant dispatch. Local `5101d1ce` removed the tenant dispatch and uses POST with global authorization, CSRF and origin checks for the three platform operations. Setup and status remain GET. 553 resolved rows. Setup now runs through the platform locale resolver. Sandboxed Chromium on the synthetic copy verified EN 1440 and AR RTL 390, cancel, GET/HEAD denial (404), missing CSRF and cross-origin denial (403 for three platform routes), unchanged full RBAC hashes on denial, authorized sync and init (303) and unchanged user assignments. Sync added four role grants. Remaining work includes restricted-role tests and related GET side effects.
- SEC-01 / F05 · IN_PROGRESS. Local `f3031454` upgraded the bundled runtime to CI 4.7.7. Prior isolated logs show 365 tests / 4,864 assertions and API 44 / 178 passing. Release environment compatibility and migration history reconciliation remain open.
- ADM / F24–25 · IN_PROGRESS. Tenant backup actions remain denied. EN/AR help directs recovery requests to support. Removed sample identity fallbacks and omitted missing contact fields from five print views. Isolated containment recheck passed 13 / 109 and print component 2 / 20. Verify first-run booking, complete rendered documents and the support handoff before acceptance.
- FIN-01 / F04 · IN_PROGRESS. Reproduced binary 0.30 − 0.10 below 0.20 and 25,000 × 3.0000004 posting 75,000.01 despite six-place replay identity. Linked refund and void now subtract cents. Single settlement normalizes FX before conversion. Bassam recheck identified checkout rounding drift. Local `9bf5ab58` uses FinanceModel totals across four web document forms and guards expense status sync. RoleBoundaryTest and FinanceSettlementInputGuardTest passed 17 tests / 101 assertions. Five guarded FinanceSalaryWorkflowHttpTest cases passed 61 assertions including persistence of 1.04 × 3.60 + 10% tax as 3.74 + 0.37, a matching 4.11 receipt, zero due and salary replay. SaaS guardrails passed after updating only the positions of six unchanged queries. [Issue 29 follow-up](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7680165441) led to a settled salary label in EN/AR. Local `b91d31b3` aligns conversion and tax previews with posting scales. Prior JS log records five passing checks. Verify stored results and replay. Bassam finance review also flagged competing document totals, historical currency, API rate checks and unbounded statements (F03).
- UX-01 / F14 · BLOCKED for real-person acceptance pending consented operator sessions and physical devices. Automated checks are separate.
- DX-08 / REL-01 · IN_PROGRESS. Seven stopped December 12 performance fixture data directories retired after checking ownership, process handles, shutdown records, references, schema directories and marker files. Full per-file digest and mode comparisons passed against private archives in `~/.denta-local-synthetic-preservation-20261217/`. Net data allocation reduction 1,087,242,240 bytes before manifests. Three incomplete shutdown records and the profile donor remain untouched.

Next, measure F18 lookup and check shared-device isolation, then compare migration history and continue FIN-01/02. Preserve installed recovery assets and prove archive integrity before retiring stopped test data.

## December 13 doctor workflow — [released and verified](PROJECT_STATE.md)

[Owner direction](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669367466), [dependency review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669415120) and [follow-up](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7675012383). Retain one calendar. Owner authorized commit, push and source-only deployment after verification. No schema, feature or clinic configuration changes.

- Verified optional login at creation and later, local name correction, real sign-in and denial after suspension with roster retained. Shared and privileged identities remain protected.
- Created standalone examinations, treatments and prescriptions. Checked doctor tabs, attribution corrections, visit evidence, billed and signed protections. Created a salary record from the profile and recorded 800 ILS with 250 paid and 550 due. Isolated tests reconciled that salary alongside a separate paid 20 ILS share.
- Passed 361 canonical tests, JS checks and 57 isolated SQL/HTTP tests across identity, salary, clinical billing, handoff, signatures and scheduling. Browser sweep covered 17 routes in EN/AR at 390, 820 and 1440 px (102 renders, 42 interactions). Five warm synthetic HTTP requests per route gave medians of 38.9–45.0 ms for doctor tabs, 27.7 ms for booking and 76.4 ms for the patient statement. These exclude browser rendering and production latency.

Browser coverage sampled workflows and permissions. Physical touch and assistive technology still need clinic-operator feedback. [Rendered checks](../tests/regression/StudioWorkflowBrowser.js) and [interaction checks](../tests/regression/StudioInteractionBrowser.js) remain reusable.

## Separate clinic readiness

At the earlier 3518093f cutover, no clinic had an upcoming unresolved booking. Each manager completes only the missing resources before the next new booking. Existing visits remain accessible. The live operator check offered the missing doctor action and preserved the existing room. Recheck current resources before relying on these counts.

| Clinic | Qualified doctors | Active rooms |
| --- | ---: | ---: |
| 19 | 0 | 1 |
| 21 | 0 | 0 |
| 26 | 2 | 0 |

Do not fabricate staff, assign visits by inference, grant memberships or bypass conflict review. Preserve evidence for old bookings.

## Verification and cleanup

Follow [isolated setup](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules) and verify target ownership before any reuse. Preserve release proofs and unique work. [Project state](PROJECT_STATE.md) records the installed source and recovery baseline.
