# Work program

## December 13 replacement — in progress

[Owner direction](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669367466) and [dependency review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669415120) supersede earlier modes. Installed baseline remains [8db5e01c](PROJECT_STATE.md). Owner authorized integration and controlled migration and release after verification, including disabled logins with active qualified memberships on the roster.

| Dependency | Required evidence before release |
| --- | --- |
| Identity → clinical and financial records | Preserve existing clinic/user keys, roles, quotas and disabled actor denial. Rehearse a credential-free doctor, explicit employee association, unrelated same-name people, duplicate/foreign denial and termination. |
| Clinic hours + active rooms + qualified membership → effective schedule | Web, API, advice, dayboard, amendments and reminders agree. Check simultaneous resource conflicts and old partially assigned visits against actual concurrent capacity. Preserve existing snapshots and audit. |
| Verified booking → actual clinician → doctor workspace | Create an unbilled treatment as a different actor, verify clinician independently of compensation, preserve signatures, exercise scoped source links and restricted access. |
| Treatment → usage + stock → billing + receipts → reporting | Reconcile dated charge, inventory, noncash cost, provider share, salary, supplier balance and settlement without duplicate recognition. |
| Schema → existing clinics → release | Rehearse on an owned synthetic copy, compare before/after records, authorization, API behavior and browser flows in both languages at three widths. Require fresh recovery proof and migration-specific release gates. Never infer resources or alter production before readiness. |

## Candidate evidence

- Owner chose manager-led setup before each clinic’s first new booking. Read-only preflight found one active room in clinic 19 and two doctors in clinic 26. Clinic 21 needs both. No upcoming incomplete original bookings or amendments were found. Verified missing-resource actions, restricted presenter, linked visit access and recovery on a synthetic clinic. No production configuration changes.

- Reviewed all 42 Issue 29 comments through the December 13 dependency review. Removed the policy switch, personal availability editor and manual booking inputs. Kept role and tenant checks independent from login. Three pending migrations cover credential-free people, clinical attribution and payroll links.
- Exercised a synthetic clinic with a manager and a different doctor without credentials. Verified persisted booking, unbilled treatment, prescription, examination and employee link. Tested an explicit clinician override, stale selection, linked-patient isolation, proof replay and audit rollback.
- Verified the same treatment consumed two of five items at 8 ILS each, recorded 16 ILS noncash cost, billed 100 ILS and settled the patient and 20 ILS provider share once despite retries. Separate tests cover salary, supplier bill and settlement histories.
- Browser sweep covered 35 routes in EN/AR at 390, 820 and 1440 px with 48 workflow interactions. Rechecked affected pages after retiring manual columns. Confirmed same-doctor and same-room conflicts, adjacent slots and parallel availability at all six combinations. Checked doctor tab returns, clinical print labels and restricted edit access.
- Five warmed local requests per route gave medians of 27.9 ms for booking, 34.2 ms for advice, 31.3–38.9 ms for doctor tabs, 78.2 ms for the statement and 113.5 ms for patient Finance. These synthetic HTTP measurements exclude rendering and production latency.

- Final independent source review found no remaining blockers in setup, linked clinical records or the three migrations. Rehearsed the controlled operator on an owned synthetic copy with 16,415 original rows. Verified both migration entry and reentry, 98 to 99 tables, 88 to 91 history rows, unchanged original data, no inferred assignments, clean shutdown and separate partial-schema refusal.
- Passed 361 canonical tests with 4,845 assertions, JS suites, 43 focused tests, 18 contract tests and eight isolated SQL/HTTP groups covering identity, finance, booking, handoff, impact, amendments, signatures and clinical billing. Guardrails, lint, routes and diff checks passed. Production still requires its own checkpoint, restore, scoped expansion and gated postflight.

## Prior release evidence

Previously reviewed 38 comments through the [filled-control clarification](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7658985710), including the [workflow review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654264793) and [owner follow-up](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654571494). Applied WAI guidance on [focus when switching panels](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/) and [combobox keyboard selection](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/).

