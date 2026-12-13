# Work program

## Reviewed release candidate — December 13, 2026

GitHub default and release branch `release/production-20261017` verified at `cf29f887`. Only documentation differs from the installed [baseline](PROJECT_STATE.md) at `bc28dca5`. The Owner approved integration and a source-only release after recovery checks. No migration, feature activation or clinic transition is included.

## Issue 29 verification

Reviewed all 38 comments through the [filled-control clarification](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7658985710), including the [workflow review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654264793) and [owner follow-up](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654571494). Applied WAI guidance on [focus when switching panels](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/) and [combobox keyboard selection](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/).

- **Scheduling.** Hours shows booking policy and resource readiness. Add doctor uses assignable doctor roles, preselects an unambiguous standard role and returns to Hours. In a private legacy fixture, confirmed quota denial and safe form recovery, saved a doctor and two rooms, reviewed two upcoming exceptions with reasons and verified all three prior appointments kept their dates and null assignments. New EN/AR bookings persisted the chosen doctor and rooms. No live clinic was tested.
- **Navigation and lists.** Reproduced a report tab jump from 278 to 722 px. Verified stable scrolled switches, intentional drill-down, Back and a deep link. Checked clinical and Finance actions, 100-row defaults, searchable rooms, suppliers and treatments, Arabic procedure labels and localized save notices. Treatment identifiers and stored names are unchanged.
- **Finance.** Statements use the scoped account reader for browse, full-name search and selection. Tested over 100 patients, Arabic names, no match, Escape, supplier selection with dates, role denial and same-name clinic isolation. Screen showed 100 rows. Print and CSV contained all 1,200 fixture invoices, the screen and print showed 12,200 ILS, and three CSV digests matched before and after the reader change. Full-history actions reuse posted positions. Historical views still distinguish current settlement availability.
- **Measurements.** Five warmed local HTTP requests per route, same synthetic ledger. Patient Finance went from 3,215,084 to 945,167 bytes and median 246 to 113 ms. Statement medians were 90–109 ms before and 73 ms in the final run. These are local samples. Patient Finance now renders only the selected 100 rows and preserves page and sort on return. Full balances, positions and events still require whole-account processing. No bounded SQL or production latency claim.
- **Shared controls.** Reviewed the rendered Arabic Hours and Treatments screens. Replaced inset button strokes with sage fills, removed a white-on-white dashboard override and restored actual field boundaries. Verified keyboard focus and hover. Stitch supplied a forest palette reference. Mobbin was unavailable.
- **Independent review.** Fixed stale account actions and provider currency, keyboard paging and retry, Arabic treatment search, single-level patient tabs and ledger search on return. Rechecked an Arabic page-two return, a deferred ledger switch at 390 px and a ledger under 100 rows. Preserved scoped authorization and the internal return-path sanitizer.

**Evidence.** Synthetic preflight passed. All 39 routes passed in English and Arabic at 390, 768 and 1280 px. Seven workflows per combination included interaction checks. Verified keyboard retry after a failed lookup and inspected recorded desktop, tablet and phone screens. The isolated server shut down cleanly. The [rendered checks](../tests/regression/StudioWorkflowBrowser.js) cover contrast, icons, layout, list sizes and navigation. [Interaction checks](../tests/regression/StudioInteractionBrowser.js) exercise report and patient tabs, the statement picker, clinical and invoice actions and doctor creation from Hours. Separate checks exercised staff, doctor, patient-only, Finance reader and Settings reader access. Passed 361 canonical tests with 4,783 assertions, eight JS suites, 38 isolated SQL/HTTP tests with 660 assertions, localization, lint, guardrails and diff checks.

**Next bounded task.** Complete the candidate-bound recovery rehearsal and release checks in the [runbook](OPERATIONS_RUNBOOK.md#controlled-production-release). Physical touch and assistive technology, every role and theme combination, full human language review and external messaging remain unverified.

## Separate clinic readiness

Last recorded legacy-mode checks, **not refreshed during closure**. Recheck real resources and upcoming visits under the appropriate tenant before any separately authorized transition.

| Clinic | Last observed blockers |
| --- | --- |
| 19 | No eligible doctor or room. No future visits at review. No eligible linked visit for the live amendment check. |
| 21 | No eligible doctor or room. Operator lacked membership. No future visits at review. |
| 26 | Three eligible doctors, no room. Two future visits lacked doctor and room IDs. Operator lacked membership. |

Do not fabricate staff, assign visits by inference, grant memberships or bypass conflict review. Preserve evidence for old bookings.

## Verification and cleanup

Follow [isolated setup](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules) and verify target ownership before any reuse. Preserve release proofs and unique work. [Project state](PROJECT_STATE.md) records the installed source and recovery baseline.
