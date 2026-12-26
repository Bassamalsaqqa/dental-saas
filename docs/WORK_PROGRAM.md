# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) defines acceptance. [PROJECT_STATE](PROJECT_STATE.md) and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) govern release. Full historical test logs, R1–R13 tables, and matched perf series live in Git: `git show cb6d572d:docs/WORK_PROGRAM.md` and `git show c11a95fe:docs/WORK_PROGRAM.md`.

## Everyday clinic work · December 26 · [draft PR 38](https://github.com/Bassamalsaqqa/dental-saas/pull/38) · issue 36

The December 26 owner decisions govern this work. The previous milestone remains historical evidence. Base `beb41075` matches the recorded release. The earlier working copies retain their local changes. This branch incorporates their release notes and membership test edits. No live inspection or production change. Only new isolated synthetic databases received fixture DDL and selected migrations.

| Owner decisions | Branch evidence and remaining acceptance |
| --- | --- |
| 1A, 7A, 9A, 17A | Partial. EverydayAccount and Issue36PaymentCorrection cover clinic context, free credit, reversals and direct actions. A verified clinic visit can reach standalone corrections. Verified platform receipt application and audit attribution. Same-day staff rules and broader manager coverage remain open. The existing receipt workflow still handles each payment separately. |
| 6A, 10A | 6A tested offline on disposable MariaDB. testEvidenceRecoveryUsesBookingDaysAndPreservesForeignTender covers document and receipt evidence, conflicts, unchanged foreign tender, replay and tenant scope. Recovery requires explicit storage and clinic time zones. UTC crossing clinic midnight, malformed second proof rollback and conflicting evidence passed in 7 tests / 282 assertions. No live importer. 10A partial. Receipt details distinguish dates. No new backdating authority. See [evidence limits](FINANCE_CURRENT_STATE.md#everyday-branch--evidence-and-limits). |
| 3A | Partial. ReceiptHandoff verifies oldest-first ordering before pagination while statements retain their order. ReceiptLinkView checks EN/AR suggestions for up to two eligible invoices on the first page, a one-cent split, excess funds and blank retries. The existing review and confirmation remain mandatory. MariaDB confirmation and patient reload passed. Browser proof below covers overriding the suggestion and splitting across two invoices. The payment saves first. Distribution changes invoices only after review. |
| 4A, 8A | Partial. Eligible standalone payments support reviewed correction and same-clinic transfer. The operator needs patient access and finance create/edit/view, plus own same-day dates or manager authority. Explicit extensions, closed periods, other entry types and paid compensation remain open. |
| 2A, 14A, 16A | Partial. Reviewed lower invoice total, auditable document, cash-backed excess, refund and reuse tested in isolation. Higher prices, line edits, cross-role acceptance and fiscal document approval remain open. |
| 5A, 11A, 12C, 13B | Open. Invoice transfers, period controls and compensation need further implementation or verification. |
| 15A | Partial. Invoice creation and patient drawer support an amount or percentage before tax. EverydayAccount, FinanceCreationRetry, FinanceTaskEntry and StudioContextualPickerAndFinanceCalc cover rounding, existing reductions, retries and controls. Synthetic EN/AR browser forms showed 0.04 after 10% off 0.05, and 115.50 after 12.5% off 120 plus 10% tax. Switching to payment excluded percent mode. Switching back recovered ١٢٫٥٠ as 12.50% and both languages displayed an inline error for 100.01%. Verify locked writes, reload, reports and individual selling prices separately. |
| 18A | Partial. Reused editable refund reasons for correction previews, returning applied credit and treasury reversals. Receipt release, deletion and refund already offer reasons. Optional detail stays in the same reason field. Transfer between patients remains open. Loading the navigation helper fixed a pre-existing standalone transfer test failure. |
| 22A, 23B, 24C | Partial. PhaseBEditSlotPreservation and PhaseBSlotTransport cover both selection orders, no silent single choice, presets, custom duration, recovery and invalidation. Existing server limit remains 1–480 minutes. Verify locked saves, conflicts and preserved legacy visits in MariaDB. |
| 19A, 20A | PatientRegistrationNavigationRouteTest passed 14 cases / 402 assertions on the disposable projection, including shared numbers, permission changes and rollback. Short registration needs nullable phone, date of birth and gender. Other schemas retain the required fields. The proposal remains outside migration discovery. Required and nullable MariaDB schemas, a second run and preservation of the required-field row passed on synthetic data. Shared family phone and name matching tested on synthetic records. |
| 21A | Partial. For staff with patient view and create access, the dialog stages details in the session for 15 minutes. Only an accepted slot reaches patient insertion in the appointment transaction. Synthetic EN/AR dialog tests used a mocked response. ClinicOnlyBooking mocks registration and checks conflicts, changed scope, failed commit, retry and reuse. Intake now expires only after successful commit or the 15-minute limit. MariaDB testStagedRegistrationSurvivesBookingRollbackAndLostConfirmation forces the appointment audit to fail after intake, verifies no extra patient or slot, retries successfully, then restores the pre-commit session and rejects another slot. Concurrent intake remains to verify. |
| 26A | Partial. AGY recheck at 72a10202 led to same-day checkout duplicate prevention, conflict review and lock handling. Routed walk-in and checkout suite passed 14 tests / 887 assertions. The queue remains clinic-day scoped. One Booked filter covers scheduled and previously confirmed appointments in the dashboard, calendar and directory. Exact old links and status evidence remain intact. The visit page no longer asks staff to confirm a booking. SQLite verifies list and count with amendments and tenant separation. Today goes directly from Arrived to Start visit. Historical Ready visits remain actionable. Other stage automation remains open. |
| 31A | Partial. An optional setting per doctor is reviewed against the clinic and active room list. EN/AR synthetic booking checks showed room 32 only after selecting the doctor. An explicit click chose it. Room 31 selected first survived doctor changes. Settings access denial, revision and markup have focused checks. MariaDB save, reload, concurrent changes and retirement still need proof. |
| 41A | Partial. The existing Users and ClinicMembershipService paths support a doctor without credentials and later login. AppointmentDoctorSetup checks the form and return journey. DoctorIdentityWorkflow passed on isolated SQL, including login on the same identity and EN/AR booking with one explicitly chosen doctor and room. |
| 25A, 27B, 28A, 29A, 30C | Partial. The SQL visit journey below covers a single invoice and receipt. A confirmed start opens the visit exam, duplicate saves are blocked and a checkout override cannot replace an exam. AGY found cancelled and deleted records could obstruct replacement. Nine MariaDB routing cases passed (593 assertions) after excluding these records from active exam selection. A visit now reuses exactly one matching exam. Treatment writes recheck patient, status and visit under lock. Completion promotes the charge, invoice claims check completed care under lock and the patient Treatments tab prints a scoped estimate without posting debt. Walk-ins and patient estimates now have browser proof below. Cross-visit selection and versioned corrections remain open. |
| 33B | Implemented on the tested signed schema. RoutedStockMovementEvidence recorded −2, rejected further manual subtraction, received one then four and left three in the new lot. ClinicalStockRollbackAtRealWriteBoundaries verified concurrent posting, rollback and cost entries. Four EN/AR doctor-to-cashier cases include a deficit, responsible user and cost. AGY follow-up found a hidden warning and an unknown balance after replenishment. The redirected history now renders the warning and the batch query returns three available units. Verify installed schema compatibility before release. |
| 34A | One purchase commits the stock movement, supplier bill, initial payment and audit together. Stock-only and later billing remain available. The routed suite passed 18 tests / 1,828 assertions including rollback before commit, dropped confirmation and replay. [Arabic mobile entry](ui-evidence/everyday/purchase-ar-mobile.png) and [result](ui-evidence/everyday/purchase-result-ar.png), [English stock](ui-evidence/everyday/purchase-stock-en.png) and [bill](ui-evidence/everyday/purchase-bill-en.png) show 125 × 8 ILS, 400 paid and 600 due. The combined purchase now keeps exact bill cents separately from the rounded unit price. The movement correction assigns spare cents to the first units once. The stock catalogue still estimates using current unit price. It is not a historical cost ledger. The receipt shows actual total cost. Twenty routed tests / 2,104 assertions include 3 units at both 100.00 and 100.01, failed commit, acknowledgement loss, replay and successive quantity corrections. On a 390px phone the unpaid form shrank from [2,494 px](ui-evidence/everyday/purchase-before-en.png) to [1,472 px](ui-evidence/everyday/purchase-after-en.png). Real browser [bill before](ui-evidence/everyday/purchase-result-before-en.png), [100.00 bill after](ui-evidence/everyday/purchase-result-en.png), [stock receipt](ui-evidence/everyday/purchase-stock-ar.png) and [100.01 Arabic bill](ui-evidence/everyday/rounded-bill-ar.png) used 40.00 paid. |
| 35A | Partial. The ledger dialog records a fully paid ordinary expense in the clinic currency. FinanceTaskEntry, FinanceCreationRetry and FinanceSalaryProviderAccounting cover four required fields, optional details, retained request key, date and exact payment. Use the full page for payroll, inventory, foreign currency, partial and unpaid bills. Full supplier bill replay after lost confirmation kept one 400 payment against 1,000 and 600 outstanding. A changed payment returned 409. Quick dialog attachment and drawer reload remain open. |
| 36A, 37A | Optional shared cash count implemented on the isolated fixture. The operator, local time, opening, expected, counted and difference persist without changing posted balances. Separate drawers remain open. |
| 32A, 39A, 40A, 42A | Open. Treatment defaults, role-specific visibility, combined roles and subscription recovery need implementation or verification. |
| 38A+C | Partial. Monthly grouped reads reconcile linked payments, refunds and voids on sparse and continuous ranges. ReportPagingTest verified 255 receipts totaling 510.00 in EN/AR drill-down. One grouped receipt query replaces two or three, including a partial month across year end and exclusions. Profit completeness remains open. |
| 43A | Partial. Invoice creation records the booked discount and percentage when applicable. Only finance viewers with an available clinic record see it in the activity API and readable export. EN/AR tenant and platform export fixtures exercise actor name filtering, privacy and permissions. Cross-role audit writes, before/after coverage and reload remain open. |
| 44A, 47A, 48A | Partial. Synthetic account and booking views checked in EN/AR at 390, 768 and 1366 px with no page overflow. AGY mobile source review found cramped controls and stale intake confirmation. After fixes, synthetic booking dialogs at 360, 390 and 768 px reserved 48 px beside clear buttons in both directions, with no horizontal overflow. StudioContextualPickerAndFinanceCalc covers both 422 patient review shapes. No physical device trial yet. Full keyboard, device and return journeys remain open. |
| 45A, 46B | Partial. StudioVisitAccess checks seven permission mixes in EN/AR, primary and More order and active destinations. DashboardQueueCounts exercises five role combinations in SQLite. The stats and chart endpoints now skip ungranted reads. Withheld values are null or empty series. The dashboard template and mocked controller checks cover 34 cases. Verify installed roles and actual plan entitlements before acceptance. |
| 49A | Open. Platform administration still needs cross-role acceptance. |

**Provider payouts after 252e3a5c · groundwork for 12C and 13B.** Consolidated inline payments, removal checks and balance updates. A new inline payment avoids a second payout fetch, payment read and status update. The same 15 routed cases passed before and after. The expanded provider and direct-payment run passed 21 / 942. Standalone checks passed 47 round trips, 10 JS preview tests and nine money tests. AGY identified a one-second timestamp mismatch, an upward-repair regression and a rounding difference. A single timestamp now ties each inline payment to its payout. A 10% share of 1.15 rounds to 0.12 while a historical void of 0.11 keeps its cents. The production source diff from beb41075 is +4,926 / −9,451 lines. Collected versus completed earning bases and manager choices for overpayments remain open.

**Tab counts after aedb08dd.** Reused complete timelines as before. Other pages now read the three clinical tab counts and active treatment count in one database statement. The same 25-receipt fixture used 51 overview queries and 62 finance queries (previously 51 and 64). Response sizes were unchanged at 120,757 and 230,280 bytes. Seven warm reads each gave medians of 51.76 ms and 56.03 ms versus 46.28 and 63.64 ms on this shared host. The unchanged overview varied between runs. The clinical suite passed 63 cases / 2,928 assertions and the routing, account and treasury sample passed 13 / 560.

**Invoice price and excess credit after a06d1dfb · 2A, 7A, 14A, 16A, 17A.** Only the disposable testing environment used a configuration double for the operational correction capability. The release setting remains off. The migration ran against isolated synthetic data. A clinic administrator posted 8,600 and applied separate 800, 500 and 390 payments. The [old review](ui-evidence/everyday/price-review-before-en.png) was 1,140 CSS pixels high. The [new review](ui-evidence/everyday/price-review-en.png) was 644 at 1,366 width. The [Arabic mobile preview](ui-evidence/everyday/price-review-ar.png) showed the new 1,500 price and 1,690 applied. After issuance [190 became credit](ui-evidence/everyday/price-credit-ar.png), and [refunding 190](ui-evidence/everyday/price-refund-ar.png) cleared it. [Reducing the price again](ui-evidence/everyday/price-issued-en.png) left another 100 credit. The operator explicitly released 100 from the receipt and created another 100 invoice. [Before applying](ui-evidence/everyday/price-release-en.png) both the debt and credit were visible. [After applying](ui-evidence/everyday/price-reused-en.png) both balances cleared. The original invoice still stored 8,600. The second document did not embed the first snapshot.

ReceiptAllocationTest::testPaidPriceCorrectionPreservesReceiptsAndShowsExcessOnce passed both direct and linked cases with 82 assertions. Each returned 90 and reused 100, yielding 1,690 gross, 90 refunds and 1,600 net. Replays and an altered preview amount were covered. Both AGY reviews informed currency labels, zero-price handling, permission checks, unavailable provider reads, corrected unpaid status and routed coverage. Platform approvals still require a current authorized approver when issuing. The clinician and cross-operator journeys remain unverified. A mixed or unsupported history remains restricted. A linked release from a corrected invoice is limited to the available excess. The browser captures precede the final credit label and unpaid status refinement. All 39 receipt and treasury tests passed with 2,051 assertions. The clinical regression passed 63 cases / 2,928 assertions. A separate routed profile passed 13 / 560 with 51 overview and 64 finance queries.

**Shared cash count after fa148c3a · 36A, 37A, 43A.** [The local comparison](ui-evidence/everyday/drawer-before-ar.png) now supports [saving an observed difference](ui-evidence/everyday/drawer-result-ar.png) and [recounting](ui-evidence/everyday/drawer-result-en.png). Arabic phone and English desktop used synthetic staff. A separate mixed-method browser run saved 200 opening + 100 cash, excluding 800 on card. SQL showed 300 expected, 295.50 counted, −4.50 difference. A recount is a new observation and never a balancing payment.

AGY review prompted full request lookup across earlier counts, shared clinic locks, scoped reporting permissions, consistent history reads and actor/time display. The routed count and ledger selection passed 6 cases / 168 assertions, receipt and treasury 37 / 1,969 and supplier/stock/checkout 24 / 2,361. Standalone checks covered 108 day and 291 transfer assertions. No concurrent physical count trial. Rechecked synthetic HTTP reads with 25 payments plus invoice at 51 overview queries and 64 finance queries vs 69 and 78 originally. Finance rose four from the interim 60 after manager eligibility and independent clinical counts. Wall time varies with concurrent CPU load.

**Walk-in admission after 25eab658 · 23B, 24C, 25A.** The [old booking dialog](ui-evidence/everyday/walkin-dialog-before-ar.png) needed a separate mode change. [Today](ui-evidence/everyday/walkin-direct-ar.png) and Appointments now open [arrival directly](ui-evidence/everyday/walkin-direct-form-ar.png). [Earlier assignment](ui-evidence/everyday/walkin-assign-before-ar.png) became [two aligned selectors](ui-evidence/everyday/walkin-assign-free-ar.png). Starting the first visit opened the exam. From a different calendar date, [the next arrival](ui-evidence/everyday/walkin-admitted-en.png) joined today while all chairs were occupied. [English desktop](ui-evidence/everyday/walkin-unavailable-en.png) and [Arabic phone](ui-evidence/everyday/walkin-unavailable-ar.png) showed zero available and retained both mandatory choices. EN/AR routed tests passed 16 cases / 953 assertions. Legacy schema passed 2 / 72 before wording refinements and still requires a reservation. AGY review prompted clinic-day recovery links, availability scoped to the whole visit and recovery from unavailable hints. Locked conflict checks remain authoritative.

**Payment changes after 3a62c65b · 1A, 4A, 7A, 8A, 17A, 38A+C.** In a synthetic clinic administrator browser session, [390 became 400 on card](ui-evidence/everyday/payment-edited-ar.png). [The account](ui-evidence/everyday/payment-edited-account-ar.png) kept its other receipts. After applying 400, [transfer review](ui-evidence/everyday/transfer-review-en.png) showed the invoice returning from 8,200 to 8,600. [Confirmation](ui-evidence/everyday/transfer-posted-en.png) left [7,300 due after credit](ui-evidence/everyday/transferred-1-en.png) and [400 credit at destination](ui-evidence/everyday/transferred-2-en.png). [Overview](ui-evidence/everyday/after-transfer-overview-en.png) reconciled 1,700 less 85 to 1,615. Captures precede the review refinements to labels, account and date presentation.

Isolated MariaDB passed 37 receipt and treasury tests (1,969 assertions) and 16 routed regressions (484 assertions). The platform visit used the actual impersonation route in the HTTP harness. It covered a prior-day payment, original collection reversal, current-day release, audit identity and replay. Huda and AGY findings led to preserving the payment account, enforcing attestation on unclassified older funds, linking replacements on reload and separating corrected totals from gross statement events. A prior-period void alone can yield a negative corrected total. The finance tab defers clinical history to its own tabs. The 40-pair case now uses no more queries than one pair.

**Patient money after a4bf5428 · 1A, 3A, 9A, 17A.** The [two payment actions](ui-evidence/everyday/receipts-before-en.png) became [one](ui-evidence/everyday/receipts-net-en.png) with [review or keep credit](ui-evidence/everyday/receipts-choices-en.png). PatientLedgerActions now supplies the row actions and reasons for both receipt types. Separate checks at write time remain mandatory. With a synthetic clinic administrator on Arabic mobile, two explicit credits and leaving the third payment at the review step gave [6,910 owed, 8,600 outstanding and 1,690 available](ui-evidence/everyday/receipt-credit-ar.png). The original amounts were 800, 500 and 390 ILS. In another run, [deleting 390](ui-evidence/everyday/receipt-deleted-en.png) left 7,300 due. Re-entering it and [applying 390](ui-evidence/everyday/receipt-applied-en.png) left 8,210 outstanding with 1,300 credit. Arabic desktop [release review](ui-evidence/everyday/receipt-release-review-ar.png) and [saved release](ui-evidence/everyday/receipt-released-ar.png) restored the original balances. After adding a second 100 invoice, [reviewing a 290/100 split](ui-evidence/everyday/receipt-split-review-ar.png) and [confirming it](ui-evidence/everyday/receipt-split-ar.png) reduced the invoices to 8,310 and zero. Full platform-admin browser proof, transfers, editing and excess credit remain open.

The 36 receipt and treasury tests passed with 1,920 assertions, plus 8 routed ledger cases with 245 assertions. AGY review led to rechecking permissions and eligibility before committing a requested allocation, retaining the selected credit on retry and offering invoice selection when splitting is unavailable. A check payment in the browser showed that alternative. The JS handoff suite passed 20 tests. The disposable browser plan denied the restricted reports page as expected. Reconciliation below used the permitted dashboard and isolated database.

**Purchases and account selection · 34A, 35A, 37A.** Cash to transfer to card previously kept the cash box. The automatic account now follows the method until an operator chooses an account. The [Arabic transfer purchase](ui-evidence/everyday/purchase-bank-posted-ar.png) and three English purchases persisted 40 bank transfer, 25 card, 12 cash and an explicit 8 checks on hand. The [finance overview](ui-evidence/everyday/liquidity-summary-en.png) and stats endpoint reported 85 paid, −85 recorded funds and 315.01 outstanding on 400.01 billed. Huda Gmail and AGY identified rounding risks during use, returns and corrections. For a single receipt into empty stock with complete costs and unchanged price, usage now draws from its remaining exact cost. Mixed, repriced or incomplete histories retain catalogue estimates. Stock quantity corrections still do not reverse supplier bills or past expenses. The expanded routed regression passed 24 tests / 2,361 assertions, including repeated withdrawals, an unused return, a final receipt correction and missing movement cost.

**Layout consolidation after d94e76aa.** With auto-routing off, the email-template and notification directory routes already redirect. Settings owns the email editor and Studio owns the notification menu. Removed the obsolete GET handlers, two layouts and their private modal trees. Diagnostic pages use Studio. Both save routes and notification APIs remain. The application and public source diff from beb41075 was +3,112 / −8,479 lines (5,367 fewer). Public JS, dependencies, pinned CSS and historical evidence are unchanged in this step. Use Git at d94e76aa for the former views. Existing public script URLs remain pending a separate compatibility check.

Nine isolated SQL and diagnostic tests passed with 256 assertions. Booking dialog ownership, immutable edit patient labels and provider options now use real routes. LayoutAssetsOffline passed 30 local Chromium cases at 390, 768 and 1280 in EN/AR. PlatformSearchPrivacy, NotificationVisibilityStandalone, OptionalLayoutAssetsStandalone, AssetVersionStandalone and PatientRegistrationContext passed. The older tenant layout and modal observations below are historical.

**Payment correction consolidation after 944f6ab1.** Web refund and void share the same locked request, receipt insertion, settlement synchronization and audit. Payment, correction and write-off share the commit and response path. Fourteen routed MariaDB cases passed (1,580 assertions), including duplicate void, targeted refund, mixed-method partial receipts, waiver, invoice and bill retry. Finance.php lost 213 lines net. Application and public paths are eight lines below beb41075 and 717 below 5f5f646f. Test and evidence growth is separate. The offline gates passed.

**Walk-in through settlement (24C, 25A, 27B, 28A, 29A).** On the proposed WalkInArrival schema a walk-in enters Arrived at clinic time without occupying a chair. [Arabic intake](ui-evidence/everyday/queue-no-chair-ar.png) and [busy-room queue](ui-evidence/everyday/chair-busy-ar.png) at 390px show a second arrival alongside an active visit. [Doctor and room selection](ui-evidence/everyday/assign-chair-ar.png) is mandatory on start. [Conflict recovery](ui-evidence/everyday/chair-conflict-ar.png) keeps the patient waiting. Browser verification also started the first visit, opened the linked examination and saved a draft. The proposal is outside migration discovery. Without it, the legacy walk-in still requires resources on admission, tested separately (2 tests / 72 assertions).

EN/AR routed scheduling and care including conflict, retry, retained arrival, stale submission, examination and legacy unassigned reservations passed 16 tests / 949 assertions on disposable MariaDB. The proposal ran twice without changing existing bookings. Receipt/treasury passed 35 tests / 1,908 assertions. A second AGY review confirmed the visit identity and zero-credit fixes. Scoped view parity including consecutive support visits passed 4 tests / 159 assertions.

**Earlier workflow evidence, before the arrival proposal.** With synthetic data on local MariaDB, Chromium at 390 px showed [Arabic intake and visit details](ui-evidence/everyday/walk-in-mobile-ar.png), [confirmation](ui-evidence/everyday/walk-in-saved-ar.png) and [one waiting patient](ui-evidence/everyday/walk-in-queue-ar.png). The first fixture lacked the note addenda table. After rebuilding the disposable schema with the clinical governance migration, a fresh run went from [examination](ui-evidence/everyday/walk-in-exam-ar.png) to a [150.00 ILS estimate](ui-evidence/everyday/walk-in-quote-ar.png). Completing the treatment exposed the invoice action. In English, [50.00 received](ui-evidence/everyday/walk-in-partial-en.png) left 100.00. At 768 px the [second receipt](ui-evidence/everyday/walk-in-paid-en.png) and [completed Arabic visit](ui-evidence/everyday/walk-in-completed-ar.png) both showed zero due. No combined checkout flag was enabled.

A [second walk-in hit a room conflict](ui-evidence/everyday/walk-in-conflict-ar.png). The same staged registration succeeded at an available time. After arrival and visit start, [Save and add treatment](ui-evidence/everyday/save-and-treat-ar.png) carried the patient, exam, doctor and appointment straight into the treatment form. This removes the two intervening clicks on Examinations and View seen in the first run. [Invoice creation](ui-evidence/everyday/invoice-label-ar.png) now names its action. No horizontal page overflow was measured in these mobile steps. AppointmentTransitionRoutingHttpTest and ClinicalHandoffWorkflowHttpTest passed 13 focused cases (875 assertions).

**Independent review of 6e3126dd.** Both AGY reviewers checked the branch. Duplicate source charges and prior manual billing now block readiness across the workspace, checkout and invoice claim. Checkout distinguishes a captured charge from one ready to invoice. Unsupported quote currencies block printing. Non-contention database failures propagate. Twenty-one isolated SQL cases passed (1,009 assertions). The [390 px provider drawer](ui-evidence/everyday/provider-mobile-en.png) showed 20.00 paid on a 100.00 ILS preview. Saving produced one pending 100.00 invoice and a 20.00 provider entry. BaseController sets the clinic runtime timezone before provider fields render. Legacy charge status submissions remain compatible, with the locked treatment controlling completion. The direct concurrency test covers both lock orders. The routed stale edit is separate.

**Shared controls and staff checks.** One provider allocation script serves the drawer and full form. Four membership mutations share a locked authority check. The provider preview suite passed 10 cases. A second isolated MariaDB run passed 53 cases (1,930 assertions) including membership changes, doctor identity, provider recovery and overlapping booking and charge cases. These counts are not additive. Application and public paths are 95 lines smaller than 19ecab7f and 643 smaller than 5f5f646f, still 66 above beb41075. This is a source measurement only.

**Clinical and booking checks after 19ecab7f.** 61 disposable MariaDB cases passed (2,915 assertions) across FinanceSalaryWorkflowHttpTest, ClinicalHandoffWorkflowHttpTest, ClinicalFinanceBridgeTest and AppointmentCheckoutServiceTest. They cover missing, cancelled, multiple and unrelated exams, competing edit and invoice locks, EN/AR estimate content and denial without finance access, pre-completion rejection, completion, stock and collection. The visit journey inserts a synthetic linked exam. The exam-entry cases are separate. Browser evidence for this combined workflow remains open.

**Results.** Supplied invoice positions and receipts give 6,910.00 ILS due before and after application and release. An exact 500.00 void gives 7,410.00 due and 1,190.00 retained. A one-cent mismatch withholds the net. These are read-model checks. The earlier full-name refund search concern already has a shared finance predicate in `dd687a3e`. Its isolated SQLite regression passed English, Arabic, literal percent and clinic separation checks.

**Review.** Two independent read-only reviews through `c1ebf598`. Fixed mixed refund units, restricted zero balances, stale form context, Arabic room guidance, malformed amounts and duration feedback. Large ledgers reload on tab activation. Keep the requested delete wording with explicit audit retention and no cash return. The subsequent patches, currency preview and exact void check have local tests only.

Two subsequent AGY reviews through `fea83a8b` and `d04d72d0` informed allocation retry and intake fixes. A separate AGY review of mobile booking through 0994921e and recheck of booking and invoice controls through 6d9f461f led to clearer error recovery, larger tap areas and Arabic decimal support. The recheck confirmed clear-button spacing and stale patient removal. AGY also reviewed ledger sorting and reasons at 24aa9e2f. The return prompt now asks specifically why the credit is being returned. EN/AR synthetic browser checks retained typed details after choosing a quick reason. The final AGY source recheck of 928d2f86 found no blocking issue in return wording or discount visibility. Local follow-up covered zero and out-of-range metadata and fixed-amount export permissions. Browser fixtures using the production picker and synthetic 422 responses cleared the rejected selection and linked both errors to the visible patient search. Reviews cover specific workflows only.

**Measurement.** Against the base, the patient show template lost 48 lines. Through invoice audit presentation, application and public sources added 1,558 and removed 849 lines overall. Views shrank by 181 lines. The 14 changed public assets grew from 251,195 to 257,022 bytes uncompressed. Dependency lockfiles did not change. A contextual room change issued one request instead of two in the JS harness. A classification batch of up to 500 uses one query. Same-machine PHP 8.4.29 CLI with OPcache, four synthetic rows in FinanceReceiptPresenter account mode, six alternating runs per version and language, ten warmups then 100 renders per run. Median of run medians rose from 69 to 99 µs EN and 73 to 100 µs AR. HTML grew from 12,099 to 13,880 bytes EN and 12,623 to 14,366 AR. This excludes SQL, HTTP and the surrounding patient page. No overall speedup established.

**Ledger measurement.** Against 091896c5, ascending amount with 5,000 synthetic settlement rows and no text filter took 5.07 ms before and 1.82 ms after for the first 100 rows. Five alternating pairs of PHP CLI runs with OPcache, five warmups and 30 samples per run, median of medians. All ten outputs matched byte for byte at 206,420 bytes. Excludes database and browser. FinanceLedgerReturn covers both source-column layouts, page state and numeric ordering in EN/AR. Its old table mocks lacked hasAttribute and two checks failed until the mocks supported both layouts.

**Expense measurement.** Use `php tests/standalone/FinanceTaskEntry.php --render en quick` and repeat with `full` and `ar`. The expense template went from 21 non-hidden controls to 8, four initially visible. EN HTML 9,759 to 3,893 bytes and AR 11,270 to 4,130 bytes. Fresh EN and AR dialogs focused amount, rejected empty input, and accepted a synthetic 12.34 cash payment with no horizontal overflow at 390, 768 and 1366 px. No POST was sent.

**Repository and evidence.** The implementation checkout is about 91 MB. Retain the two earlier working copies (202 MB and 163 MB) with uncommitted edits, and about 1.6 MB of synthetic browser evidence. Both local candidate branches (clinicday-20261221 at c2cd9906 and pr32-20261219 at d10afd1b) have zero unique commits against origin/main. They remain recovery references. Recheck worktree ownership, local diffs and branch ancestry before separately authorized retirement. A branch can be recreated from its recorded commit. That does not recover uncommitted work. Feature branch pushed for review. Existing work retained and issue open.

**Browser evidence on isolated MariaDB.** Signed in, registered a synthetic patient without a phone, opened their profile, switched to Arabic, recorded a cash advance of 125.00 ILS, and reopened the account in English. Both showed 125.00 available and zero invoiced. Screens contain synthetic values with a shortened clinic label. The comparisons start at 86a0ed6d for the profile and before the drawer changes for payment. No page overflow at the sampled widths. The initial dashboard reported booking unavailable on the partial fixture, so this run does not verify scheduling.

| Screen | Before | After |
| --- | --- | --- |
| English profile, 1280 px | [Two unnamed missing values](ui-evidence/everyday/patient-en.png) | [Contact summary](ui-evidence/everyday/patient-en-after.png) |
| Arabic profile, 390 px | [Missing values](ui-evidence/everyday/patient-ar-mobile.png) | [RTL summary](ui-evidence/everyday/patient-ar-mobile-after.png) |
| Arabic payment, 390 px | [Redundant retry and required service](ui-evidence/everyday/advance-before.png) | [Amount, method and optional details](ui-evidence/everyday/advance-after.png) |
| Same saved credit | [Arabic mobile](ui-evidence/everyday/credit-ar.png) | [English tablet](ui-evidence/everyday/credit-en-tablet.png) |

Seven warm same-origin browser requests to the empty patient profile around the header change measured median 51 then 58 ms and 112,273 then 112,181 response bytes. No timing improvement established. After review, seven routed report, stock and checkout checks passed with 621 assertions, and nine supplier, expense, refund and void checks passed with 627 assertions. The latter include explicit selection of the remaining foreign-currency receipt.

**Reproduce offline** from the branch root with existing dependencies.

```bash
unit=(php vendor/phpunit/phpunit/phpunit --no-coverage --no-logging --do-not-cache-result)
"${unit[@]}" tests/unit/{BookingCurrencyReview,EverydayAccount,MoneyTrailCurrency,ReceiptStatusConsistency,ReceiptAllocationContract,Issue36PaymentCorrection}Test.php
"${unit[@]}" --filter testFinanceModelSearchPredicatesGenerateSafeFullNameSql tests/unit/Issue36PersonNameSearchTest.php
"${unit[@]}" --filter 'testPreferredRoom|testOnlyMissing|testRetiredSettings|testBookingSettings|testDynamicScheduling|testClinicHours' tests/unit/BookingResourcePresenterTest.php
node --test tests/js/{FinanceReceiptTest,ReceiptLinkControlsTest,FinancePaymentEntryTest}.cjs
for f in PhaseBEditSlotPreservationTest PhaseBSlotTransportTest StudioDoctorPickerTest AppointmentRebooking; do node tests/js/$f.cjs || exit 1; done
php tests/standalone/ReceiptHandoff.php
php tests/standalone/ReceiptLinkView.php
"${unit[@]}" tests/unit/ClinicRoomLifecycleTest.php
"${unit[@]}" --filter 'testClinicHoursShowDoctors' tests/unit/Batch1UnusedHydrationAndMiniSvgTest.php
php tests/standalone/StudioVisitAccess.php
php tests/standalone/DashboardQueueCounts.php
"${unit[@]}" tests/unit/DashboardTodayTableTemplateTest.php
"${unit[@]}" --filter 'testDashboardGetStats|testDashboardChartFailure|testDashboardIndexSkips' tests/unit/{Batch1UnusedHydrationAndMiniSvg,DiagnosticContainment}Test.php
php tests/standalone/FinanceTaskEntry.php
php tests/standalone/FinanceCreationRetry.php
php tests/standalone/FinanceEditRetry.php
php tests/standalone/FinanceTransferContract.php
php tests/standalone/InvoiceCorrectionDocument.php
node --test tests/js/{FinanceCorrectionReasonTest,FinanceLedgerReturnTest,ReceiptHandoffTest,StudioNativeCreatePresetTest,FinanceVoidTest,FinanceDayCount,PatientRecoveryTest}.cjs
"${unit[@]}" tests/unit/FinanceSettlementRequestSchemaTest.php
"${unit[@]}" --filter 'testQuickExpense|testSalaryExpense' tests/unit/FinanceSalaryProviderAccountingTest.php
php tests/standalone/PatientRegistrationContext.php
php tests/standalone/PatientProfileReview.php
php tests/standalone/PatientSearchReads.php
for locale in en ar; do php tests/standalone/ActivityLogExport.php "$locale" && php tests/standalone/PlatformActivityExport.php "$locale" || exit 1; done
"${unit[@]}" tests/unit/ClinicOnlyBookingTest.php
node tests/js/StudioContextualPickerAndFinanceCalcTest.cjs
php tests/standalone/AppointmentDoctorSetup.php
php tests/standalone/AppointmentRecoveryBookings.php
php tests/standalone/AppointmentReceiptAction.php
for locale in en ar; do php tests/standalone/AppointmentIndex.php "$locale" || exit 1; done
node tests/js/DashboardTodayTransitionsTest.cjs
"${unit[@]}" tests/unit/AppointmentEditReviewTest.php
php tests/standalone/AppointmentRebooking.php
for locale in en ar; do php tests/standalone/PatientShowTabsAndTreatments.php "$locale" || exit 1; done
bash scripts/ci/saas_guardrails.sh
git diff --check beb41075
```

**Isolated SQL evidence (December 26).** The owner authorized disposable local databases. MariaDB 12.3.4 ran with fresh private data and write directories, process and listener checks, safe runner preflight, and ownership marker. A pinned synthetic schema projection plus selected migrations supplied the fixtures. These runs do not certify a full installation or the unavailable performance donor. No existing database was used. Each suite below ran separately from other rows.

| Decisions | Evidence and limits |
| --- | --- |
| 1A, 3A, 9A, 17A, 18A | ReceiptAllocationTest passed 22 tests / 1,288 assertions. The patient route rendered 6,910 ILS due on 8,600 less 800, 500 and 390. Web preview, confirmation and duplicate submission preserved cash after allocation and release. Voiding 500 left 7,410 due, 1,190 retained and zero refunded. Monthly totals agreed after every step. Includes competing refund and allocation, disabled-switch recovery and protected ownership. A synthetic historical reassignment tests refund proof, not a transfer feature. |
| 7A, 15A, 17A | Issue36FinanceWorkflowHttpTest passed 47 tests / 987 assertions at 5f5f646f. Includes invalid visit contexts and web/API edit behavior. Further evidence below covers a valid visit through receipt application. |
| 25A, 27B, 28A, 29A | ClinicalHandoffWorkflowHttpTest, PhaseBClinicalAtomicityTest and ClinicalFinanceBridgeTest passed 34 tests / 1,085 assertions. Existing handoff, treatment, stock, charge, completion and stale replay exercised. Booking rollback tests now prove the required history and audit writes were reached. This does not establish the new default visit or quote workflow. |

**Consolidation at a4692b33.** Annual and date-range revenue use two grouped reads instead of three, excluding schema checks. The same sparse-year and continuous-range SQL fixture passed before and after. The provider drawer and full form now build their rows once in shared PHP. EN/AR synthetic drawer output hashes matched before and after. All 10 ProviderAllocationPreview tests and the offline block above passed. Compared with 5f5f646f the changed application files have 249 fewer lines net. Application files still have 460 more lines against beb41075.

**Authority and visit review.** Both independent AGY reviews informed this pass. Rechecked report coverage and protected payment ownership, added a platform identity lock to scheduling preview and corrected stale payout tests to assert immutable posted amounts and splits. Receipt and treasury suites passed 33 tests / 1,862 assertions. A real synthetic platform entry without clinic membership applied money with operator attribution, then lost authority on revocation. Transfer proof cannot cross visits. Finance, scheduling and clinical suites passed 92 tests / 2,244 assertions. After the tenant filter change, targeted payment, payout, platform and transfer checks passed 13 tests / 547 assertions, and finance, schedule and visit checks passed 6 tests / 607 assertions. These sets overlap. The EN/AR visit journey covers registration, booking, a doctor without login, treatment, stock, invoice and receipt replay. It does not certify every role or an installed upgrade.

**Follow-up review of df43007b.** Eligible newly created direct patient payments record their purpose with the posted terms in the creation transaction. Web creation on the clinic day and two days earlier retained credit and net across the next business day, 31 and 366 days. This does not relabel historical entries. Monthly net now groups the cash reader’s dated sources, withholds an uncertain month and preserves explicit zero for absent months. Year and month boundary, refund, void and statement checks passed in ReceiptAllocation and ClinicTreasuryReconciliation (34 tests / 1,895 assertions). A clinic currency history recovery run remains outstanding.

**Clinical and stock evidence.** The EN/AR doctor visit and stock bill run passed 5 tests / 691 assertions. The synthetic schema started with the required phone, date of birth and gender definitions from LegacyBaseSchema. The optional migration ran twice. Handoff cases explicitly selected no phone and preserved three null fields through invoicing. Doctor identity and purchase tests passed 9 tests / 619 assertions. Clinical handoff and checkout checks passed 40 tests / 1,104 assertions. Today template and routing passed 34 tests / 475 assertions plus DashboardTodayTransitionsTest. These runs overlap.

**Council follow-up · 17A, 34A, 38A+C.** The expanded SQL run caught a missing zero-credit disclosure. The account now always gives outstanding and unapplied amounts in the breakdown, expanded when both apply. Three routed tests / 102 assertions cover the account sequence, cash dates crossing a year, unknown units, a failed read and a genuine empty year. Invalid report context now returns unavailable. A dashboard failure returns 503 without caching. Summary totals use the same signed receipts as charts. Three additional tests / 128 assertions cover dashboard failure, undated expense and both purchase commit faults. The purchase test follows both recovery links, checks the submitted terms in the rendered controls and retries after deactivation. Independent reviews found no evidence of a second stock write. The payment design review flagged replacement replay, destination authority and false gross inflows as unresolved risks. No correction switches changed.

**Patient record and reports · 17A, 38A+C, 44A, 47A, 48A, partial.** Repeated the same routed fixture against the later 69/78-query baseline. Overview took 51 queries (median 133.80 → 108.39 ms, 120,524 bytes after). Finance took 60 (161.72 → 130.59 ms, 226,575 bytes after). Each path used one warmup and seven measured reads. The counts include authority checks. No cross-request permission cache. Shared-host timings vary. Batch3 scoped presentation passed 4 tests / 158 assertions. MariaDB coverage includes failing monthly reads vs valid empty months, dashboard and export handling checked separately in source. Receipt and treasury suite passed 35 tests / 1,905 assertions before the read optimization.

At 390px RTL, [patient header before](ui-evidence/everyday/shorter-before-ar.png) and [after](ui-evidence/everyday/shorter-after-ar.png) measured 286 → 138 CSS px. Active medical alerts remain visible. [Invoice before](ui-evidence/everyday/ledger-before-ar.png) and [after](ui-evidence/everyday/ledger-after-ar.png) measured 284 → 169 px. The first invoice began at 956 instead of 1,897. Verified submitted Arabic search reopened with the term and matching row. Checked the [English desktop](ui-evidence/everyday/compact-en.png) payment drawer and amount focus. PatientFinanceCardR13Offline passed EN/AR including enlarged type and keyboard. The disabled correction flows and waiting without reserving a chair still need work.

**Patient file measurement.** Synthetic CI4 routed GETs on private MariaDB with one invoice and 25 direct receipts, one warmup then seven observations per path. The overview changed from 78 queries, 230,266 HTML bytes and 91.10 ms median to 69 queries, 120,827 bytes and 57.64 ms. The Finance tab remained at 78 queries and about 230 KB with median 71.44 to 76.90 ms. Timing is noisy on the shared host. These are server-side test requests. The first optimization omitted timeline receipt links and was rejected. The revised version hydrates visible timeline events and keeps the payment shortcut. Targeted timeline, patient cash and visit checks passed 9 tests / 235 assertions. End-user browser measurements are outstanding.

**AGY follow-up.** Reviewed 2b6dcbf9 against a4692b33. Minimal API payments now receive ordinary paid amount, date and custody defaults after request replay lookup. A new audit label distinguishes new credit from historical classification. Patient ledger dates prefer collection for direct cash. API replay, minimal payload and timeline checks passed 8 tests / 91 assertions. The earlier integrated finance, clinical and doctor run passed 89 tests / 2,562 assertions. Updated English and Arabic reception flows exercise the direct start, missing exam, no-charge completion, paid/unpaid checkout and override handling (9 tests / 591 assertions). Physical workflow acceptance remains open.

**Shared fields.** The legacy tenant layout now loads the shared patient date and time controls. The removed copy differed by one disabled-field guard. The layout, asset version and notification tests passed 61, 88 and 6 checks respectively, plus 38 receipt widget tests. Compared with 5f5f646f, application code is down 489 lines net. It remains up 220 against beb41075.

**Next.** Verify historical currency evidence, treatment eligibility, negative stock and purchase atomicity. Browser, statements, print, audit, API and drawer reconciliation remain outstanding. No operator trial, physical printer, clinical sign-off or document sign-off is recorded.

### Proposed release sequence · blocked pending acceptance and separate approval

1. Pin the reviewed candidate. Reconcile installed SHA, tree, PHP, MariaDB, schema and flags with [recorded state](PROJECT_STATE.md). Expect 75 tables, 88 applied and 11 deferred migrations as of the recorded release. Stop on unexplained drift. Keep receipt links as installed and checkout, replacement and WhatsApp disabled.
2. Complete synthetic, concurrency, API, bilingual browser, accessibility, device, printer and first-time operator trials. Check preservation of URLs, history and reports. Obtain independent review of the final candidate.
3. With separate authorization, verify protected configuration and encrypted backup custody. Restore into isolation, compare checksums, row counts and financial control totals. Rehearse reverting code against the unchanged schema.
4. Only after explicit release authorization follow the [runbook](OPERATIONS_RUNBOOK.md). Gate writes and verify the selected source and assets. No implicit migration, feature activation or historical repair.
5. Before reopening verify clinic separation, login, API JSON, role-specific views, localized pages, asset versions and non-mutating reconciliation. Stop on discrepancies, lost history, access failures or duplicate cash. Revert to the verified prior code under the runbook and reconcile any intervening writes before considering a separately authorized restore. After reopening monitor errors, latency and financial consistency.

## Issue 36 · Payment corrections · 26 December 2026

**Milestone open.** [PR 37](https://github.com/Bassamalsaqqa/dental-saas/pull/37) merged and [deployed](PROJECT_STATE.md#december-26-release-beb41075) at `beb41075` with the same tree as reviewed head `114773fd`. [Issue 36](https://github.com/Bassamalsaqqa/dental-saas/issues/36) · [Correction rules](FINANCE_CURRENT_STATE.md#payment-corrections). The [guard](../scripts/ci/frontend_rebuild_guard.php) pins independently reviewed application commit `d60364758aa26c4036edd5774a42dedfa654bf03`. The fixed baseline remains `c2cd9906`. Of 322 views, 289 still await acceptance.

- **Synthetic checks on application `39827dc8`** covered posted edits, exact receipt selection, concurrent retries, permissions and clinic boundaries. Summaries withheld totals when receipt evidence conflicted. API retries with create-only access returned the original response or just its ID, without later edits. The routed MariaDB suite passed 41 tests with 881 assertions. After the locale test fix at `448faedb`, the expanded offline suite passed in both orders (202 tests, 3,385 assertions, including 134 focused tests). All 15 standalone checks and 63 focused JavaScript tests passed.
- **EN/AR browsers with corrections enabled** at 320 and 1366 px showed original and booked amounts separately. Back restored focus to the selected refund when two shared a parent. A 106-row ledger kept pending filters separate from the applied page and sort. At 320 px with 200% CSS text in English, amounts stayed visible and scrolling or Tab revealed the full refund button.
- **Local timing** against `368598ff` covered 702 interleaved GETs, all HTTP 200. Finance home rose from 37 to 47 queries (+11.39 ms paired median). The list fell from 31 to 28 (−1.03 ms). Both builds showed the dashboard fallback at login on the benchmark fixture.
- **Corrected synthetic fixtures** used application `39827dc8` with standalone receipt corrections off. At `b6ecbda6`, prepared-session GETs passed two EN/AR dashboard tests (366 assertions) and 30 contract tests (1,536 assertions). At `eb463404`, all four EN/AR browser journeys at 1440×900 and 390×844 passed. Each test logged in as a cashier, opened the patient from the dashboard, followed a receipt to its treatment contract, returned to the selected ledger and logged out. These runs used fallback fonts and made no financial writes.
- **Equal-value receipts at `88207bd5`.** The cashier switched to the second receipt in English and opened it directly in Arabic. Each synthetic run posted one 20.00 ILS refund and one audit entry, leaving the first receipt unchanged. On reload, focus went to correction actions in English and to an offscreen confirmation in Arabic.
- **Focus fix at `e6574689`.** After posting, the confirmation takes focus unless the user has moved on. In all four EN/AR rechecks at 1440 and 320 px, the confirmation stayed visible and focused at 0.5 and 2 seconds. Keyboard navigation reached the new refund and Back restored the originating action.
- **Cashier recheck at `d6036475`.** Four regression checks passed in English at 1440 px and Arabic RTL at 320 px (14 checkpoint comparisons). The drawer retained localized amounts through invoice lookup failure and retry. Live and pending filters returned intact, including on page two. After a void, Cancel and Save preserved the same patient’s chart path. Each replacement posted once. With receipt links enabled, nine routed tests passed (172 assertions).
- **Local timing at `d6036475` versus `9a69a87c`** covered 1,152 timed synthetic GETs. With Daily visible and hidden respectively, paired median increases were 8.26 and 0.24 ms on Finance home (39→49 and 23→23 queries), 7.54 and 8.05 ms on the list (19→28), and 3.45 and 1.59 ms on Patient Finances (73→79).
- **Pre-merge checks at `114773fd`.** All 25 receipt handoff and payment entry tests passed with PHP 8.4.29. None skipped.

### Release preparation

- The maintenance simulation passed. The initial isolated restore verified 75 tables and 88 migrations. All 16 capture comparisons matched. The 12:48:41 UTC encrypted off-host backup restored in isolation with all 75 table fingerprints.
- Two Hostinger metadata reads matched the strict schema pin. Both MariaDB reconstructions differed only in the displayed order of two `prescriptions` foreign keys. The strict pin correctly rejected both. All 75 row signatures matched under the separate fixture pin.
- The revised isolated replay passed 198 HTTP requests, 90 asset comparisons, 41 database snapshots and 62 refusal checks. A separate file-only operator simulation passed 252 denial checks and eight interruption scenarios.

### Remaining payment evidence

The 548-case financial matrix records scoped execution across revisions for **7 of 80** origin-to-outcome rows (M300–302, M324–325, M356–357). The other 73 remain unverified. The inventory tracks 11 PR items and 40 separate follow-ups. The cause of the reported clinic symptoms remains unknown.

- Start at Patient → Finances with synthetic legacy records, a cashier and restricted roles. Distinguish source review from a completed correction. Keep unverified balances unavailable and unsupported reversals blocked. Check native browser Back from a drawer-selected invoice on page two with pending filters. The in-app Back link passed.
- Test wrong-patient recovery through permitted void, verified replacement and retry. Verify the return destination and reconcile both charts, receipts, cash and audit under the appropriate grants. A duplicate needs no replacement. Never reassign posted history or collect twice.
- Test full-name search across EN/AR workflows. Compare bilingual audit logs with the recorded actor, clinic, event and IP. Leave missing IPs unknown. Observe unaided staff on physical devices, including RTL, keyboard, zoom and recovery after interruption. Engineering checks do not establish human acceptance.

### Proposed next milestone · Application-wide simplification and performance

For DX-02, PERF-01–10 and J39, profile 20 representative tasks in isolation under matching Hostinger PHP, MariaDB, schema, flags and resource limits. Start with the Finance list, slower in all 72 synthetic pairs (19→28 queries). Trace repeated reads, simplify navigation and refactor duplicate controller, view and script logic one workflow at a time. Retire unused code only after checking consumers and proving parity.

Compare cold and warm p50/p95, query counts, memory, transferred bytes, duplicate code, steps, completion time and errors. Preserve existing workflows, API contracts, EN/AR and RTL behavior, tenant isolation, permissions, clinical evidence and audit history. Require exact balances and single posting under concurrent retries, with locking and rollback verified.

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

### ADM-01 and ADM-06 • December 24 verification

On `c2cd9906`, the [membership regressions](../tests/unit/P0MembershipMutationReviewTest.php) initially failed two signed-in checks because the patient heading now uses automatic direction. The tests now check the name and left-to-right identifier in the identity header. No application change was needed. Both departure routes preserved other-clinic access. Verified roster-only return, booking and history, separate login resume, platform override denial, quota and audit rollback. Older suspensions without versioned evidence still require platform review.

The [administrator runner](../tests/regression/administrator/run.py) used a focused PHPUnit filter for administrator contention, transaction boundaries, audit rollback, signed-in membership and doctor departure. All 172 tests passed with 8,049 assertions on a verified private MariaDB 11.8.6 donor copy. Role deactivation blocked assignment, replacement, restoration and staff demotion without a success audit. Expiry checks established valid authority after the observed lock wait began and expiry before release. Preflight, marker, listener ownership, shutdown and scratch retirement passed.

Offline sandboxed Chromium checked rendered profile and edit forms in English and Arabic at 390, 768 and 1366 px. All 12 checks passed for direction, Enter, confirmation guidance, Escape and restored focus. CI4 dispatch was tested separately. Next bounded P0 evidence is a fresh sign-in and clinic selection after one local departure on an isolated fixture. Live browser authentication remains unverified.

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
