# Reconciliation on isolated records

Each exercise started from its own marked profile. Amounts from separate profiles must stay separate. The [journey register](../journeys.csv) identifies the cases. [Evidence fingerprints](verification.csv) identify the retained reports and their input indexes. A second database connection checked committed values. Real payment gateways, live messaging and customer records played no part.

## J27 · Period and currency

| Through or during | Received ILS | Paid ILS | Closing ILS | Patients owe ILS | Clinic owes |
| --- | ---: | ---: | ---: | ---: | --- |
| September 30 | 30.00 | 15.00 | 15.00 | 100.00 | 185 ILS |
| October 1 | 25.00 | 0.00 | 40.00 | 75.00 | 185 ILS |
| October | 385.68 | 60.00 | 340.68 | 60.00 | 125 ILS and 35 USD |
| October 31 | 15.00 | 40.00 | 340.68 | 60.00 | 125 ILS and 35 USD |
| November 1 | 20.00 | 25.00 | 335.68 | 140.00 | 160 ILS and 35 USD |
| November 2 | 0.00 | 0.00 | 335.68 | 190.00 | Unavailable, missing unit on a share |

The control used six source documents, nine dated payments and two provider obligations. A card payment of 100 USD at 3.456789 contributed 345.68 ILS. The cash CSV displays the rate at two decimals. Use the booked amounts for reconciliation. The full stored rate survived a note change. On the separate December 21–28 profile, both analysis links preserved the selected period in desktop English and mobile Arabic. The cashier had no report grant. A separate manager had a grant but no plan entitlement. Neither could read the report.

## J28–J30 · Confirmation, loss and retry

1. Start with 8,600.00 ILS due and 10,740.00 cash. Confirm 75.00 cash and allow one request to reach the application.
2. Observe the successful origin response and check the committed rows on a separate connection. Withhold confirmation from the browser. The balance is 8,525.00, the cash box is 10,815.00 and bank and checks are unchanged.
3. Find the matching receipt from the uncertain state, then repeat after navigation, reload and new sign-in. Reusing the same request leaves one payment, one completed operation and one cash effect. A distinct 42.50 payment leaves 8,482.50. The first document still identifies its original receipt.
4. On a separate attempt, interrupt the transaction after inserting the receipt. The 503 leaves no payment, operation, audit or cash delta. Lookup is empty. Retrying once succeeds.
5. Check the historical balance independently. An invoice missing creation evidence stays marked unavailable. On one with adequate history, receipt 133 keeps the original 490.00 ILS balance after later payments. Six payment methods kept distinct references. Full settlement of 123.45 removes the payment action.

## J31–J34 · Corrections, credit and statements

| Effective expense | Replacement | Cash change ILS | Bank change ILS | Checks change ILS |
| --- | --- | ---: | ---: | ---: |
| EXP-127 | Bank to cash | −2,100 | +2,100 | 0 |
| EXP-129 | Checks to bank | 0 | −2,000 | +2,000 |

Total funds and expense value stayed fixed. The original proof, void, replacement, operator and reviewer remained attributable. Effective references matched the report and CSV. A 300 replacement was distinct from a supplier refund. The stale review, blank reason, future date and over-cap amount had no effect.

The credit case started with 60 and 80 ILS due against 100 of credit. Allocation, release and reapplication moved no cash. Reversing the mistaken entry after release restored 140 due with zero credit. A different receipt of 35 left 5 credit.

| Patient statement | Documents | Movements | Opening ILS | Movement ILS | Closing ILS |
| --- | ---: | ---: | ---: | ---: | ---: |
| All history | 117 | 117 | 0 | 15,040 | 15,040 |
| September 8 to December 25 | 114 | 109 | 368 | 14,110 | 14,478 |

Five earlier open invoices contributed to the opening position. The fixed order, next page and return, print, export, currency labels and receipt references agreed.

## J35–J37 · Same-name payees and treasury

The salary, supplier, historical unlinked payee and clinician shared a display name. Salary 30 began unpaid at 640 ILS. Payments of 160 on salary 30, 90 on supplier bill 27 and 25 on the clinician's 100 share left 480, 140 and 75 respectively. Unlinked salary 26 stayed unpaid at 170. Cash fell from 10,740 to 10,465. The combined outstanding amounts were 865 ILS and a separate 35 USD. Reopening the statement and reporting period confirmed 275 ILS paid. Switching payee category cleared inactive identities.

An isolated transfer of 124.50 ILS left cash of 10,615.50 and bank of 124.50. Reusing its request had no second effect. Changed terms were refused and a single compensating transfer restored 10,740 cash. The existing account rule allows negative checks on hand. The 0.01 transfer from a zero position and its reviewed compensation both reconciled. No new minimum-balance rule was added.

## J51 · Platform invoices

100.10 USD less 40.05 left 60.05 USD. The detail, list, overview, clinic and audit agreed down to 6,005 cents. Overdue ILS, refunded EUR, incomplete CAD and an unavailable read stayed separate. The [platform routes](../../../../app/Config/Routes.php) do not offer a dispute transition or a receipt reversal. Those actions receive no acceptance credit. They are separate from the clinic's existing correction processes.
