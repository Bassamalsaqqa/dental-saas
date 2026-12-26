# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) defines acceptance. [PROJECT_STATE](PROJECT_STATE.md) and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) govern release. Full historical test logs, R1–R13 tables, and matched perf series live in Git: `git show cb6d572d:docs/WORK_PROGRAM.md` and `git show c11a95fe:docs/WORK_PROGRAM.md`.

## Issue 36 • PR 37 review 6509524395 • 25–26 December 2026

Local follow-up to `368598ff` on `fix/issue-36-finance-payment-corrections`. Independent engineering and UX review are next. The earlier application pin remains unchanged. No publication, migration, activation on installed systems or production work. The tests reproduce one plausible cause of the reported symptoms using synthetic records. They cannot determine the state of a live clinic.

### Financial operations and observed coverage

| Operation | Surface and authority | Result and limits |
| --- | --- | --- |
| Edit posted payment, historical refund or adjustment | Cashier web form and session POST, public Bearer API GET/PUT with clinic and If-Match, database comparison | Shared direct-history policy under lock. Only service type, description, service details and notes may change. Linked history blocks direct edits. Stale or expired drafts never receive new versions. Web retries discard financial fields and uploads. The model also guards sensitive basis changes. |
| Verify the regression | Synthetic standalone refund 706 on the original branch, matched refund 705 and adjustment 704 after the fix | The original web submission changed patient 1 to 2, 150 to 312, cash to card and 25 December to 2 December. Both matched submissions now return to Edit with unchanged rows. Notes succeeded with one web update audit each. The same API checks on 701, 704 and 705 gave 15 conflicts for changed amount, patient, method, paid date or due date, three successful notes-only writes and three stale 412 responses. Routed tests also reject transaction-date changes. |
| Review unavailable balances | One cashier session starting on patient 4 Financials, repeated as viewer, EN and AR | Payments 1701–1703 predate booking evidence. Recorded Paid remains distinct from unavailable currency and balance. Invoice 1023 stays Unknown without Collect. Verified 501 and classifiable 502 expose Correct for the editor. Saved a note on 1701 and classified 502 as an advance through review and confirmation. No inferred units or balancing transactions. |
| Correct allocation or receipt | Web cashier, EN 613/614 and AR 603/604, receipt-link rows checked | Applied 60, moved 30 with two legs, refunded 20 and voided the separate duplicate in each language. Explicit release of 30 from invoice 612 on 613 verified in EN. A linked Edit URL leads to history with no submit control. Void only the duplicate. For wrong patient, amount, method or date, reconcile refunds and links first, verify the void, then record the correct payment once. No automatic reassignment. |
| Refund from an invoice | AR cashier, invoice 617, two receipts of 100 each | One selected Void action. Mismatch rejected. Refund 10, exact replay and acknowledged second refund 5 produced exactly two rows against 618, none against 619. Original 100 and remaining 90 displayed after the first refund. Check history retained the financial tab. Routed tests cover missing and substituted targets, conflicting reuse, independent tabs, binding loss, stale revisions and invalid reversal evidence. |
| Clinical, contract and provider sources | EN/AR document and Edit, web payout regression | Examination 19 showed one authorized examination link and none for the restricted viewer. Contract-linked 20 showed distinct advice without an unverified destination. A synthetic pending provider share of 40 on 100 survived metadata save, forged split and amount submissions and stale retry. No provider payout recalculation. |
| Restricted, wrong clinic and stale workspace | Web viewer, routed web and API, synthetic Control Plane switch | Viewer GET Edit and POST redirected with unchanged 705/1701. Other-clinic refund GET and write concealed on both transports. The stale Finance tab returned 404 with Control Plane context and exit form. |
| Navigation and eligibility | Patient and Finance ledgers, drawer, daily receipts, document and modal links | Applied search uses opaque scoped references on return. Patient 2 restored 101–105 of 105 filtered from 106 rows, focus and scroll in EN/AR. Tablet short ledger restored applied search, sort and focus. Finance restored dates, TXN search, ascending order, ten per page, page two, scroll and row 2501 after Correct and Edit. Daily receipts offered Correct on 2501 and withheld it on contract 2020. Daily paging retains the page and period. |

### Verification and outstanding scope

