# Correcting a settled expense

Candidate for review only. Synthetic tests used a fresh disposable MariaDB, PHP 8.4.29, the repository preflight and the clinic fixture. No customer rows or live database. No new schema, flags or dependencies.

## Operator workflow

Open the expense, choose **Correct an expense payment**, and identify the payment by operator, ID and date. Check the method and funding source independently. A check issued by the clinic uses Bank. Endorsing a check previously received uses Checks on hand. Enter a reason and review the new values and outstanding balance before confirming. Reversal is for a payment recorded in error. A real supplier refund is a different event.

افتح المصروف واختر **تصحيح دفعة مصروف**. راجع رقم الدفعة واسم من سجّلها والتاريخ. عدّل البيانات واكتب السبب ثم اضغط **مراجعة التصحيح**. تأكّد من المبلغ المتبقي قبل الاعتماد. استخدم الإلغاء فقط إذا سُجّلت الدفعة بالخطأ. للشيك الذي أصدرته العيادة اختر «الرصيد البنكي»، وللشيك الذي استلمته سابقاً اختر «شيكات في الحيازة». للعودة من المراجعة دون اعتمادها اختر «رجوع دون تغيير».

| Mobile evidence | English | العربية |
|---|---|---|
| Correction form | [Form](en-final.png) | [النموذج](ar-final.png) |
| Reversal preview | [Review](en-preview.png) | [مراجعة الإلغاء](ar-preview.png) |
| Reopened expense | [History](en-history.png) | [سجل التصحيحات](ar-history.png) |

The original form captures show the initial layout. New preview and history images show the integrated follow-up. Chromium submitted the rendered manager forms through a local bridge to the CI4 feature runner and synthetic MariaDB. The bridge followed controller redirect targets using browser navigation and served local assets. No production server or external traffic was involved. In English and Arabic, the operator opened the form by keyboard, cancelled a preview, went Back, confirmed a change from 100 to 75, reversed the replacement, reloaded and opened history. The amount due moved from 0 to 25 to 100 ILS. The four original and corrective postings remained. Each stage fit at 320, 390, 768 and 1366 CSS pixels without horizontal overflow. The two browser runs passed 124 PHP assertions plus browser checks. Route tests also exercised validated Super Admin visits. Physical devices and real operators remain untested.

Ordinary creation starts unpaid. After selecting Paid, cash defaults to the cash box and card, transfer and issued check to Bank. Both the full routed form and the separate quick-entry template retained an explicit Checks on Hand selection. Changing from check to cash raised the unusual funding warning. Choosing the cash box cleared it. Tests covered both languages.

## Review findings

* Reproduction against the original controller at `e44117ed` used the Cancel link’s GET destination after consuming the preview notice. Resubmitting the old revision still posted the replacement and opened 25 ILS due. With the fix the same cancelled submission leaves the original single payment intact.
* Each 15-minute preview belongs to the session, clinic, visit, operator and document. Cancelling posts the rendered identity, CSRF field, random preview ID and revision. Only the outcome remains for that preview. Back, expired submissions, identical previews in separate tabs, out-of-order results and successful retries are covered.
* Detail, print, linked edit, patient history, list and document CSV use the effective settlement source. The existing API method field remains the stored term. The additive `settlement_method` provides the current method or `multiple_methods`, `no_payment` or `unknown`. The CSV resolves the account independently. Legacy paid records without receipts retain their recorded terms. Audited cancellation pairs stay in history. Cash reporting uses the same exclusion predicate.
* The race test launches two independent PHP processes. An observer verifies both distinct MariaDB connections waiting on the same clinic lock before release. Competing 75 and 90 ILS replacements of a 100 ILS payment yield one winner, one stale rejection, one void, one replacement and one audit history item. Replaying the winner leaves balances and row counts intact. This is a contention test, not a throughput benchmark.
* Independent review identified cross-tab result messages, ambiguous reversal buttons, future-tense history and inconsistent Arabic account names. The fixes passed focused independent recheck.

## Lifecycle and limits

| Case | Result |
|---|---|
| Direct, partial and multiple payments | Correct one payment at a time. Reverse a mistaken payment to reopen the corresponding payable. The expense face value stays fixed. |
| Supplier and stock purchases | Restate the settlement only. Preserve the supplier, stock receipt, quantity and cost. Stock consumption is noncash and excluded. |
| Salary | Requires team finance access. No payroll, employee association or commission edits. |
| Amount and date | Positive amount within the open bill capacity. Amount changes require proven base currency at rate one. Preserve foreign terms on other corrections. No future payment date. Check original, replacement, document and current periods when period controls exist. |
| Refunds and adjustments | Do not guess which payment a vendor refund or adjustment belongs to. Mixed histories are withheld. No new supplier refund entry path, legacy unledgered repair, provider payout correction or stock amendment. |
| Reversal | Append a matching dated void. Replacement also appends a new payment. Only the effective payment contributes cash. The owner of the physical drawer survives subsequent corrections. |
| Authority | Clinic admin or practice manager with view and edit rights, or a validated Super Admin clinic visit. Same actor and context required at confirmation. |

## Verification

Run the expense correction cases in [ReceiptAllocationTest](../../../tests/unit/ReceiptAllocationTest.php) using the existing isolated runner. The installed-schema run checked all 75 definitions and 88 migration records against the pinned December metadata before creating synthetic records. The installed run passed 9 tests with 448 assertions (filter `testExpenseCorrect`). The expanded fixture additionally exercises period closing and passed 17 tests with 684 assertions (filter `Expense|Drawer|HistoricalPaymentThroughAuthorizedClinicVisit|CorrectionRoute|Statement|Booking|LegacyConflictInApi`). The two runs overlap. Six standalone checks covered daily totals, receipts, read bounds, reports, task entry and settlement review. The SaaS guardrails passed. Four existing controller query line numbers moved without changing their SQL. There is no hosted Actions workflow in this checkout.

| Synthetic change | Cash box | Bank | Checks on hand | Total paid / net income change |
|---|---:|---:|---:|---:|
| Cash payment moved from Bank to Cash box | −2,100 | +2,100 | 0 | 0 / 0 |
| Clinic-issued check moved from Checks on hand to Bank | 0 | −2,000 | +2,000 | 0 / 0 |

Each case retains its original row and produces one effective outflow and no incoming cash. Other cases exercise stale competing previews, replay, failure after audit insertion, two identical payments by different staff, visit attribution, repeated amount corrections, complete reversal and supplier statements across dates. The synthetic record amounts do not establish the intended funding source of any customer's payment.

Before any approved release, verify a recovery point and reconcile accounts. Before the first correction, a source revert is sufficient. After a correction, retain the effective cash projection and audit trail. Disable access to new submissions and use a reviewed forward fix if needed. An older reader can count a void as an incoming refund.
