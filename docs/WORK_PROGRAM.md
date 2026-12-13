# Work program

## December 13 release — verified

[Owner direction](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669367466) and [dependency review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7669415120) supersede earlier modes. Installed [3518093f](PROJECT_STATE.md). Owner authorized integration and controlled migration and release after verification, including disabled logins with active qualified memberships on the roster.

## Verification

- Reviewed all 42 Issue 29 comments through the December 13 dependency review. Removed the policy switch, personal availability editor and manual booking inputs. Kept role and tenant checks independent from login. Three installed migrations cover credential-free people, clinical attribution and payroll links.
- Exercised a synthetic clinic with a manager and a different doctor without credentials. Verified persisted booking, unbilled treatment, prescription, examination and employee link. Tested an explicit clinician override, stale selection, linked-patient isolation, proof replay and audit rollback.
- Verified the same treatment consumed two of five items at 8 ILS each, recorded 16 ILS noncash cost, billed 100 ILS and settled the patient and 20 ILS provider share once despite retries. Separate tests cover salary, supplier bill and settlement histories.
- Browser sweep covered 35 routes in EN/AR at 390, 820 and 1440 px with 48 workflow interactions. Rechecked affected pages after retiring manual columns. Confirmed same-doctor and same-room conflicts, adjacent slots and parallel availability at all six combinations. Checked doctor tab returns, clinical print labels and restricted edit access.
- Five warmed local requests per route gave medians of 27.9 ms for booking, 34.2 ms for advice, 31.3–38.9 ms for doctor tabs, 78.2 ms for the statement and 113.5 ms for patient Finance. These synthetic HTTP measurements exclude rendering and production latency.
- Final independent source review found no remaining blockers in setup, linked clinical records or the three migrations. Rehearsed the controlled operator on an owned synthetic copy with 16,415 original rows. Verified both migration entry and reentry, 98 to 99 tables, 88 to 91 history rows, unchanged original data, no inferred assignments, clean shutdown and separate partial-schema refusal.
- Passed 361 canonical tests with 4,845 assertions, JS suites, 43 focused tests, 18 contract tests and eight isolated SQL/HTTP groups covering identity, finance, booking, handoff, impact, amendments, signatures and clinical billing. Guardrails, lint, routes and diff checks passed. Production checkpoint, restore, controlled expansion, gated postflight and reopening passed. See [release evidence](PROJECT_STATE.md#recovery-and-evidence).

Browser coverage sampled workflows and permissions. Physical touch and assistive technology still need clinic-operator feedback. [Rendered checks](../tests/regression/StudioWorkflowBrowser.js) and [interaction checks](../tests/regression/StudioInteractionBrowser.js) remain reusable.

## Separate clinic readiness

At cutover, no clinic had an upcoming unresolved booking. Each manager completes only the missing resources before the next new booking. Existing visits remain accessible. The live operator check offered the missing doctor action and preserved the existing room. Recheck current resources before relying on these counts.

| Clinic | Qualified doctors | Active rooms |
| --- | ---: | ---: |
| 19 | 0 | 1 |
| 21 | 0 | 0 |
| 26 | 2 | 0 |

Do not fabricate staff, assign visits by inference, grant memberships or bypass conflict review. Preserve evidence for old bookings.

## Verification and cleanup

Follow [isolated setup](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules) and verify target ownership before any reuse. Preserve release proofs and unique work. [Project state](PROJECT_STATE.md) records the installed source and recovery baseline.