- Two private socket-only synthetic MariaDB 10.11.19 instances passed repository preflight. The loopback checkout used receipt-link writes enabled, checkout and invoice corrections disabled in that process only. Separate disposable fixture ownership was verified before routed PHPUnit tests. The clinic day changed during the run. The minimal schema lacks some optional dashboard tables. No dashboard acceptance is claimed.
- Private paired baseline and follow-up logs, HTML, screenshots, request timings and synthetic database evidence retained outside Git. Four patient-tab reads per pass had median 60.85 and 60.75 ms respectively. The same 52 document requests had median 33.15 and 29.0 ms and maximum 39.8 and 54.5 ms. All 26 editor GETs per pass returned 200. The 21 API PUTs had median server time 12.77 ms and the four targeted refund POSTs 19.58 ms. Local observations only, with no load or production inference.
- Chromium with sandbox enabled, EN/LTR and AR/RTL, cashier and viewer, 24 document returns. No horizontal overflow in 56 width checks at 1366, 768, 390 and 320 px. Workflow and interaction checks on the paged ledger and Finance passed. Final targeted GETs also checked the simplified linked screen, one Cancel and clinical permissions. Unsubmitted local filter text, expired references, every assistive technology and all translation combinations were outside this proof.
- PHPUnit passed 10 routed tests with 232 assertions in `Issue36FinanceWorkflowHttpTest` and 91 focused tests with 1,442 assertions across Issue36 payment, recovery, name search, ReceiptAllocationContract and ReceiptStatusConsistency. Standalone FinanceEditRetry, FinanceDaySummary (108), PatientHistoryReturn, ReceiptLinkView (37), Issue36RenderedChecks (62), SettlementReview, StandaloneReceiptProjection and LocaleCoverage (45 groups, 7,609 keys) passed. ReceiptLinkControls passed 8/8. PHP and JS syntax, diff whitespace and SaaS guardrails passed. Six existing Finance query line numbers moved with identical query text. Tailwind unchanged.
- No supported automatic undo of a mistaken historical refund or adjustment, payout reversal, clinical relinking, reconstruction of missing booking evidence or correction of ambiguous legacy allocations. Compare the receipt, invoice, signed source and actual cash or bank records, document the discrepancy and leave unresolved balances unavailable. Never issue a second refund as compensation. Positive contract navigation, paid provider settlement reversal, AR release, full replacement posting, all role permutations, invoice correction activation, expense/salary lifecycles and an app-wide regression run remain unverified here. Existing invoice note and expense workflows retain separate rules.

### Finance read costs • 26 December 2026

- On a mixed Daily page the 11 additional reads since `368598ff` break down into two for edit authority, four for invoice history, payments and booking evidence, and five for standalone payouts, payments, currency, audit and legacy refunds. The last five became reachable when Daily supplied the missing payment fields. Patient Financials added three edit checks (user, membership and grant), two invoice booking reads and a linked-payment evidence batch when needed.
- Compared with `5adfd97d`, Daily and the list reuse complete clinic-scoped standalone payment rows for reversal detection and eligibility. Daily requests only the invoice fields it consumes. The list uses the projection's separate all-history count alongside its dated count and reads the clinic day once. Patient Financials reuses Money Trail balances and all its children before display filtering. Separate expected currencies, link checks, permissions and locked writes are unchanged.
- Private socket-only MariaDB 10.11.19, routed in-process PHP tests, two warmups and 11 timed calls per size and route. At both 1 and 50 pairs of standalone payments and paid invoices, Finance queries fell from 45 to 44, list from 28 to 25 and patient from 86 to 83. At 101 pairs the first Daily page contained only direct receipts (41 to 40), with the same list and patient counts as before. At 50 pairs the Finance median was 92.19 ms before and 81.68 ms after. Sequential local timing varied across routes. These counts exclude cold setup and cannot be compared directly with web requests.
- The new mixed-ledger test reproduced duplicate reads and passed after the change, including a later refund against only one of two equal receipts, missing original currency and growth from 1 to 40 pairs. All 26 routed tests passed (626 assertions including concurrent replacement), as did 93 focused tests (1,433 assertions), standalone balance, Daily, receipt view and settlement checks, PHP lint, whitespace and SaaS guardrails. Eight query pins moved with identical text. Next, repeat the interleaved web comparison on the committed candidate.

## Issue 36 hardening (draft PR candidate) • 25 December 2026

