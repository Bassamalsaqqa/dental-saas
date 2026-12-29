# Correcting a settled expense

Candidate for review only. Synthetic tests used a fresh disposable MariaDB, PHP 8.4.29, the repository preflight and the clinic fixture. No customer rows or live database. No new schema, flags or dependencies.

## Operator workflow

Open the expense, choose **Correct an expense payment**, and identify the payment by operator, ID and date. Check the method and funding source independently. A check issued by the clinic uses Bank. Endorsing a check previously received uses Checks on hand. Enter a reason and review the new values and outstanding balance before confirming. Reversal is for a payment recorded in error. A real supplier refund is a different event.

افتح المصروف واختر **تصحيح دفعة مصروف**. راجع رقم الدفعة واسم من سجّلها والتاريخ. عدّل البيانات واكتب السبب ثم اضغط **مراجعة التصحيح**. تأكّد من المبلغ المتبقي قبل الاعتماد. استخدم الإلغاء فقط إذا سُجّلت الدفعة بالخطأ. للشيك الذي أصدرته العيادة اختر البنك، وللشيك الذي استلمته سابقاً اختر الشيكات غير المودعة.

[Arabic mobile](ar-final.png) · [English mobile](en-final.png). Chromium rendered synthetic routed HTML with local assets at 320, 390, 768 and 1366 CSS pixels in each language. Keyboard expansion, account selection and reason entry worked with no horizontal overflow. Review controls were 46 pixels high. These captures exercise the form in isolation. The HTTP tests separately exercise review and confirmation. Physical devices and live operators were outside this check.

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

Run the expense correction cases in [ReceiptAllocationTest](../../../tests/unit/ReceiptAllocationTest.php) using the existing isolated runner. The installed-schema run checked all 75 definitions and 88 migration records against the pinned December metadata before creating synthetic records. The installed run passed 6 tests with 140 assertions (filter `testExpenseCorrect`). The expanded fixture additionally exercises period closing and passed 13 tests with 355 assertions (filter `Expense|Drawer|HistoricalPaymentThroughAuthorizedClinicVisit|CorrectionRoute|Statement|Booking`). The two runs overlap. Six standalone checks covered daily totals, receipts, read bounds, reports, task entry and settlement review. The SaaS guardrails passed. Two existing controller query line numbers moved without changing their SQL. There is no hosted Actions workflow in this checkout.

| Synthetic change | Cash box | Bank | Checks on hand | Total paid / net income change |
|---|---:|---:|---:|---:|
| Cash payment moved from Bank to Cash box | −2,100 | +2,100 | 0 | 0 / 0 |
| Clinic-issued check moved from Checks on hand to Bank | 0 | −2,000 | +2,000 | 0 / 0 |

Each case retains its original row and produces one effective outflow and no incoming cash. Other cases exercise stale competing previews, replay, failure after audit insertion, two identical payments by different staff, visit attribution, repeated amount corrections, complete reversal and supplier statements across dates. These tests simulate competing revisions sequentially, not simultaneous load. The synthetic record amounts do not establish the intended funding source of any customer's payment.

Before any approved release, verify a recovery point and reconcile accounts. Before the first correction, a source revert is sufficient. After a correction, retain the effective cash projection and audit trail. Disable access to new submissions and use a reviewed forward fix if needed. An older reader can count a void as an incoming refund.
