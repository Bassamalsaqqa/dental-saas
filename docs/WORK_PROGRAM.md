# Work program

## Handoff — December 12, 2026

The shared workflow release is live. Documentation and housekeeping are complete. No application change, deployment, migration, feature activation or clinic configuration action is in progress. Prior approvals covered completed work. Start a fresh thread with [AGENTS](../AGENTS.md), [PRODUCT](../PRODUCT.md), [PROJECT_STATE](PROJECT_STATE.md) and the relevant [contracts](START_HERE.md). Inspect branch, HEAD, working changes and untracked files before editing. Keep this as the only work register. The history at `20674994` retains detailed measurements, acceptance attribution and prior recovery paths.

## Open review — Issue 29

The [workflow review](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654264793) and [owner follow-up](https://github.com/Bassamalsaqqa/dental-saas/issues/29#issuecomment-7654571494) postdate the deployed changes. The reviewer examined source and evidence. These are outstanding findings, not a new implementation assignment.

| Priority | Finding and next acceptance check |
| --- | --- |
| P2, first bounded task | Finance Reports ordinary tab clicks call `selectPanel(true)` and scroll the destination in `studio-analysis.js`. Preserve viewport and focus when changing tabs. Test scrolled EN/AR pages, phone and desktop, shorter panels, deliberate drill-downs, back and deep links. |
| P2 | Statements have a separate search form and paged links. The requested account combobox remains missing. Reuse authorized browsing and search. Check a blank query, Arabic full name, matches beyond 100 accounts, selected identity, direct navigation and unchanged filters, print, CSV and totals. |
| Clinic setup | Hours → Add doctor opens generic user creation. Verify role selection, return to Hours, inherited availability, room creation, readiness and the first booking from a legacy clinic. Preserve existing visits and use only authorized assignments. No automatic clinic transition. |
| Performance | The statement screen slices rows **after** materializing positions and events. Measure a large account before changing the reader. Keep whole-account totals and exports independent of pagination. The explicit patient Finance tab also had a large payload. |
| Regression coverage | Keep [browser smoke checks](../tests/regression/StudioWorkflowBrowser.js). Add interaction checks with the next focused fix for scroll, icon visibility, computed contrast, row actions, actual selection, persistence and onboarding. Smoke permutations alone do not certify the product contract. |

## Separate clinic readiness

Last recorded legacy-mode checks, **not refreshed during closure**. Recheck real resources and upcoming visits under the appropriate tenant before any separately authorized transition.

| Clinic | Last observed blockers |
| --- | --- |
| 19 | No eligible doctor or room. No future visits at review. No eligible linked visit for the live amendment check. |
| 21 | No eligible doctor or room. Operator lacked membership. No future visits at review. |
| 26 | Three eligible doctors, no room. Two future visits lacked doctor and room IDs. Operator lacked membership. |

Do not fabricate staff, assign visits by inference, grant memberships or bypass conflict review. Preserve evidence for old bookings.

## Verification and cleanup

- Release evidence for `bc28dca5` includes 361 canonical PHP tests / 4,783 assertions, five JS suites, 25 isolated Finance tests / 454 assertions, guardrails and 100 packet checks. Synthetic verification covered restricted roles, hours, rooms, conflict handling and a dedicated prescriber. Screen, print and CSV reconciled 1,200 seeded invoices and a 12,200 ILS balance. Browser smoke covered eight screens × two locales × three widths. Private evidence is under `~/.denta-dec12-perf-ux-NEAnYtdl/` (matrix, prescriber, history, role and test results). Production reopened with 13 authenticated page checks and 14 served asset hashes.
- Remaining limits include physical devices, assistive technology, every theme/role pairing, full human Arabic review and live external messaging. Production acceptance did not submit clinical or financial records. No application-wide latency target has been established. See [recent measurements](CHANGELOG.md#measurement-context).
- Closure verified one clean project checkout, branch divergence, GitHub refs and live status. Retired superseded staging checkouts and duplicate bundles for `a247a023` and `a63d33c1` only. Preserved vaults, recovery refs and the unique staged recovery commit `99e213b9` in an incremental bundle requiring `a247a023`. Archived stopped QA data and disposable artifacts before removal. Net reclaimed space was approximately 1.13 GB locally and 223 MB on Hostinger. Private inventory, archive checksums and receipts are under `~/.denta-closure-20261212-wB15Sdof/`. Never assume the original expanded QA directories still exist. Keep the reference donor under `~/.reception-acceptance-receipts/past-appointment-followup-20261207/`, the stopped developer trial harness and private restore evidence. Archived QA snapshots are for evidence. Never restore them over a running target.
- New testing starts with [isolated setup](DEVELOPER_ONBOARDING.md#4-test-tiers--execution-rules) and repository preflight. A stopped fixture is not permission to reuse or reset it. No business data, production restore, outbound delivery or prior operator session belongs in a development test.