Application commit `24c50ec7d90f3f7c7c1c8d0d24ab9521f1681332` (tree `d95d540b716fa3fad77631c5678d74cbfd56c7c0`, incremental over `dd687a3ec3b3c7429662aa78a83df6aff931084a`) on `fix/issue-36-finance-payment-corrections` from `33cf2f1f` (no production changes, no live migrations, no activation, no push yet pending review verdict). [Frontend guard](../scripts/ci/frontend_rebuild_guard.php) keeps deployed base `c2cd99065a58f6697001b4aace9f9a666c82e986` and pins reviewed application candidate `24c50ec7d90f3f7c7c1c8d0d24ab9521f1681332` (prior PR 35 pin `0eed4a0911c2b59d9c1acbcd46d01442bf404eb8` / `9a69a87c` preserved in history and [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c)). Pinned `public/assets/css/tailwind.css` unchanged (`0`-byte diff); scoped responsive tweak applied only to `public/assets/css/studio-patient-workspace.css`.

- **Finance changes:**
  - Shared posted-record edit lock (`ReceiptAllocation::directEditLockReason()` / `editLockMessageKey()`) enforced under lock in `Finance::update()` and `FinanceApiMutationService::updateFinance()` (`linked`, `unlinked_payments`, `classified`, `clinical_linked`, `posted`); metadata-only edits preserve financial terms, omit `required` on `service_type`, disable examination controls, remove the duplicate `metadataOnlyEditNotice` line on `studio_transaction_form.php`, write audit identity from locked `$before`, and skip `$restoreChoices` in `Finance::edit()` when locked so failed saves do not blank the patient or mask errors with `Finance.creationFields.patient_id`.
  - Batched `ReceiptAllocation::batchLedgerRestrictions()` across ledger/drawer, patient workspace, and daily receipts (`FinanceDaySummary::withAuthoritativeVoidStatus()`); batched `FinanceObligationReadService::invoiceActions()` prevents unknown-history invoices from advertising Collect in `getFinancesData()`. Fixed `"0"` search pagination parity (`PersonNameSearch::normalize()` + strict `$searchValue === ''`).
  - Per-`request_key` refund target bindings in `SettlementReview` (`studio_settlement_refund_targets` capped at 128 + `studio_settlement_refund_evicted`, separate from `studio_settlement_reviews` dialog cache): distinguishes targeted (`>0`), explicitly untargeted document (`0`), non-document (`-1`), `expired` (after targeted eviction), and `missing`; preserves bindings across two-tab opens on the same invoice; rejects **all** `'missing'`/`'expired'` new refund submissions regardless of `X-Studio-Settlement` header and rejects `'non_document'` on document requests (direct test callers register non-document contexts explicitly); defers `SettlementReview::submitted()` until after claim/target validation in `Finance::refundInvoicePayment()`; preserves completed replay handling even after clearing all session binding stores.
  - Shared original-receipt reversal evidence gate `FinancePaymentModel::reversalEvidenceIssue()` wired into `Finance::show()`, `Finance::voidInvoicePayment()`, `Finance::refundInvoicePayment()`, `FinanceSettlementRequestService::issue()` (mixed refund/void picker filter, passing `FinanceTransferService::SUPPORTED_CURRENCIES`), `app/Views/finance/show.php`, and `app/Views/patient/show.php` (passing `SUPPORTED_CURRENCIES` and `$parentBookedUnit`, checking receipt vs invoice booked unit match; bilingual `ReceiptLink.reasonReversalEvidenceMissing`): removes rate `1` / current-currency fabrication in `voidInvoicePayment()`, reconciles original currency/amount/rate against booked currency and `FinanceSettlementService::withinRoundingTolerance()`, validates custody compatibility, and preserves `FinanceBookedCurrency::verifyBooking()` / defensible booked balances (e.g., Invoice `#23`: `200.00 ILS` due while Receipt `#104` cannot be reversed with fabricated currency evidence).
  - Carried `return_to` across receipt corrections, `receipts_today`, `statement_results`, `money_trail_panel`, and `transfers`. Distinguished non-clinical `source_entity_type=contract`/other from clinical sources in EN/AR `ReceiptLink` strings while keeping internal `has_clinical_link` intact and linking only permitted examination records. Updated shifted line numbers in `docs/SaaS/guardrails/raw-tenant-queries.allowlist` (22 allowlisted matches, zero new raw queries).
