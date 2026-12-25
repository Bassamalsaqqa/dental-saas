# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) defines acceptance. [Installed state](PROJECT_STATE.md) and [operations](OPERATIONS_RUNBOOK.md) govern release. The [PR 32 register](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/WORK_PROGRAM.md) preserves earlier reproductions, timings and decisions. The indexes below retain those evidence boundaries.

## Standalone refund continuity • 25 December 2026

[PR 34](https://github.com/Bassamalsaqqa/dental-saas/pull/34) merged at `ae7417bf519c25b5c9aa2b22389b8f44c7de3db4`. [PR 35](https://github.com/Bassamalsaqqa/dental-saas/pull/35) merged and deployed on December 25 at `9a69a87c2ca3384253c22ac3b5c7ec48ba4ed522` (tree `db5f3e4b69497177b74c9df678a019c95e3cc249`; 0-byte diff vs head `214fab38`). The [frontend guard](../scripts/ci/frontend_rebuild_guard.php) keeps reviewed application pin `0eed4a0911c2b59d9c1acbcd46d01442bf404eb8` (`c9bb41dd07bdf3afa07dc9b2ad863de7fdf31e16`) distinct from the release SHA. See [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c) for the production record.

- The Owner confirmed web use including mobile. Legacy refund entry redirects authorized staff (`303`) to `/finance#refund-source` to select the original payment or invoice. Incomplete API submissions retain localized 400 guidance. When `financecheckout.receiptLinksEnabled` is `false`, valid direct write requests return **`403 RECEIPT_LINKS_DISABLED`** even if the ledger table is absent; when enabled with missing or incompatible schema, they return **`503 RECEIPT_LINKS_SCHEMA_REQUIRED`**. No generic refund or inferred receipt identity.
- Independent isolated runs passed `--receipt-links` (20 tests, 1,218 assertions) and `--api` (49 tests, 354 assertions), plus FinanceTaskEntry in EN/AR. Coverage includes historical classification, partial and allocated refunds, invoice payments, permissions, conflicting retries and exact replay after deactivation.
- Isolated MariaDB 11.8.6 rehearsal (156 assertions) and native MariaDB 12.3.4 evidence covered absent/off, installed/off, installed/on, off after posting, constraints in both SQL modes, refusal to drop the ledger, and restart parity. Production executed solely `2026-12-22-000001_LinkStandaloneReceipts` (`74→75` tables, `87→88` migrations, `batch=66`, `0` link rows), leaving all 11 other pending migrations deferred.
- Live deployment (applied `08:18:50Z`, activated `08:21:21Z`, reopened `08:23:26Z` UTC) ran pre-DDL `--apply` verification (omitting a separate pre-DDL gated `postflight.json`), then post-DDL gated `off` (`08:19:01Z`), single-line `.env` activation (`1,844 → 1,845` B, mode `0600`, `exact_single_line_diff: true`, `financecheckout.receiptLinksEnabled = true`; combined checkout, invoice replacement, and WhatsApp OFF; private operator compatibility fixes `GMT`/`;` recorded privately; `37/37` offline rehearsal reported afterward), post-DDL gated `on` (`08:21:35Z`), reopen, and post-reopen ungated `on` (`08:23:41Z`, recorded `08:25:05Z`) with zero live financial `POST`s. Checks passed on 17 EN/AR routes (read-only restricted legacy payment default and `?correct=1` views showing `#receipt-links`, no `writesDisabled`, and expected restricted notice), 93/93 CDN asset variants (no purge needed), 6 retired `404` paths, unauthenticated API JSON `401`, `/activity-log/api` `200` JSON `success: false` denial (`302` HTML), 18 rendered Chromium views (`1366×768`, `390×844`, `320×640@200%`, `0` errors/5xx/overflows), `0` customer writes, live durable-storage digests recorded (`48` uploads, `2` contract-signing files, `4` recovery files; matched to backup at closeout), checksummed redacted private archive (`4/4`, `3/3`, `3/3`, `20/20`), and CSRF logout (`ar` restored, `303 /auth/login` → `/dashboard` `302`). Single-location timings recorded `/dashboard` `625.7 ms` and `/finance` `563.8 ms`; independent public postflight `64/64` and post-release cleanup reclaiming net `2.16 GiB` were reported at closeout. Merged PR 33/34 branches are removed locally and on `origin`; the active PR 35 worktree and two local candidate/recovery branches remain retained. Final receipts confirmed 10,464 rows (`10,463 + 1` migration row) and `0` receipt activity.

**Remaining acceptance and next bounded task** — Monitor live production without synthetic writes; after any first write, pause via `financecheckout.receiptLinksEnabled = false` and retain link-aware readers and history. Address PR #35 review **P2** in a separate reviewed follow-up (Finance search matches first name, last name, or transaction number separately rather than full name; current workaround is searching by receipt number or surname). Physical devices/printers, midnight/period close, global MariaDB `PROCESS` visibility, single-location timing scope, legacy API integration owner notification (1 unexpired eligible token, 0 active in 30 days), and operator-role `/activity-log` HTML access (`302` redirect; API `200` JSON `success: false`) remain open. Keep the 11 pending migrations deferred.

## Everyday clinic work • independent review, 24 December 2026

PR 34 verification below used application commit `aef70f34498b627146bb0f1a163abef66275cd9a` (commit tree `6bbff9f994965d64f92118f6c8bbab7ee261a142`). The R1–R9 runs below retain their original SHAs.

### Final R10 verification on `aef70f34`

- The synthetic donor records migration 47 but its payment enum contains only payment, refund and void. On a disposable MariaDB 11.8.6 copy, running the two historical migrations on one connection reproduced a stale CodeIgniter field list and an early return. Clearing the metadata cache and rerunning the adjustment migration added `adjustment`. This demonstrates a possible cause. The original donor cause and production schema remain unknown.
- On the incompatible copy, a raw permissive insert reproduced a blank type inside a rolled-back diagnostic. The authorized close-balance path rejected the write in both empty SQL mode and `STRICT_ALL_TABLES`. Fresh connections confirmed unchanged invoices, payments, settlement requests and audit logs. The existing writer checks the stored type before updating balances. Neither the writer nor historical migrations changed.
- On the migrated copy in strict mode, close-balance waived the entire 100 ILS remaining after paying 200 on a 300 invoice. Replay changed nothing. Voiding the payment left 100 settled, 200 due and zero net cash. Fresh reads verified the adjustment, write-off audit, retained history and totals. English and Arabic trail and print checks passed.
- Blank history suppresses the balance in both summary and row. Verified FX conflicts retain their currency warning. A 100 receipt shows 60 applied, 40 unapplied and 240 due. With 50 paid directly, gross receipts are 150 and debt is 190. Refunding 15 directly and 10 from the receipt leaves 35 direct, 60 applied, 30 unapplied and 205 due. A visit covered by earlier credit shows that credit without another cash receipt. The summary reuses loaded entries without per-row queries.
- Independent serial administrator runs passed `--adjustment` (1 test, 83 assertions), `--clinical-money` (12/167) and `--finance-boundary` (66/5,336). MoneyTrailCurrency passed 10/415, plus the standalone appointment EN/AR check. Reviewed synthetic mixed-payment and refund renders at 390, 820 and 1366 px in both languages. Prior timings below were not repeated.

### R10–R13 correction and verification

The comparison starts at `205eb27ff214b6f05dba3e3f3212e349d0a9ae37`. All candidate results in this section use `1d7771e505e3a01dc01b60684f02aa97dd72321d`. All records and timings came from isolated synthetic fixtures.

- **R10** — `5d9c961a` and `40346002` separate gross collections, noncash write-offs and reversals. A 200.00 ILS void leaves 0.00 settled and 200.00 due. A 50.00 refund leaves 150.00 settled and 50.00 due. Applying 100.00 and releasing 40.00 leaves 60.00 applied, 40.00 available and 240.00 due. Applied credit adds no second cash receipt. The shared FX tolerance rejects 50.00 USD at 3.7 recorded as 50.00 ILS. A typed service and view fixture verifies 185.00 ILS and a separate 100.00 write-off. The donor records migration 47 but its payment enum excludes adjustment. The resulting blank type is diagnostic only. The compatible-schema check followed in the final R10 verification above.
- **R11** — `5d9c961a`, `40346002`, `b475f7d0` and `1d7771e5` preserve original evidence and show effective status on the list, drawer, detail, daily receipts, patient history and print. Both switch states show 200.00 original, 50.00 refunded and 150.00 net, a proven void with 0.00 net and an unlinked legacy reversal as unavailable. A read-only detail panel previously trusted an empty link ledger. The daily query previously skipped gross rows already excluded from correction. New regressions cover both paths and keep the correction exclusion intact.
- **R12** — `5d9c961a` batches correction eligibility for Apply and Move. Both pages keep valid debt visible and disable payout-linked choices with localized reasons. Keyboard activation still opens ordinary invoice collection. The locked confirmation rejects a payout created after preview.
- **R13 and intake** — `b32723d0` removes stale readers after layout settles and reserves space for retained controls. Fresh loads and resizes were clear on both builds. In a controlled offline run the amount column started at 42 px before responsive styles loaded. At 390 px the leading digit of both Arabic cards 061 and 101 hit a button on the baseline and the amount on the candidate at identical scroll positions. `d49a8df6` aligns validation summary and keyboard order with Phone on create. The baseline repeat already focused Phone but listed First Name first. At 1366 px the unfocused name fields still extend 38 px beneath the sticky footer while Phone has focus. Focusing either name or date of birth clears its control and error in both languages. The receipt controls explain the selected refund limit and how to remove links for a larger refund.

**Evidence and limits**

- Current regressions failed against the archived baseline for settlement, print, list, destination eligibility and stale readers. Candidate PHPUnit checks passed 113 tests with 2,288 assertions across the focused finance suites and three registration cases. Five standalone fixtures, eight receipt-control tests, bilingual list and drawer checks, PatientFinanceCardR13Offline, StudioGridOffline, RegistrationSearchOffline (24 groups) and ReceptionOffline (10 locale and width combinations) passed. PHP and JS syntax and whitespace checks passed. Temporary Tailwind 3.4.17 builds matched each other byte for byte and differed from the pinned distribution, which remains unchanged.
- Sandboxed Chromium passed 208 simulated-on and 54 default-off checks, plus 18 isolated component checks. The two HTTP runs produced 158 viewport captures with zero horizontal overflow, page exceptions or HTTP 5xx. External resources were blocked, with 66 and 22 corresponding console errors. Checks included keyboard focus, first/middle/last card hit tests, resize and 320 px with 200% root text. The private offline gallery contains 45 matched workflow pairs, one schema diagnostic pair, two typed component pairs, two controlled overlap pairs and four historical crops. ZIP integrity, relative links, all 104 image hashes and offline browser decoding passed. No evidence was uploaded.
- The serial MariaDB 11.8.6 administrator runs passed 127 tests and 8,659 assertions. Counts by flag were `--receipt-links` 19/1,102, `--finance-boundary` 66/5,336, `--registration` 13/384, `--clinical-money` 12/167, `--history` 14/1,453 and `--receipt-recovery` 3/217. Recovery used the assisted clean bootstrap, reconstructed upgrade and incompatible prerelease phases on disposable copies. The clean run needed the existing staged employee prerequisite and a fresh session. No donor or project schema change.

**Matched read performance**

Loopback PHP CLI with OPcache off, one synthetic database per switch state and two alternating blocks of 15 warm requests per route and build. The 22 routes in each state produced 2,640 warm responses. A repeat of 15 simulated-on routes added 900. Checked database counts stayed unchanged. Values below are baseline → candidate wall milliseconds and SQL counts. These runs exclude concurrent writes, browser rendering, TLS and production infrastructure.

| Route | Switch | SQL | p50 ms | p95 ms |
|---|---|---:|---:|---:|
| Finance index | Simulated on | 37 → 38 | 57.85 → 52.74 | 58.74 → 127.83 |
| Transactions, page 1 | Simulated on | 18 → 20 | 29.74 → 30.56 | 30.54 → 31.22 |
| Daily receipts | Simulated on | 37 → 38 | 57.55 → 59.03 | 59.63 → 60.51 |
| Partial refund print | Simulated on | 25 → 25 | 24.29 → 22.51 | 25.07 → 24.63 |
| Patient finances | Simulated on | 85 → 88 | 108.53 → 110.76 | 113.41 → 112.13 |
| Full void trail | Simulated on | 62 → 62 | 50.63 → 50.64 | 51.93 → 51.78 |
| Release trail | Simulated on | 62 → 63 | 50.76 → 52.04 | 51.88 → 53.48 |
| One eligible invoice | Simulated on | 44 → 52 | 43.35 → 48.48 | 44.99 → 50.13 |
| Apply, 100 choices | Simulated on | 44 → 52 | 61.41 → 74.43 | 64.62 → 76.19 |
| Move, 100 choices | Simulated on | 46 → 54 | 62.11 → 75.32 | 63.81 → 95.01 |
| Finance index | Default off | 37 → 38 | 54.4 → 55.28 | 59.16 → 56.77 |
| Transactions, page 1 | Default off | 18 → 20 | 29.05 → 30.62 | 30.16 → 33.26 |
| Daily receipts | Default off | 37 → 38 | 52.63 → 55.95 | 55.51 → 59.05 |
| Patient finances | Default off | 85 → 88 | 105.28 → 107.81 | 106.71 → 109.81 |
| Apply, 100 choices | Default off | 36 → 36 | 34.97 → 34.85 | 37.31 → 36.1 |
| Finance index | On repeat | 37 → 38 | 57.3 → 59 | 59.13 → 60.08 |
| Apply, 100 choices | On repeat | 44 → 52 | 60.71 → 75.23 | 61.92 → 77.23 |
| Move, 100 choices | On repeat | 46 → 54 | 61.69 → 75.9 | 63.56 → 78.12 |

Correction-only eligibility adds eight batched queries for one eligible invoice or 100 mixed choices. The page-one Apply trace spent 7.83 ms repeating the dated projection to compare cached and ledger positions. Ordinary collection has its own projection contract. The locked recheck remains in place. The initial finance index p95 spike included a 514.74 ms maximum with a stable 38 queries. The repeat is reported separately.

**PR 34 verification limits** — Before any rollout, separately authorize target preflight and compare actual column metadata and SQL mode with the expected schema. Physical devices and printers, OS zoom and keyboards, external Android, live proxy attribution, midnight and period close remain unverified. The historical journey count stays 26/40. Receipt correction writes default off even with a compatible table. Preserve readers and require separate approval and exact-candidate recovery rehearsal before activation. No production, deployment or merge action.

### Historical verification on `026d95f8` (R7–R9)

Commits since `059df68c`: `dddacae11e1c6e027a3577e014dd3e22878f1cdd` (R7 EN/AR multi-source refund limits, presentation only), `a203fef8d63d7d0994c8a41e95185c232e6a134b` (R8 bilingual API refund errors, contract preserved), `042a60b9dac4d548efe1d3e7fe5e14798938c615` (batched `FinanceSettlementRequestService::requireSchema()` InnoDB checks `6 → 1` queries + `FinanceSettlementRequestSchemaTest`), and `026d95f8c6330a486a50826330eed4442e1df4ca` (R9 `320×640 @ 200%` finance overview summary reflow in `public/assets/css/studio-money.css` + `tests/regression/PaymentFocusOffline.cjs`).

| Review | Thread ID | Correction and proof on `026d95f8` | Limit / boundary |
|---|---|---|---|
| **R7** (Med) | `PRRT_kwDOQ5ACm87H9ztt` | `dddacae1` relabels the multi-source summary as total remaining across sources, explains removing invoice links first for a larger refund, hides the combined cap when free funds are zero until one invoice is selected, and keeps SSR/JS help aligned with unassigned (`50.00`) or selected-invoice (`100.00`/`50.00`) limits; server limits in `ReceiptAllocation.php` unchanged. Verified via `ReceiptLinkView.php` (`35`), `ReceiptLinkControlsTest.cjs` (`7/7`), and live EN/AR browser transitions (`50→100→50→100→50`, `120.00` overlimit blocked, zero-free hides `150.00`, `0px` at `320@200%`; `before` captured at `059df68c`). | `LocaleCoverage.php` (`7,539` keys, `0` errors) last ran on parent `042a60b9`. |
| **R8** (Low) | `PRRT_kwDOQ5ACm87H9ztx` | `a203fef8` localizes `refundAuthRequired`, `refundForbidden`, `refundNotFoundVerify` and `refundServerError` in EN/AR `ReceiptLink.php`. Offline `ReceiptAllocationContractTest` (`45/684`) and `php -n tests/standalone/ApiRefundErrors.php` (`6/6`) verify controller-level `401`/`403` and post-`execute()` `404`/`500` exact CI4 numeric envelopes (`{status, error, messages:{error}}`) with retry-verification copy and no leaked internals. Live isolated HTTP `POST /api/v1/finances` (EN/AR) confirmed `400 refund_receipt_required`, `400 refund_proof_incomplete`, `403 forbidden` (create-only token) and `404 settlement_not_found`. | Pre-controller global `ApiV1AuthFilter` retains fixed English `401`; external Android client remains unverified. |
| **R9** (Verify) | `PRRT_kwDOQ5ACm87H9zt4` | Populated EN/AR walkthroughs (`49` routes/lang, enabled with `>100` open invoices & API checks, plus default-off) passed with `0` `pageErrors`, `0` `server5xx`, `0` overflows, and `0` `320@200%` overflows (`71` blocked external = `71` `consoleErrors` enabled; `62` blocked + `1` intentional `403` POST default-off). Own exam/treatment detail views returned `200`, foreign patient/exam/treatment returned `404`; doctor (`2` create/`2` edit) vs read-only viewer (`0` create/`0` edit, `/create` `302`, `0` receipt write forms, direct POST `303` to `/`) and keyboard focus verified. Both `0939deda` presentation fixes (`availableAfter` previews and LTR/RTL expanded transfer row fill/hover parity, `statusEndGap <= 0.02px`) verified. Caught and fixed in `026d95f8`: `/finance` `money_overview` summary KPI grid overflowed `+8px` (`scrollWidth: 328`) in EN and spilled cards in AR at `320@200%` with `2,330.00`/`2,200.00`/`11,610.00 ILS`; switched to `repeat(auto-fit,minmax(min(100%,7.5rem),1fr))` (red-then-green in `PaymentFocusOffline.cjs`, `cols: 5/2/1`, `0px` doc/nested/text overflow). | `StudioWorkflowBrowser.js` ran unmodified (zero suppression): `clinical_exams` and `clinical_treatments` `actionable records` cleared. All `7` enabled / `6` default-off remaining `no concealed workflows` flags are intentional secondary/safety disclosures or hidden-tabpanel DOM scans: `patients_profile`, `patients_timeline`/`patients_finances` (hidden `#details-content`), newly visited `clinical_treatment_show` (`app/Views/treatment/show.php:293`, `Review cancellation or reopening` when `!$canDelete`), `money_overview`, `money_transfers`, and enabled-only `money_receipt_correct`. |

- **Focused & guard checks on `026d95f8` (`8/8`):** [frontend_rebuild_guard.php](../scripts/ci/frontend_rebuild_guard.php) (`321` views, `288` pending human acceptance, `0` failures), [FrontendReleaseGuard.py](../tests/regression/FrontendReleaseGuard.py), `ReceiptAllocationContractTest` (`45/684`), `FinanceSettlementRequestSchemaTest` (`4/102`), `ReceiptLinkView.php` (`35`), `php -n tests/standalone/ApiRefundErrors.php` (`6`), `ReceiptLinkControlsTest.cjs` (`7/7`), and `PaymentFocusOffline.cjs` (EN/AR `1366`/`820`/`390`/`320@200%`). Broader offline suites (`MoneyTrailCurrencyTest` `8/175`, `LocaleCoverage` `7,539`, `FinanceDaySummary` `106`, `FinanceDayReceipts` `15`, `FinanceTransferContract` `282`, `InvoiceReceiptHistory` `35`, `StandaloneReceiptProjection`, `FinanceTaskEntry`, `ReceiptHandoff`, `ActivityLogExport` EN/AR, `StatementPrint` EN/AR, `FinanceCreationRetry`, `FinanceExportDownload`, `FinanceCsvBoundaryStandalone`, `FinanceCorrectionReasonTest` `1/1`, `saas_guardrails.sh`, `test_milestone.py`, `verify_milestone.py`) last ran on parent `042a60b9`.
- **13 guarded isolated MariaDB `11.8.6` runs on `026d95f8` (`442 tests / 23,296 assertions` + routes/workspace, all `ports_bound=false`):** `--receipt-links` `18/1,085` (`43s`), `--finance-boundary` `66/5,336` (`110s`), `--api` `49/354` (`10s`), `--history` `14/1,453` (`32s`), `--registration` `13/384` (`7s`), `--stock` `25/689` (`44s`), `--workflows` `132/6,124` (`162s`), `--journeys` `64/6,070` (`94s`), `--preferences` `46/1,417` (`39s`), `--clinical-money` `12/167` (`6s`), `--routes` (`597` targets: `282 GET / 15 HEAD / 275 POST / 1 PATCH / 4 PUT / 20 DELETE`, `5s`), `--workspace` (`45` pages EN/AR, `360` layouts, `0` overflows, `65s`), and `--receipt-recovery` `3/217` (`22s`: `32` assisted clean requiring a fresh session after the inherited `WidenTreatmentTypeStorage` DDL guard + staged employee FK prerequisite; `147` synthetic donor upgrade matching base with `0` orphans, routed `55.00 ILS` and direct-SQL later payment fixtures preserved; `38` incompatible `2417a4bf` refusing all `5` ops `503` with history readable and `down()` refused). Default-off walkthrough confirmed `writesDisabled` warning, `0` write forms, no refundable quote, direct POST `403`, and readable history.
- **Private review bundle & open items:** A private synthetic review ZIP was prepared and extraction-verified (`16` comparisons, `38` workflow captures; no uploads, no private paths or raw data in Git). Historical journey recount stays `26/40` verified with `288` views pending human acceptance. **Open at that SHA, with the first three items addressed in R10–R12 above** — Money Trail `[P2]` (`app/Views/components/studio_money_trail.php:111-127`, `app/Services/MoneyTrailService.php:405-418,480-494`: `"Total Settled"` sums positives only), main Transactions list raw `Paid` for proven voids, Apply/Move picker offering invoices with provider payouts, physical devices/printers/keyboards, external Android client, live proxy IP, human acceptance, live midnight/closed-period close, production upgrade rehearsal, and rollout approval.

### Matched performance on `026d95f8` (local loopback, synthetic donor)

Everyday baseline (`c2cd9906` vs `026d95f8`, default-off, `624` samples total, `n=24` per build/task across EN/AR `390` and `1366`, `0` overflows; median / nearest-rank p95 ms; asset bytes exclude HTML):

| Task | PR 33 `c2cd9906` | Final `026d95f8` | Server `app_ms` (p50/p95) | Queries | Assets (`c2→026`) |
|---|---:|---:|---:|---:|---:|
| Today first / repeat | 189.7/256.9 · 149.7/150.3 | 191.3/247.8 · 149.7/150.3 | 36.2/48.9→35.6/45.6 · 35.6/37.6→35.7/38.9 | 46 | 226427 → 229440 |
| Registry first / repeat | 233.3/283.5 · 232.8/298.8 | 250.0/300.0 · 232.9/316.2 | 55.2/67.6→55.3/61.0 · 55.2/63.0→55.2/69.1 | 49 | 225907 → 232219 |
| Registry search | 233.1/250.0 | 233.2/249.8 | 16.0/19.3 → 15.9/21.3 | 20 | 16323 → 16323 |
| Picker open / search | 66.7/83.4 · 237.1/238.0 | 66.8/83.6 · 236.5/237.9 | 11.7/18.9→12.2/17.7 · 10.1/11.6→10.2/12.7 | 9 / 8 | 0 → 0 |
| Patient timeline first / repeat | 233.2/283.4 · 215.1/247.8 | 249.7/283.2 · 222.4/247.8 | 66.7/92.4→66.5/94.0 · 65.3/67.8→66.5/69.5 | 78 | 255036 → 261348 |
| Examination first / repeat | 149.9/383.3 · 133.2/150.0 | 149.8/150.2 · 133.2/149.9 | 23.4/27.8→23.3/30.2 · 23.3/24.1→23.5/25.2 | 21 | 197913 → 200926 |
| Statement first / repeat | 166.0/213.9 · 149.9/166.8 | 165.9/213.8 · 150.1/166.8 | 36.2/70.2→36.4/72.3 · 35.2/36.8→35.9/36.7 | 44 | 212328 → 215363 |

`registry-first` browser p50/p95 moved `233.3/283.5 → 250.0/300.0 ms` with unchanged queries (`49q`), `+6,312B` assets, and flat server time (no causal claim); `registry-repeat` p95 moved `298.8 → 316.2 ms`, and `registry-search` stayed steady.

Two matched trace rounds on `026d95f8` (`r1` / `r2`, isolated `receiptLinksEnabled=true`) compared with PR 33 `c2cd9906` (no receipt links, no readable CSV mode), nearest comparable receipt draft `2417a4bf`, intermediate `f597aa4a`, and `059df68c` (warm p50/p95 ms, queries):

| Flow | PR 33 `c2cd9906` | Draft `2417a4bf` | `059df68c` | `026d95f8` `r1` | `026d95f8` `r2` |
|---|---:|---:|---:|---:|---:|
| Standard CSV export (`225` rows, `n=15`) | 19.15/20.25 (`15q`) | 23.13/24.36 (`15q`) | 24.53/25.36 (`20q`) | 20.96/22.22 (`20q`) | 22.82/23.60 (`20q`) |
| Readable CSV export (`225` rows, `n=15`) | n/a (`15q` fallback) | 22.31/23.18 (`15q`) | 27.47/29.49 (`24q`) | 27.35/28.39 (`24q`) | 27.35/28.29 (`24q`) |
| Scaled standard CSV (`n=5`, row count varies) | 24.70/25.62 (`15q`, `1241`r) | 33.65/38.90 (`15q`, `1257`r) | 41.01/46.71 (`28q`, `1257`r) | 41.92/55.56 (`28q`, `1270`r) | 46.43/52.16 (`28q`, `1247`r) |
| Scaled readable CSV (`n=5`, row count varies) | n/a (`15q`, `1241`r) | 34.73/34.91 (`15q`, `1257`r) | 50.33/50.98 (`33q`, `1257`r) | 45.37/45.89 (`33q`, `1270`r) | 51.03/51.67 (`33q`, `1247`r) |
| `activity_log_api` (`n=15`) | 21.51/25.29 (`16q`) | 24.30/24.64 (`24q`) | 21.44/26.39 (`25q`) | 22.33/27.40 (`25q`) | 25.71/26.89 (`25q`) |
| `receipt_detail_point` (`n=15`) | 31.88/33.43 (`31q`) | 34.86/36.20 (`38q`) | 37.79/38.93 (`44q`) | 38.48/39.83 (`44q`) | 37.99/38.74 (`44q`) |
| `transfer_reversal_lookup` (`n=15`) | 26.54/27.81 (`22q`) | 27.47/28.52 (`22q`) | 57.84/61.21 (`49q`) | 58.71/59.89 (`49q`) | 58.53/61.71 (`49q`) |
| `payment_save` (`n=15/24/10`) | 56.28/384.53 (`56q`) | 59.38/80.40 (`63q`) | 62.37/85.24 (`70q`) | 61.73/64.40 (`70q`, `n=24`) | 62.42/94.20 (`70q`, `n=10`) |
| `receipt_preview` (`n=15/19/10`) | n/a | 68.33/70.96 (`104q`) | 72.68/78.13 (`113q`) | 58.26/70.55 (`108q`, `n=19`) | 71.35/77.08 (`108q`, `n=10`) |
| `receipt_confirm` (`n=15/19/10`) | n/a | 70.04/72.44 (`108q`) | 74.56/77.01 (`118q`) | 60.60/74.44 (`113q`, `n=19`) | 73.40/77.87 (`113q`, `n=10`) |

Intermediate `f597aa4a` `225`-row standard export was `51q` (`39.85/40.06 ms`), reduced to `20q` (`20.96–22.82 ms` median on `026d95f8`) with current authorized detail checks and enrichment (`24q` readable, `28q`/`33q` scaled across different row counts). Commit `042a60b9` batched `requireSchema()` InnoDB engine checks (`6 → 1`), reducing `receipt_preview` / `receipt_confirm` from `113/118q` (`059df68c`) to `108/113q` (vs `104/108q` earliest `2417a4bf`); wall-clock timing varied between `r1` and `r2` (do not overclaim speedup). `transfer_reversal_lookup` is `49q` vs `22q` on PR 33/`2417a4bf`. A proposed `FinanceCashReadService::drawerSnapshot()` single-scan optimization was intentionally omitted to avoid large-history self-join and unbounded day-row memory risk. No claim on slow networks, real hardware, or production load.

### Historical independent review on `0939deda`

- The English apply and Arabic linked-refund previews described the projected balance as usable now. Both languages now label it as available after confirmation. The live balance keeps its current label. Expanded desktop transfers now fill the empty action column with the status cell. Both regression checks failed before correction. [ReceiptLinkView](../tests/standalone/ReceiptLinkView.php) passed 33 groups with normal PHP including mbstring. [PaymentFocusOffline](../tests/regression/PaymentFocusOffline.cjs) passed EN/AR keyboard and transfer reflow at 1366, 820, 390 and 320 with 200% text at 320. The transfer rule is screen-only. Temporary Tailwind output remained `68d0b4d9` and the pinned asset `3a51d2ff` was untouched.
- Rechecked all six threads against the cases below. Guarded `--receipt-links` passed 18 tests / 1,085 assertions. Fresh `--receipt-recovery-upgrade` passed 147 assertions on the reconstructed base with candidate readers, including a routed ₪55 payment while disabled, direct SQL payment fixtures, statements and attachment hashes. Fresh `--receipt-recovery-incompatible` passed 38 assertions with 503 refusals and preserved evidence. Owned services stopped. The assisted clean phase remains earlier evidence.
- Receipt and currency contracts passed 52 tests / 723 assertions, receipt controls 6/6, transfer contract 282 checks and locale parity 7,530 keys. Activity export passed EN/AR. Registration retry, kiosk recovery and SaaS guardrails passed. No financial service, schema, query or activation change since the measured candidate. The full walkthrough and timings were not repeated for these presentation fixes.

### What changed and what still needs review

| Journeys and entry | Finding, correction and proof | Boundary |
|---|---|---|
| J01–02, J29–31 · clinic and platform administrators | Old pages could resurface patient or report context. Revalidate on return. Review identity, defaults, plan and suspension before submitting. `d735722f`, `41660da1`, `d0a94230`. SettingsReview, workspace and preferences tests. | Existing membership, administrator, plan and subscription rules still govern. No automatic reinstatement, role migration or new authority. |
| J03–12 · reception, Today, patient file and booking | An unconfirmed registration could repeat. The form now keeps issued attempt identity, preserves shared phones and asks for review after expiry. Rebook from a missed or cancelled visit using its revision and availability. Duplicate replacement returns the original replacement reference. `43200825`, `984a031b`, `5648bf9f`, `1c7f23b6`. ReceptionOffline and journeys. | Scope is session-bound. Search before retry after a lost session. Archive recovery needs recorded evidence. No automatic patient merge, forced slot or reinstatement over a conflict. Doctor and room setup reuse existing actions. |
| J13–20, J33 · dentist, chart, draft, signed files, kiosk | Keep draft comparison on the same patient. Withhold destructive actions when linked records or print evidence exist. Lock current patient status at kiosk signing. `68c3bf3f`, `41660da1`. ClinicalReview, PrescriptionWorkflowTest, ContractSigningInk. | Signed changes, wrong-patient care, completed treatment and effects on charges, stock or shares need authorized clinical review. No retroactive reassignment. |
| J20–26, J28 · cashier, patient statement, invoice, standalone receipt, daily money | Previously, choosing an invoice could lose the draft and a separate receipt could lead to double collection. `5cc526a1` keeps a scoped draft, pages all eligible invoices and distinguishes correction, refund and debt relief; `f597aa4a` tightens same-day date checks, disabled-write concealment, API refund ownership/create-grant proof and amount-bound preview revisions; `5924d343` fixes `320@200%` receipt context wrapping and retires `notePlaceholder`. See fixture evidence below. | Manager review for unsupported receipts. Counted cash needs an operator-verified opening. No automatic variance, cross-patient movement, implicit credit or change to paid shares. |
| J23–28 · expenses, suppliers, inventory, reports | `f3ef359e` flags possible duplicate supplier bills and retains report periods. `28d73895` compensates a proven stock movement at original cost, including a verified depleted batch and source outside the first 100. Inventory editors use movement history. Stock and workflow suites. | Recount uncertain lots or units and reconcile bills first. No cost rewrite. Prior salary, commission, transfer, cheque and card-timing policies remain in force. At `7eab14e2`–`5924d343`, editors bind rendered transfer currency, confirm compensating transfers and expand reversal reasons cleanly at `320@200%` without `reasonPlaceholder`; `FinanceTransferService`, `FinanceTransferContract` and `PaymentFocusOffline`. |
| J29–34, J36–37 · audit, support, imports and external clients | `0bca9cb7` localizes activity and exposes recorded IP on authorized history and export. `9f2d2cce` batches `ActivityLog` export lookups (`51q→20q`) while preserving EN/AR parity. Existing API and preference suites exercise selected boundaries. | No fabricated IP, historical backfill, new WhatsApp flow or dispatch. Missing client revisions still cannot detect old reads. External apps, import replay and every producer/export combination have no new end-to-end certification. |
| J35, J38–40 · operator and Owner | See performance and release boundaries below. Recount of the evidence index retains the historical 26/40 verified (J03–15, J17–28, J38), 12 in progress, J35 blocked and J40 investigating. No new full journeys accepted on this candidate. | Historical status remains separate from this review. Physical reconnect, human trials, clinical acceptance, WebView, printer and public claims remain open. |

### Money evidence and rollout

Run [the isolated runner](../tests/regression/administrator/run.py) serially with the [prepared donor prerequisites](DEVELOPER_ONBOARDING.md). `--receipt-links` first checks the absent-table case, then installs [one additive migration](../app/Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php) on a disposable MariaDB copy. No source automatically allocates past receipts. Route `POST finance/receipt-draft` only stages values. `POST finance/{id}/receipt-link` previews and confirms under fresh locks. Never treat a draft as settlement. Review the saved history before issuing another payment.

Each row maps one of the first six inline PR #34 review threads (originally verified on `5924d343c856452034b866f7fb9c1be1cc21e7a3` and re-verified on `026d95f8c6330a486a50826330eed4442e1df4ca`: [ReceiptAllocationTest](../tests/unit/ReceiptAllocationTest.php) via `--receipt-links` `18/1,085`, [OfflineReceiptRecoverySql](../tests/regression/administrator/OfflineReceiptRecoverySql.php) via `--receipt-recovery` `3/217`, and [ReceiptAllocationContractTest](../tests/unit/ReceiptAllocationContractTest.php) `45/684`).

| Review | Reproducer and implemented correction | Runnable proof and limit |
|---|---|---|
| [R1](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053879) | Monday ₪500 less ₪300 applied leaves ₪200 usable Tuesday only with linked evidence or explicit authorized `patient_advance` classification (no assumed credit). Both `paid_date` and `transaction_date` must match clinic today for same-day direct use; `separate_income` is excluded and classified terms lock against silent edits. | `ReceiptAllocationTest::testR1PreservesFundsAcrossDaysAndRejectsInvalidDates`, `testR1WebPanelAllowsExplicitClassificationOfOlderReceipt`, `testR1ClassifySeparateIncomeAndReversibleOnlyWithoutHistory`, `testP1ClassifiedReceiptOwnershipAndTermsProtectedAcrossWebApiAndDirectTamper`. No live midnight or formal period-close trial. |
| [R2](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053896) | Per-receipt attribution in offer and locked execution prevents an unrelated prior refund from freezing a new receipt, caps refunds at remaining unallocated/releasable funds (returning ₪50 of ₪200 leaves ₪150) and keeps ambiguous unlinked legacy refunds restricted for manager review. | `ReceiptAllocationTest::testR2RefundAttributionPerReceiptAndUnrelatedRefundDoesNotFreeze` and `testR2CompetingRefundAndAllocationRace` (locked competing refund vs allocation). |
| [R3](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053902) | `تصحيح الدفعة / Correct payment` on the receipt supports release, move, linked void, refund and apply with reason/preview, atomic release + linked void on mistaken entries (two ₪200 links against ₪500 → void duplicate leaves ₪300 due, ₪200 received, zero refund), and preview revision hashes binding refund amount and release legs (`SETTLEMENT_STALE` on mismatch). | `ReceiptAllocationTest::testR3CorrectPaymentReleaseVoidMoveRefundAndAudit`, `testReleasedInvoiceNoLongerParticipatesInVoidAndRefundIsAtomic`, `testR3GrossThousandWithMistakenVoidAndSupplierReturn`, [ReceiptLinkView](../tests/standalone/ReceiptLinkView.php) (`33` checks) and [ReceiptLinkControlsTest](../tests/js/ReceiptLinkControlsTest.cjs) (`6/6`). Prior refund blocks full void. |
| [R4](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053915) | Web refund path guides staff to the original receipt; API `POST /api/v1/finances` provides a receipt-backed refund path enforcing `finance:create`+`view`+`edit` and requiring `patient_id` when 64-hex `expected_revision` is absent, returning localized `refund_receipt_required` or `refund_proof_incomplete` without posting when proof is missing. | `ReceiptAllocationTest::testR4ApiContractAndUnsupportedRefundHandling` and `testR4ReassignedReceiptRefundRequiresOwnershipOrRevisionProof` (EN/AR refusal, A→B reassignment, missing `patient_id`, `finance:create` revocation, 201/200 replay). External Android client unverified. |
| [R5](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053927) | `Config\FinanceCheckout::$receiptLinksEnabled` (`financecheckout.receiptLinksEnabled`, CI4-verified lowercase prefix) stays `false` by default independently of table presence, failing direct writes closed (`403`), concealing refundable quotes (`usable_now_cents: 0`) while keeping posted links readable, and supporting forward recovery with later payments. | `ReceiptAllocationTest::testR5RecoverySwitchAndMigrationSafety`, `ReceiptAllocationContractTest::testFinanceCheckoutEnvKeyLowercasePrefixContract`, and `run.py --receipt-recovery` (`OfflineReceiptRecoverySql` `3/217` on MariaDB 11.8.6: `32` assisted clean / `147` synthetic upgrade / `38` incompatible `2417a4bf`; preserves later ₪55 payment, audit, files, `$140→₪518`, ILS net `1023`/`210`, no orphans; `2417a4bf` refuses all 5 ops `503` while history stays readable). |
| [R6](https://github.com/Bassamalsaqqa/dental-saas/pull/34#discussion_r5020053939) | Pages `>100` open invoices cleanly and commits incremental single-invoice applications atomically without silent distribution or lost selection (across 125 invoices, 3 incremental confirmations reduce ₪450 to ₪350, ₪200 and zero; stale selected balances fail closed). | `ReceiptAllocationTest::testR6ThreeIndependentInvoicesOverHundredAndStaleSelection` and `testDailyReceiptsCrossPageEligibilityAndVoidStatusAcrossPages`. |

Additional conservation cases in the same suite cover ₪200 applied to ₪500 and released (₪500 due, ₪200 retained), linked void (₪500 due, zero cash or refund), and ₪150 split ₪100/₪50 against ₪250/₪100 then ₪50 moved (₪200/₪0 due). Reject ₪250 against ₪200 due. Daily patient net is ₪800 after a ₪200 mistaken entry in ₪1,000 gross, with a ₪100 supplier return separate. Keep stale preview, replay, revoked access, cross-clinic, failed audit and second-leg rollback checks.

**Rollout remains blocked.** Keep combined checkout and invoice replacement off. Require compatible schema and explicit approval before new writes. Stop on draft constraints, ambiguous currency, paid shares or reconciliation gaps. After first use disable writes, retain link-aware readers and repair forward. Never install an older reader over populated links. Before any rollout, repeat the rehearsal with the exact approved upgrade source and compatible recovery readers. Confirm the clean bootstrap prerequisites and reconcile later transactions, references, files, balances, reports and audit.

### خطوات للمراجعة على بيانات التجربة

1. إذا سُجلت دفعة مرتين، افتح الفاتورة واختر الإيصال المكرّر من سجل الدفعات. اختر «إلغاء دفعة سُجّلت بالخطأ». راجع اسم المريض والمبلغ والمتبقي واكتب السبب ثم أكّد. لا تسلّم المريض نقودًا.
2. إذا استلمت المال وسجّلته منفصلًا، افتح الإيصال ثم «تصحيح الدفعة» ثم «ربط بفاتورة». طابق اسم المريض ورقم الفاتورة. راجع المتبقي ثم أكّد مرة واحدة. لا تسجّل دفعة جديدة.
3. افتح «سجل النشاط» وحدّد الموظف والإجراء. اقرأ «عنوان IP المسجّل» وافتح التفاصيل لمعرفة السبب. إذا لم يُسجّل العنوان فلا يمكن استنتاجه.

### Historical visual, reflow and walkthrough findings on `5924d343`

| Check | Resolution and verification on `5924d343` |
|---|---|
| `320×640 @ 200%` receipt context overflow | Fixed in `studio-finance-record.css` (`min(100%, 7.5rem)`). Zero overflows in EN/AR enabled & default-off walkthroughs (`overflows: []`, `enlarged_overflows: []`) and `PaymentFocusOffline`; `23/12/2026`, `200.00 ILS` and `KS` stay single-line. |
| Optional receipt detail truncating placeholder | Retired `notePlaceholder` across `studio-finance-controls.js`, `receipt_link.php`, EN/AR `ReceiptLink.php` and `ReceiptLinkControlsTest`; persistent associated `<label>` (`Optional detail` / `توضيح اختياري`) wraps cleanly. |
| Expanded `/finance/transfers` reversal clipping & placeholder | Fixed in `transfers.php`, `studio-reports.css` and EN/AR `FinanceTransfer.php` (`reasonPlaceholder` retired, persistent `<label>` retained). `PaymentFocusOffline` & archived `5924d343` browser check passed `1366`/`820`/`390`/`320@200%` EN/AR (`Enter` open/close, zero clipping, preview & cancel preserving `2` / `240.00 ILS`). |
| Confirmation banner, AR trail, skip link, validation & unknown IP | Verified in EN/AR walkthroughs: single transfer confirmation (`confirmMessageCount: 1`), AR mobile/desktop money trail without whitespace (`INV-WALK-400` direct `0.00` + effective `150.00` + `250.00` due), `.skip` (`1×1` unfocused; `168×50` EN / `194×50` AR focused), `#first_name` validation clearing sticky `.task-actions` (`11` indicators), and `#2793` `Unavailable` / `غير متوفر` IP row/dialog. |
| Clinical `actionable records` & `<details>` disclosures | Default walkthrough (`0` seeded exams/treatments; inactive tabpanel scan) retains `8` enabled / `7` default-off heuristic `workflow_findings` untouched; populated `/examinations` & `/treatments` EN/AR rows (`200` own / `404` foreign) and keyboard `<details>` checks passed separately on the prior worktree fixture. |
| Default-off switch & `ActivityLog` batching | Default-off walkthrough (`47` routes, `160` PNGs) shows `writesDisabled` warning, `0` write forms and HTTP `403` on direct POST. `activity_log_export` dropped from `51q` (`f597aa4a`) to `20q` (`25.3 / 26.5 ms`) and `activity_log_api` from `36q` to `33q` (`29.2 / 29.9 ms`). |

### Historical engineering checks on `5924d343c856452034b866f7fb9c1be1cc21e7a3`

- **13 guarded isolated MariaDB 11.8.6 runs (`442 tests / 23,296 assertions` + routes/workspace):** `--receipt-links` `18/1085` (`41s`), `--finance-boundary` `66/5336` (`114s`), `--api` `49/354` (`10s`), `--history` `14/1453` (`30s`), `--registration` `13/384` (`8s`), `--stock` `25/689` (`40s`), `--workflows` `132/6124` (`160s`), `--journeys` `64/6070` (`97s`), `--preferences` `46/1417` (`36s`), `--clinical-money` `12/167` (`4s`), `--receipt-recovery` `3/217` (`21s`), `--routes` (`597` targets: `282 GET / 15 HEAD / 275 POST / 1 PATCH / 4 PUT / 20 DELETE`, `4s`) and `--workspace` (`45` signed-in pages EN/AR, `360` layouts, `0` overflows, `67s`).
- **Bilingual synthetic walkthroughs (`5924d343`):** `47` routes per mode (`16` interactive checks, `192` EN+AR PNGs enabled; `4` interactive checks, `160` EN+AR PNGs default-off), `0` overflows, `0` `pageErrors`, `0` `server5xx` (`77` enabled / `54` default-off `consoleErrors` from blocked external requests and intentional foreign `404`).
- **Pure and offline checks (`5924d343`):** [frontend_rebuild_guard.php](../scripts/ci/frontend_rebuild_guard.php) (`321` views, `288` pending acceptance, `0` failures; historical `--pr33` and `--pr22` drift checks preserved), [FrontendReleaseGuard.py](../tests/regression/FrontendReleaseGuard.py), [verify_milestone.py](../scripts/verify_milestone.py), [test_milestone.py](../tests/regression/test_milestone.py), `bash scripts/ci/saas_guardrails.sh`, `git diff --check c2cd9906`, `php -l` / `node -c`, `PaymentFocusOffline.cjs` EN/AR, `ReceiptLinkControlsTest.cjs` `6/6`, `FinanceTransferContract` `282`, `FinanceTaskEntry` EN/AR, `ReceiptLinkView` `33`, `LocaleCoverage` (`45` groups, `7529` keys, `0` errors), `ReceiptAllocationContractTest` `44/548`, `MoneyTrailCurrencyTest` `8/175`, `ActivityLogExport` EN/AR and `FinanceCsvBoundaryStandalone`. Earlier `f597aa4a` offline suites (`ValidationRedirectSerializationTest` `5/130`, `FinanceArabicIntegrityTest` `2/12`, `StatementPrint` EN/AR, `FinanceCreationRetry`, `FinanceDayReceipts` `15`, `FinanceDaySummary` `106`, `FinanceExportDownload`, `StandaloneReceiptProjection` `16`, `InvoiceReceiptHistory` `35`, `ReceiptHandoff`, `ClinicWorkflowStandalone` `62`, `ProviderAllocationRoundtripStandalone` `47`) also passed.
- **Caveats and open boundaries:** `--receipt-recovery` clean phase required a fresh session after the inherited `WidenTreatmentTypeStorage` DDL guard + staged employee prerequisite, the upgrade phase reconstructed `c2cd9906` base schema on the unchanged donor with candidate readers, and incompatible `2417a4bf` refused all 5 ops `503` without repair migration. An earlier transient error-state browser timeout on `9f2d2cce` did not recur (`0/5` reruns; `5924d343` passed). Populated `/examinations` and `/treatments` checks were run separately on the prior worktree fixture. Fixed in `0939deda`: at `1366×768` expanded transfer reversal, the empty row-1 column-8 slot stays white while columns 1–7 show hover/focus tint. Representative human trials (older owner, receptionist, dentist), physical phones/printers/mobile keyboards, external Android/API clients and live proxy IP attribution remain pending. Temporary Tailwind parity (`68d0b4d9`) and pinned CSS (`3a51d2ff`) stay distinct; no production records or screenshots in Git.

### Historical matched performance (`c2cd9906` vs `2417a4bf` vs `5924d343`)

Everyday baseline (`python3 -B tests/regression/perf-http/interaction.py --everyday`, default-off, `624` samples across EN/AR `390` & `1366`, `0` overflow, identical query counts). Median / nearest-rank p95 in ms; asset bytes exclude HTML.

| Task | PR 33 `c2cd9906` | Reviewed `2417a4bf` | Candidate `5924d343` | Queries | Assets (`c2→59`) |
|---|---:|---:|---:|---:|---:|
| Today first / repeat | 193.9/238.7 · 149.8/165.3 | 193.2/265.4 · 149.6/209.4 | 191.6/235.5 · 149.9/165.5 | 46 | 226427 → 229440 |
| Registry first / repeat | 249.6/266.6 · 233.0/300.1 | 249.9/314.2 · 249.2/361.0 | 249.9/297.3 · 241.2/299.4 | 49 | 225907 → 232219 |
| Registry search | 233.0/250.0 | 233.0/250.9 | 233.1/249.6 | 20 | 16323 → 16323 |
| Picker open / search | 66.9/83.5 · 236.4/237.9 | 66.8/83.3 · 236.0/237.7 | 66.7/83.5 · 236.7/237.8 | 9 / 8 | 0 → 0 |
| Patient timeline first / repeat | 233.3/266.6 · 229.5/248.3 | 250.1/329.2 · 225.5/289.0 | 249.6/283.2 · 215.0/247.5 | 78 | 255036 → 261348 |
| Examination first / repeat | 149.9/150.0 · 133.2/149.9 | 149.7/182.8 · 133.5/192.6 | 149.8/150.2 · 133.3/149.9 | 21 | 197913 → 200926 |
| Statement first / repeat | 176.1/212.2 · 149.9/166.7 | 180.9/281.3 · 166.4/183.8 | 166.2/210.3 · 149.9/166.6 | 44 | 212328 → 215341 |

Save-to-confirmation and history/export probe (isolated `financecheckout.receiptLinksEnabled=true`, `n=5` writes / `1` cold + `10` warm reads, local assets): `booking_save` `85.1/99.4 → 78.2/79.5 ms` (`112q`), `payment_save` `62.1/77.8 (63q) → 51.0/73.8 ms (70q)`, `receipt_preview` `63.8/69.2 (104q) → 71.8/76.5 ms (113q)`, `receipt_confirm` `63.4/71.7 (108q) → 74.0/77.4 ms (118q)`, `clinical_exam_save` `70.1/80.7 (80q) → 70.0/82.5 ms (81q)`, `transfer_reverse_preview` `87.5/88.0 ms (92q)`, `transfer_reverse_confirm` `90.0/94.0 ms (97q)`, `history_timeline_325` `129.4/185.9 → 100.6/101.8 ms (88q)`, `reports_overview` `74.1/83.9 → 67.2/74.1 ms (54q)`, `activity_log_api` `28.8/29.9 (32q) → 29.2/29.9 ms (33q)` (down from `f597aa4a` `36q`) and `activity_log_export` `22.1/22.6 (15q) → 25.3/26.5 ms (20q)` (down from `f597aa4a` `51q`, `39.9/40.1 ms`). Compared with `c2cd9906`, `registry-first` p95 rose `+30.7 ms` (`266.6→297.3 ms`) and `timeline-first` `+16.6 ms` (`266.6→283.2 ms`) with unchanged queries; `receipt_preview`/`confirm` gained `9–10` lock/evidence queries (`+8–10 ms` p50). No speedup claim on slow networks, real hardware or live load.

**Next acceptance.** On a private demo, observe an older owner, receptionist and dentist completing shared-phone booking, wrong doctor, rebooking, signed correction, receipt application versus refund, drawer reconciliation, activity lookup and interrupted stock correction without prompts. Record time to visible confirmation, assistance, errors and recovery. Stop on duplicate money, silent loss or wrong-patient changes. Include real printer and device trials before acceptance.


<a id="candidate-since-29d91adc"></a>

## Clinic day • released December 21, 2026

### Verification scope

[PR 33](https://github.com/Bassamalsaqqa/dental-saas/pull/33) shipped at [c2cd9906](PROJECT_STATE.md#recovery-and-evidence). Eight isolated suites passed on the merge with 348 tests and 32,813 assertions. Use [the isolated runner](../tests/regression/administrator/run.py) only after synthetic preflight. The milestone verifier checks index coverage only.

On 21 December 2026 the local review paired 112 screens in English and Arabic at two widths. Traces reached 262 of 317 view files in both languages. The other 55 have source review only in that inventory. The signed-in reflow run found zero overflows across 360 layouts. The SaaS guardrails passed. The [frontend source guard](../scripts/ci/frontend_rebuild_guard.php) retains the PR 32 baseline, exact clinic day source `a6fce016` and 317 view registrations with `--pr33`. Its offline regression rejects staged drift. The original PR 22 comparison remains available with `--pr22`. At PR 33, 284 entries still required human acceptance.

### Booking evidence

[Reception](../tests/regression/ReceptionOffline.cjs) and [registration](../tests/unit/PatientRegistrationNavigationRouteTest.php) cover phone-first lookup, intentional sharing and booking recovery. [Setup](../tests/unit/DoctorIdentityWorkflowTest.php) includes missing providers and rooms. Selecting a visit leaves its stage unchanged. Transfer to reception, completion and payment remain separate.

### Clinical evidence

[Handoff](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) uses linked examinations. Preserve stored chart and costs on unrelated draft edits. Reject a changed record before confirmation. Signed records and prior narratives stay intact. Check [clinical scope](CLINICAL_CURRENT_STATE.md) before changing governance.

### Finance and stock evidence

[Settlement](../tests/unit/FinanceSalaryWorkflowHttpTest.php) covers stale requests, retry, receipt history and currency. Show a historical remainder only when provable. First full FX void uses original cents. [Daily inflow](../app/Services/FinanceCashReadService.php) separates physical cash from all methods. Combined checkout stays disabled. [Platform billing](../tests/regression/PlatformBillingOffline.cjs) has a separate partial payment workflow.

### Workspace and performance

Synthetic EN/AR comparisons include mobile, keyboard, doubled text and clinic/platform switching. Compare usable time and query count on matched fixtures. Directory batching reduced queries from 967 to 30 for clinics and 1,965 to 30 for users during development. In 24 local Arabic samples per version, median visit opening fell from 350 to 50 ms. Patient search p95 rose from 379 to 811 ms and new clinic p95 from 534 to 1,098 ms. Repeat on representative devices and networks before drawing production conclusions.

### Communications and administration

[WhatsApp](WHATSAPP_CURRENT_STATE.md) keeps staff access, patient preferences and provider setup separate. Preserve withdrawals on number changes. Staff activation, dispatch and provider testing require separate approval. [API](APP_API_CONTRACT.md) clients can opt into version checks. Old clients without versions cannot detect a stale read.

### Release status

[Role name uniqueness](../app/Database/Migrations/2026-12-20-000001_ScopeRoleNamesToClinic.php) requires a separate database operation. Only the isolated test was authorized. The existing global index still blocks duplicate names across clinics until rollout. Rollback refuses conflicts. Never rename existing roles to force it.

### Issue 29 verification

[Historical baseline proof](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/WORK_PROGRAM.md#issue-29-verification) covers 77 applied definitions, 69 tables and 37 foreign keys. Check relationships as well as counts. Keep all-source and staged definitions out of routine verification.

### Remaining product evidence

- **BASE-06/07, ENG-05, COM-02, REL-06.** The [earlier review](https://github.com/Bassamalsaqqa/dental-saas/blob/d10afd1b2cef8c43ae1443edf703b31a16328044/docs/WORK_PROGRAM.md#remaining-product-evidence) records reproductions and vendor descriptions. Frequency, competitive timings, portal demand, support terms and migration of consented patient records, balances and attachments remain unverified.
- **DX-02, PERF-09.** Establish parity before extracting Finance, Patient or the legacy layouts. CLI limits cannot establish web capacity. Cache headroom, cron ownership and concurrent load remain open.
- **DX-07.** Review covered nine Spark commands, three tenant jobs and 46 scripts. [Recording tests](../tests/standalone/NotificationCommands.php) covered 35 subprocess cases. Invalid clinic arguments now fail. Omission still selects all clinics. Authorize the full eligible backlog before dispatch. No live jobs or provider calls ran.

Next, observe an older Arabic-speaking manager handling a synthetic shared-phone family, a moved visit, check-in, partial payment, balance explanation and messaging status. Have a clinician check history, drafts, treatment, tooth orientation, surfaces, medicines and paper output. Repeat with an English speaker and separate cashier on real phones and workstations. Record time, help, wrong turns, identity or money errors and duplicate effects. Stop on serious error and retest coached tasks.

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
|Operations|REL-03|VERIFIED|c2cd99065a58f6697001b4aace9f9a666c82e986 · [Release checks](PROJECT_STATE.md#recovery-and-evidence) · Source only. Verified the isolated restore, data preservation, protected files, asset hashes, gate revocation, signed-in pages, API denial and logout.|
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
|C10|IN_PROGRESS|REL-03|PR 33 shipped under maintenance. [Release record](PROJECT_STATE.md#recovery-and-evidence). Role-name migration, WhatsApp activation and combined checkout remain deferred.|
|C11|IN_PROGRESS|BASE-01|One checkout. Removed the temporary restore and operator cookies. Retain release pins, private recovery material and test evidence.|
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
|J38|VERIFIED|REL-01 REL-02 REL-03 QA-05|c2cd99065a58f6697001b4aace9f9a666c82e986 · [Recovery and evidence](PROJECT_STATE.md#recovery-and-evidence) · December 21 source release. Verified 10,401 rows, 74 tables, 87 migration records, protected files, recovery bundle, bilingual pages and 339 asset responses per pass. No live rollback.|
|J39|IN_PROGRESS|PERF-01 PERF-05 PERF-07|Twenty HTML routes, paired patient work and stock measurements above. Remaining save-to-confirm, physical and human timings outstanding.|
|J40|INVESTIGATING|COM-04|Supported demo and public claims unverified|
