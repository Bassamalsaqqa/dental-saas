# Work program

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