- **Non-finance changes (separate writer, preserved):** Shared EN/AR whitespace-normalized full-name search helper `app/Libraries/PersonNameSearch.php` wired across `FinanceModel`, `AppointmentModel`, `ExaminationModel`, `PrescriptionModel`, `ProviderPayoutModel`, `TreatmentModel`, `UserModel`, `ActivityLog`, `ControlPlane/{ActivityLog,Search,Users}`, `Appointment`, and `Inventory`; stale-context 403 HTML/JSON recovery and Control Plane active multi-tab recovery (`TenantFilter`, `studio_status.php`); `users/show.php` payroll link gating and EN/AR `Studio`/`DoctorScheduleSettings` strings; responsive `public/assets/css/studio-patient-workspace.css` filter-strip layout for `320px @ 200%`. Existing `ActivityLog::api()` HTTP `200` denial contract preserved.
- **Test evidence (synthetic isolated only):**
  - Portable repository tests: [Issue36PaymentCorrectionTest](../tests/unit/Issue36PaymentCorrectionTest.php), [Issue36FinanceWorkflowHttpTest](../tests/unit/Issue36FinanceWorkflowHttpTest.php) (`PhaseBFixture` + `TestDatabasePreflight` — skips safely without a marked synthetic DB), [Issue36PersonNameSearchTest](../tests/unit/Issue36PersonNameSearchTest.php), [Issue36RecoveryAndPayrollGateTest](../tests/unit/Issue36RecoveryAndPayrollGateTest.php), [Issue36RenderedChecks](../tests/standalone/Issue36RenderedChecks.php), [ReceiptAllocationContractTest](../tests/unit/ReceiptAllocationContractTest.php), [ReceiptStatusConsistencyTest](../tests/unit/ReceiptStatusConsistencyTest.php), [SettlementReview](../tests/standalone/SettlementReview.php), [ReceiptLinkView](../tests/standalone/ReceiptLinkView.php), [FinanceDaySummary](../tests/standalone/FinanceDaySummary.php).
  - Verified runs on `24c50ec7d90f3f7c7c1c8d0d24ab9521f1681332`: complete 6-suite PHPUnit on isolated marked private MariaDB `10.11.19` (`127.0.0.1:3307`, `_test_db_marker` `safe_test_runner`, disjoint `default` DB) **97/97 tests, 1,564 assertions, 0 skipped, PASS** (incl. all 6 DB-backed `Issue36FinanceWorkflowHttpTest` cases: search `"0"` / unknown-invoice Collect gate, metadata-only edit + locked audit, 6 forged-field rejections, API `412`/`409`, sequential targeted refund/replay/`409`, two-tab + eviction/stripped-header + all-binding-stores-cleared + registered non-document + mixed picker incl. unsupported `'CAD'` + contradictory-rate void refusal); standalone (`SettlementReview`, `Issue36RenderedChecks` 62, `ReceiptLinkView` 37, `FinanceDaySummary` 106, `StandaloneReceiptProjection`, `LocaleCoverage` 45 groups / 7,602 keys / 0 errors) **PASS**; `node tests/js/ReceiptLinkControlsTest.cjs` **8/8 PASS**; `git diff --check`, `bash scripts/ci/saas_guardrails.sh` (0 DOM sinks, 1 group auth, 22 allowlisted raw queries, forbidden fonts pass), `tailwind.css` 0-byte diff, and `php spark routes` (146 matched `controlplane|api/v1|api/search` routes) **PASS**.
  - Private loopback routed HTTP verifier (retained outside Git in private AGY scratch `issue36_http_verify.php` + `issue36_http_router.php` because it hard-binds local scratch socket `/tmp/denta-i36-run/mysqld.sock`, port `13307`, loopback `127.0.0.1:18089`, and private MariaDB `10.11.19` datadir; run transiently with `LD_LIBRARY_PATH` and shut down after run): **79/79 PASS**.
  - Private SQL/CHECK/race/replay verifier (retained outside Git in private AGY scratch `issue36_sql_verify_1234.php` on checksum-verified `12.3.4-MariaDB` independent synthetic datadir): **60/60 PASS** (incl. 2 concurrent `mysqli` races; unchanged DB/CHECK layer).
