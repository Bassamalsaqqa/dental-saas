# Changelog

## 2026-12-13 — Clinic setup and everyday workflows (`8db5e01c`)

Hours shows setup readiness and returns managers to scheduling after doctor creation. Searchable account and resource selectors, direct actions, stable tabs, filled controls and Palestinian Arabic labels cover common clinic tasks. The patient ledger renders 100 entries per page on large accounts. Statement totals, print and export retain the complete history. [Release evidence](PROJECT_STATE.md) and [verification limits](WORK_PROGRAM.md).

## 2026-12-12 — Shared workflows (`bc28dca5`)

Routine schedule saves skip redundant confirmation. Changes affecting visits retain review. Settings uses one navigation layer. Patient search supports browsing and Arabic and English names. Shared lists start at 100. Statements start with complete history and optional date bounds. The patient registry no longer needs remote table scripts.

## 2026-12-12 — Patient access and supplier balances (`a63d33c1`)

Clinical staff without Finance access can use the patient workspace without seeing billing history. Large ledgers open on demand and support full search and sorting. Supplier balances reflect discounts, tax and cancellations. Both appointment lists support full names. Staff profiles show availability links for eligible doctors.

## 2026-12-12 — Clinic workflow and performance release (`a247a023`)

Staff can reach a doctor’s availability from the profile. Reception can search daily appointments by name or patient number and find linked schedule corrections. The patient workspace separates invoice payments from other receipts. Supplier selection restores manual entry when cleared. Shared forms replace duplicate page implementations. The provider directory checks access once per type, and settings loads the selected section. The scaled synthetic directory request fell from 656 ms to 39 ms median. No schema or configuration changes.

## 2026-12-10 — Current evidence schema and Finance

The two additive migrations brought production to 73 tables and 84 migration records. Linked schedule amendments and explicit employee salary links were enabled under existing permissions. The Finance overview uses the same dated evidence as Reports. Stock receipt and bill settlement remain separate actions. The parent compatibility guard accepts both valid finance parent nullability variants. Scoped foreign-key metadata reads restored normal page timings without weakening validation.

## 2026-12-07 to 08 — Recording forgotten visits

Ordinary creation and slot selection support earlier visits with truthful audit times. Confirmed writes survive failed post-commit refresh. Uncertain submissions reconcile against the submitted date. Accepted procedure scheduling remains upcoming-only. The December 10 amendment policy supersedes the earlier edit restrictions.

## 2026-12-03 — Scheduling foundation

The provider, room and nullable kiosk actor migrations were deployed at `447f00ce`. Existing appointments retained their original evidence. Clinic scheduling choices remain separate from schema installation.

## Measurement context

These are prior measurements, not estimates for the current release. Warm loopback comparisons used 30 alternating pairs with synthetic data. The scaled directory POST went from 930 to 24 SQL calls. Against `4bb26822`, 300-bill supplier detail went from 318.5 to 82.9 ms median and 928 to 28 SQL calls. Patient overview went from 267.6 to 90.4 ms on a 1,206-row ledger. Opening Finance explicitly still transferred 3.22 MB. Small changes varied across repeats. The December 10 production check measured only affected routes after a metadata regression, from 1.22–2.19 seconds to about 0.23–0.26 seconds. No general 80% gain was demonstrated.

For detailed release chronology, QA attribution, historical recovery references and the full comparison table, read `git show 20674994:docs/CHANGELOG.md` and `git show 20674994:docs/WORK_PROGRAM.md`. Older authorizations and rollout plans are historical. [Project state](PROJECT_STATE.md) governs the installed baseline.