- **Scheduling.** Hours shows booking policy and resource readiness. Add doctor uses assignable doctor roles, preselects an unambiguous standard role and returns to Hours. In a private legacy fixture, confirmed quota denial and safe form recovery, saved a doctor and two rooms, reviewed two upcoming exceptions with reasons and verified all three prior appointments kept their dates and null assignments. New EN/AR bookings persisted the chosen doctor and rooms. No live clinic was tested.
- **Navigation and lists.** Reproduced a report tab jump from 278 to 722 px. Verified stable scrolled switches, intentional drill-down, Back and a deep link. Checked clinical and Finance actions, 100-row defaults, searchable rooms, suppliers and treatments, Arabic procedure labels and localized save notices. Treatment identifiers and stored names are unchanged.
- **Finance.** Statements use the scoped account reader for browse, full-name search and selection. Tested over 100 patients, Arabic names, no match, Escape, supplier selection with dates, role denial and same-name clinic isolation. Screen showed 100 rows. Print and CSV contained all 1,200 fixture invoices, the screen and print showed 12,200 ILS, and three CSV digests matched before and after the reader change. Full-history actions reuse posted positions. Historical views still distinguish current settlement availability.
- **Measurements.** Five warmed local HTTP requests per route, same synthetic ledger. Patient Finance went from 3,215,084 to 945,167 bytes and median 246 to 113 ms. Statement medians were 90–109 ms before and 73 ms in the final run. These are local samples. Patient Finance now renders only the selected 100 rows and preserves page and sort on return. Full balances, positions and events still require whole-account processing. No bounded SQL or production latency claim.
- **Shared controls.** Reviewed the rendered Arabic Hours and Treatments screens. Replaced inset button strokes with sage fills, removed a white-on-white dashboard override and restored actual field boundaries. Verified keyboard focus and hover. Stitch supplied a forest palette reference. Mobbin was unavailable.
- **Independent review.** Fixed stale account actions and provider currency, keyboard paging and retry, Arabic treatment search, single-level patient tabs and ledger search on return. Rechecked an Arabic page-two return, a deferred ledger switch at 390 px and a ledger under 100 rows. Preserved scoped authorization and the internal return-path sanitizer.

**Evidence.** Synthetic preflight passed. All 39 routes passed in English and Arabic at 390, 768 and 1280 px. Seven workflows per combination included interaction checks. Verified keyboard retry after a failed lookup and inspected recorded desktop, tablet and phone screens. The isolated server shut down cleanly. The [rendered checks](../tests/regression/StudioWorkflowBrowser.js) cover contrast, icons, layout, list sizes and navigation. [Interaction checks](../tests/regression/StudioInteractionBrowser.js) exercise report and patient tabs, the statement picker, clinical and invoice actions and doctor creation from Hours. Separate checks exercised staff, doctor, patient-only, Finance reader and Settings reader access. Passed 361 canonical tests with 4,783 assertions, eight JS suites, 38 isolated SQL/HTTP tests with 660 assertions, localization, lint, guardrails and diff checks.

**Prior limitations.** Verify physical touch and assistive technology with a clinic operator. The synthetic browser checks sample common routes and permissions. They do not establish every role and theme combination, full human translation review or external message delivery. Whole-account reads remain a scaling consideration.

## Separate clinic readiness

December 13 read-only Hostinger check at installed `8db5e01c` confirmed 73 tables, 84 migrations and no amendments. No active clinic had an upcoming unresolved booking. All require setup before new bookings under the candidate.

| Clinic | Qualified doctors | Active rooms |
| --- | ---: | ---: |
| 19 | 0 | 1 |
| 21 | 0 | 0 |
| 26 | 2 | 0 |

Do not fabricate staff, assign visits by inference, grant memberships or bypass conflict review. Preserve evidence for old bookings.

## Verification and cleanup

Follow [isolated setup](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules) and verify target ownership before any reuse. Preserve release proofs and unique work. [Project state](PROJECT_STATE.md) records the installed source and recovery baseline.