- **Limitations / open items:** `tests/regression/administrator/run.py` requires `11.8.6-MariaDB` donor (absent on disk; verified on `10.11.19` and `12.3.4-MariaDB`). `ActivityLog::api()` HTTP `200` denial contract intentionally unchanged. Fixture notes-only save confirmed working after fixture corrected missing `activity_logs.updated_at`; `sa-tabB` `/controlplane/dashboard` logged two fixture-only `500` console errors (missing optional fixture column). Remaining P3 visual polish (sticky `.task-actions` footer overlap on mid-page scroll captures), final browser/RTL/320px/390px/200%-text sign-off, 101+ row click-through, and Huda's final review verdict remain open before push/merge.

## Standalone refund continuity • 25 December 2026

[PR 34](https://github.com/Bassamalsaqqa/dental-saas/pull/34) merged at `ae7417bf519c25b5c9aa2b22389b8f44c7de3db4`. [PR 35](https://github.com/Bassamalsaqqa/dental-saas/pull/35) merged and deployed Dec 25 at `9a69a87c2ca3384253c22ac3b5c7ec48ba4ed522` (tree `db5f3e4b69497177b74c9df678a019c95e3cc249`; 0-byte diff vs `214fab38`; [frontend guard](../scripts/ci/frontend_rebuild_guard.php) keeps app pin `0eed4a0911c2b59d9c1acbcd46d01442bf404eb8` / `c9bb41dd07bdf3afa07dc9b2ad863de7fdf31e16`). Record: [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c).

- **Contract:** Legacy refund entry redirects (`303`) to `/finance#refund-source`. Incomplete API refunds return localized `400`. `financecheckout.receiptLinksEnabled = false` returns **`403 RECEIPT_LINKS_DISABLED`** even with missing schema; `true` with missing/incompatible schema returns **`503 RECEIPT_LINKS_SCHEMA_REQUIRED`**. No generic refund or inferred receipt identity.
- **Verification:** Isolated `--receipt-links` (`20/1,218`), `--api` (`49/354`), `FinanceTaskEntry` EN/AR, MariaDB 11.8.6 rehearsal (`156` assertions), and native MariaDB 12.3.4 constraint/restart parity passed. Live cutover (`08:18:50Z` apply, `08:21:21Z` enable, `08:23:26Z` reopen, `08:25:05Z` post-reopen) ran only `LinkStandaloneReceipts` (`74→75`, `87→88`, `batch=66`, `0` links, 11 deferred absent) with zero live financial POSTs, 17 EN/AR routes, 93/93 CDN assets, 6 retired `404`s, unauth API `401`, `/activity-log/api` JSON denial (`302` HTML), 18 Chromium renders (`0` errors/5xx/overflows), 54 durable-storage digests matched at closeout, archive manifests `4/4,3/3,3/3,20/20`, CSRF logout (`ar` restored), `64/64` public postflight & `2.16 GiB` reclaimed (reported).
- **Remaining acceptance / next bounded task:** Monitor without synthetic writes; after any first write, pause via `financecheckout.receiptLinksEnabled = false` and keep link-aware readers. Address PR #35 **P2** in a separate follow-up (Finance search matches first/last/tx# separately, not full name; workaround: surname or receipt #). Still open: physical devices/printers, midnight/period close, global `PROCESS` visibility, single-location timing, 1 unexpired eligible legacy API token (`0` active in 30d), operator `/activity-log` HTML (`302`), and 11 deferred migrations.

## Evidence boundaries

### Money evidence and rollout

Run [the isolated runner](../tests/regression/administrator/run.py) serially with [prepared donor prerequisites](DEVELOPER_ONBOARDING.md). `POST finance/receipt-draft` stages only; `POST finance/{id}/receipt-link` previews and confirms under fresh locks. PR 34 R1–R13 invariants (full per-thread tables in `git show cb6d572d:docs/WORK_PROGRAM.md`):

- **R1–R2:** Same-day direct use requires clinic-today `paid_date` and `transaction_date`; older/drifted unlinked receipts require explicit `patient_advance`/`separate_income` classification and lock classified terms. Refunds attribute per receipt; ambiguous unlinked legacy refunds stay restricted.
- **R3–R6:** `Correct payment` supports atomic release+linked void/move/refund/apply with preview revision hashes (`SETTLEMENT_STALE` on mismatch); API refunds require `finance:create`+`view`+`edit` plus `patient_id` or `expected_revision`; switch defaults off (`403`) independently of table (`503`); `>100` open invoices page cleanly.
- **R7–R13:** EN/AR multi-source refund cap wording, localized API error envelopes, `320@200%` finance/receipt/transfer reflow, `MoneyTrail` separating gross/write-offs/reversals, effective void/refund status, batched Apply/Move payout exclusions, and Phone validation order.

Arabic test-data review steps: (1) duplicate payment → open invoice → duplicate receipt → «إلغاء دفعة سُجّلت بالخطأ» (no cash handed back); (2) separate receipt → «تصحيح الدفعة» → «ربط بفاتورة» (confirm once, no new payment); (3) «سجل النشاط» → read «عنوان IP المسجّل» (never infer missing IP).

### Booking evidence

[Reception](../tests/regression/ReceptionOffline.cjs), [registration](../tests/unit/PatientRegistrationNavigationRouteTest.php), and [setup](../tests/unit/DoctorIdentityWorkflowTest.php) cover phone-first lookup, shared phones, booking recovery, and missing providers/rooms. Selecting a visit keeps its stage unchanged; check-in, completion, and payment stay separate.

### Clinical evidence

[Handoff](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) uses linked exams, preserves stored chart/costs on unrelated drafts, rejects stale edits, and keeps signed records and prior narratives intact. See [CLINICAL_CURRENT_STATE](CLINICAL_CURRENT_STATE.md).

### Finance and stock evidence

[Settlement](../tests/unit/FinanceSalaryWorkflowHttpTest.php) covers stale requests, replay, receipt history, and currency (first full FX void uses original cents). [Daily inflow](../app/Services/FinanceCashReadService.php) separates cash from all methods; combined checkout stays off. [Platform billing](../tests/regression/PlatformBillingOffline.cjs) tracks separate partial settlements.

### Workspace and performance

PR 33 dev batching cut directory queries `967→30` (clinics) and `1,965→30` (users); across 24 local AR samples, median visit open fell `350→50 ms`, while **patient search p95 rose `379→811 ms`** and **new clinic p95 rose `534→1,098 ms`**. Repeat on representative devices/networks before production conclusions.

### Communications and administration

[WhatsApp](WHATSAPP_CURRENT_STATE.md) separates staff access, patient preferences, and provider setup; withdrawals survive number changes; live activation/dispatch need separate approval. [API](APP_API_CONTRACT.md) version checks are opt-in; legacy clients without versions cannot detect stale reads.

### Release status

[Role name uniqueness](../app/Database/Migrations/2026-12-20-000001_ScopeRoleNamesToClinic.php) remains pending (separate DB op; global index blocks cross-clinic duplicate names until rollout; rollback refuses conflicts). Never rename existing roles to force it.

### Issue 29 verification

[Historical baseline proof](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/WORK_PROGRAM.md#issue-29-verification) covers 77 applied definitions, 69 tables, and 37 foreign keys.

### Remaining product evidence

- **BASE-06/07, ENG-05, COM-02, REL-06:** Frequency, competitive timings, portal demand, support terms, and consented migration of records/balances/attachments remain unverified (`git show d10afd1b:docs/WORK_PROGRAM.md#remaining-product-evidence`).
- **DX-02, PERF-09:** Parity required before extracting Finance/Patient/legacy layouts; cache headroom, cron ownership, and concurrent web load remain open.
- **DX-07:** [NotificationCommands](../tests/standalone/NotificationCommands.php) covered 35 subprocess cases; invalid clinic args fail, omission still selects all clinics.
- **Human acceptance:** Observe older Arabic-speaking manager, English speaker, cashier, and clinician on real phones/workstations/printers (shared-phone family, moved visit, partial payment, chart/tooth/surfaces, meds, duplicate/void/refund, activity lookup). Historical journey count: 26/40 verified, 12 in progress, J35 blocked, J40 investigating; 288 views pending acceptance.

## Task index

Only **VERIFIED** counts as complete. Format for VERIFIED/NOT_APPLICABLE: `<40-hex commit> · <evidence link> · <outcome>`. For DEFERRED: `<gate> · <reason> · <re-entry condition>`.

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
|F01|IN_PROGRESS · SEC-02 global POST conversion (`5101d1ce`); remaining GET/HEAD map open.|
|F02|IN_PROGRESS · PERF-02 legacy imports removed (`cf2d4c0c`); full waterfall open.|
|F03|IN_PROGRESS · FIN-06 statement batches (`4de4ea33`); full-history scaling open.|
|F04|IN_PROGRESS · FIN-01 decimal cases and Dec 17 precision decision; preserve historical rates.|
|F05|IN_PROGRESS · SEC-01 CI 4.7.7 (`f3031454`); release compatibility open.|
|F06|IN_PROGRESS · PERF-03 offline shell/icon budgets; remote fonts, full routes and DX-03 open.|
|F07|INVESTIGATING · DX-02 extraction boundaries for Finance, Patient and layouts.|
|F08|IN_PROGRESS · SEC-04 CLI gates/local 404 checks; host rules unresolved.|
|F09|IN_PROGRESS · PERF-08 [release checks](PROJECT_STATE.md#recovery-and-evidence) passed 46 assets/138 URLs; wider cache/old-page compat open.|
|F10|INVESTIGATING · FIN-10–12 gaps in [finance state](FINANCE_CURRENT_STATE.md).|
|F11|IN_PROGRESS · CLN-06/08/10 gaps in [clinical state](CLINICAL_CURRENT_STATE.md).|
|F12|INVESTIGATING · API-03 [app contract](APP_API_CONTRACT.md) and compiled client need supported-consumer evidence.|
|F13|IN_PROGRESS · QA-01/02 scoped manifests; no full-suite inference.|
|F14|BLOCKED · UX-01 consented staff, physical touch and assistive tech open.|
|F15|OPEN · ENG-03 live WhatsApp transport and monitored pilot pending.|
|F16|IN_PROGRESS · PAT-03 matched history and limits in linked evidence.|
|F17|IN_PROGRESS · PERF-05 mixed directory and read parity in linked evidence.|
|F18|IN_PROGRESS · ENG-04 exact phone/shared selection/consent (`c979b3ac`); large-registry cost open.|
|F19|IN_PROGRESS · UX-04/CLN-05 recovery/treatment checks; stock-bearing edit replay open.|
|F20|IN_PROGRESS · PERF-05 detail hydration removed; picker scale/SQL open.|
|F21|IN_PROGRESS · PAT-01/02 registration and shared-phone review on isolated SQL; operator acceptance open.|
|F22|IN_PROGRESS · OPS-01 day list, keyboard, stages, missed-visit return; operator observation pending.|
|F23|IN_PROGRESS · PAT-01 permission loss/competing creates verified; duplicate-request replay open.|
|F24|IN_PROGRESS · ADM-03 tenant backup denial (`be9882f7`).|
|F25|IN_PROGRESS · ADM-03 fallback removal (`be9882f7`); browser/messaging open.|
|F26|IN_PROGRESS · CLN-04 keyboard/32 keys/frozen history/print HTML; clinical validation pending.|
|F27|IN_PROGRESS · SEC-04 local routing diagnostic sweep only.|

## Supplemental index

|IDs|State|Task anchors|Evidence boundary or gap|
|---|---|---|---|
|C01|IN_PROGRESS|BASE-01 BASE-06|Installed/recovery commits verified; historical feedback incomplete.|
|C02|INVESTIGATING|REL-01|[Coordination rules](../AGENTS.md) updated; AGY live invocation unverified.|
|C03|BLOCKED|UX-01|Representative bilingual operator trials outstanding.|
|C04|IN_PROGRESS|FIN-01 FIN-03 FIN-13|Posting/reversal/balances/history/reports/guards passed; combined checkout off.|
|C05|IN_PROGRESS|PERF-01 PERF-02|Paired local records; real hardware/delivery/full timing open.|
|C06|IN_PROGRESS|ENG-03|EN/AR activation/opt-out offline; live channel/pilot unverified.|
|C07|IN_PROGRESS|ENG-06|Linking/intake/quota/recovery/receipts isolated; live delivery gated.|
|C08|IN_PROGRESS|SEC-02 SEC-07|Print/file controls only; full matrix open.|
|C09|IN_PROGRESS|BASE-02|Tree count/delta measured; ownership/retention review incomplete.|
|C10|IN_PROGRESS|REL-03|PR 33 shipped; [release record](PROJECT_STATE.md#recovery-and-evidence). Role-name migration, WhatsApp, combined checkout deferred.|
|C11|IN_PROGRESS|BASE-01|One checkout; temp restore/cookies removed; pins/recovery/evidence retained.|
|C12|IN_PROGRESS|QA-06|Independent release checks passed; full product acceptance open.|
|J01 J02|IN_PROGRESS|SEC-05 ADM-04|Signed-in access/switching slices; reset/isolation matrix incomplete.|
|J03|VERIFIED|OPS-05 OPS-06 COM-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · First no-login doctor, sole room, saved hours, first booking.|
|J04|VERIFIED|OPS-02 OPS-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Room retirement kept history; 4 doctors/rooms parallel.|
|J05|VERIFIED|PAT-01 PAT-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · EN/AR search, shared phone, retained booking (simulated browser saves).|
|J06|VERIFIED|OPS-02 OPS-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · 3 decisions post-slot; reopened calendar matched.|
|J07|VERIFIED|OPS-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Contention/adjacency, 1 winner (stale slot intercepted).|
|J08|VERIFIED|OPS-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Scheduled date vs entry audit distinct; no stale charge/completion.|
|J09|VERIFIED|OPS-04 OPS-10|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Revisions/original evidence survived refusal, replay, reload.|
|J10|VERIFIED|OPS-08 ENG-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Cancelled/missed rebooked once; walk-in same-day.|
|J11|VERIFIED|OPS-01 OPS-09|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Stage progression + role boundaries.|
|J12|VERIFIED|OPS-06 SEC-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Suspension kept bookability; departure removed eligibility, kept history.|
|J13|VERIFIED|PAT-03 PAT-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Clinician updated contact without changing history/restricted finance.|
|J14|VERIFIED|CLN-01 CLN-02 CLN-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Booking, draft, signature, correction, hash, bilingual print.|
|J15|VERIFIED|CLN-01 CLN-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Visit-free records required eligible doctor distinct from creator.|
|J16|IN_PROGRESS|CLN-04 PERF-04|Keyboard chart recovery/interruptions passed; orientation, surfaces, physical print open.|
|J17|VERIFIED|CLN-05 CLN-06 CLN-11 INV-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Procedure, correction, stock, charge through replay.|
|J18|VERIFIED|CLN-09 ENG-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Staff consent kept signed content; kiosk under J33.|
|J19|VERIFIED|PAT-06 SEC-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · PNG/PDF upload, preview, recovery, private download, tenant refusal.|
|J20|VERIFIED|OPS-09 FIN-04 FIN-13|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · No-charge/seeded checkout; combined flow off.|
|J21|VERIFIED|FIN-01 FIN-02 FIN-03 FIN-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 2 partial receipts, separate accounts, 24.46 ILS remaining.|
|J22|VERIFIED|FIN-03 FIN-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Contention/reversal reconciled; changed retry denied.|
|J23|VERIFIED|FIN-06|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Full/filtered statements agreed across paging, print, CSV.|
|J24|VERIFIED|FIN-07 FIN-08 OPS-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · ILS/USD salaries separate from shares.|
|J25|VERIFIED|FIN-07 INV-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Stock, bill, cash, supplier, 14 ILS unpaid reconciled.|
|J26|VERIFIED|FIN-09 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 3 dated treasury views matched transfer legs/movements.|
|J27|VERIFIED|INV-01 INV-02 INV-03 INV-04 INV-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Movement balances, expiry, shortages, race, rollback, reorder.|
|J28|VERIFIED|FIN-05 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 5 dated figures, currencies, export permission verified.|
|J29 J30 J31|IN_PROGRESS|ADM-01 ADM-03 ADM-05|Role edits, settings, platform entry only.|
|J32|IN_PROGRESS|ENG-03|Synthetic only; live activation separate.|
|J33 J34|IN_PROGRESS|ENG-04 API-01|Kiosk/API boundary checks; client matrix incomplete.|
|J35|BLOCKED|MOB-01|Physical network interruption trial missing.|
|J36|IN_PROGRESS|COM-02|Synthetic patient preview/rejection/reconciliation; provenance/rollback unverified.|
|J37|IN_PROGRESS|BASE-03|Isolated CSV/replay checks; production delivery pending.|
|J38|VERIFIED|REL-01 REL-02 REL-03 QA-05|c2cd99065a58f6697001b4aace9f9a666c82e986 · [Recovery and evidence](PROJECT_STATE.md#recovery-and-evidence) · Dec 21 source release: 10,401 rows, 74/87, protected files, recovery bundle, bilingual pages, 339 asset responses/pass.|
|J39|IN_PROGRESS|PERF-01 PERF-05 PERF-07|Twenty HTML routes, paired patient/stock measurements; save-to-confirm/physical/human open.|
|J40|INVESTIGATING|COM-04|Supported demo and public claims unverified.|
