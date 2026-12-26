# Clinic finance

[Installed release and activation](PROJECT_STATE.md) · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · [Clinical traceability](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain)

## Access and balances

[Routes](../app/Config/Routes.php) enforce separate grants within the authorized clinic. No automatic grants or plan changes.

| Under `/finance` | Authority |
| --- | --- |
| Home, statements and print, payables, payouts, transfers | `finance:view`. Home shows all five figures. Transaction list spans all dates. |
| Daily receipts on Home and `/reports` | `finance:reports` and report entitlement. Home also requires `finance:view`. |
| Statement CSV | View plus `finance:export` and `exports.enabled` |
| Documents, expenses and transfers | `finance:create` to create, `finance:edit` for edits and settlement, `finance:delete` for eligible removals |

Home defaults to the clinic month. Home and analysis show **received** and **paid** during the period, **recorded funds**, **patients owe** and **clinic owes** through the ending date over all history. No profit or equity headline. Reports overview and legacy Finance reports share cash evidence. Patient snapshot shares receivables.

Document dates establish obligations. Dated receipts, payouts and corrections establish movement. Keep booked currency for invoices, supplier/salary bills and receipts, native provider units and historical rates regardless of later preferences. Use payment date for receipts and keep their booked units. Legacy direct entries prefer paid, document then row date. Withhold affected totals for undated expense cash or uncertain history, including funds when custody is uncertain. Transfers only move recorded funds among safe cash, bank and checks.

[Statements](../app/Services/FinanceStatementReadService.php) default to complete history with optional date bounds. Search authorized patients, suppliers, clinic providers, employees and unlinked salary payees. Clear obsolete actions on account-type change. One snapshot covers opening, closing, net movements and separate dated receipts. Accounts, documents and event keys default to 100 rows with independent SQL paging. Totals, print and privately staged complete CSV cover the full selected account, period and provider currency. [Measurements](WORK_PROGRAM.md#issue-29-verification).

## Recording money

- **Patients.** Treatment can explicitly capture charges with patient, exam, procedure/treatment, visit, provider, amount, currency and source where known. Money Trail links these through invoice, receipt, provider obligation and stock cost. The backend calculates all amounts. Procedure transitions never bill. Receive payment uses current statements and an open invoice. Statements and document drawers reuse the locked writer. Standalone receipts leave invoices untouched.
- **Bills.** `/expenses/create` defaults unpaid. Initial payment needs amount consistent with status, method and date. Stock receipt records quantity, movement and cost only. Lock its reference for one supplier bill. Exact retry returns that bill. Changed terms conflict. Reconcile uncertain saves at the receipt. Source-linked usage posts noncash COGS. Actual settlements count as cash even on COGS expenses.
- **Salary.** Employee association is enabled. Explicitly link or create the employee from doctor profile, record a Salaries expense, settle through `/payables`. Keep identity and name snapshot after deactivation. Profile shows paid/outstanding by currency and dated statements. No automatic accrual or linkage of legacy text.
- **Shares.** Enter fixed or percentage shares of the patient transaction total in base currency. Leave new rates blank and retain stored/rejected values. Choose active clinic members independently of scheduling or name outside providers per allocation. Statements use durable user IDs. Never merge guest names. Pay via `/payouts`, inspect transaction `#provider-payouts` or user history. Never duplicate as salary or claw back automatically.

## Settlement and recovery

[Settlement protection](../app/Services/FinanceSettlementRequestService.php) requires `finance_settlement_requests`, server-issued identities and locked revisions for invoice payments and refunds, supplier and provider settlements. Fail closed on missing prerequisites. Exact retries return original results. Reject changed terms and stale writes. Preserve original calculations, receipts and history.

- [Review](../app/Libraries/SettlementReview.php) a lost acknowledgement against the same request and receipt before starting another entry. [Rejected edits](../app/Libraries/FinanceEditRetry.php) retain eligible fields only while document and allocation versions match. Reattach files. Reconcile conflicts and unknown saves before retry. [Public conditional writes](API_CONTRACT.md#optional-conditional-writes) remain optional.
- [Receipt copies](../app/Controllers/Finance.php) use passive GET `/finance/{id}/invoice?receipt={paymentId}` for a payment on that patient invoice. Keep full invoice print and archive independent. Show [balance after payment](../app/Services/InvoiceReceiptHistory.php) only when booked unit, receipt ID order, creation and audit sequence, matching acknowledgements or detailed payment evidence, reversals, adjustments and final balances reconcile. Backdated dates cannot establish posting order. Cancellation, correction effects, partial schema or incomplete proof withhold historical balances. Never substitute current due.
- [Daily receipts](../tests/standalone/FinanceDayReceipts.php) separate physical cash from all methods.

### Payment corrections

[PR 37](https://github.com/Bassamalsaqqa/dental-saas/pull/37) keeps recorded status separate from verified balances. Paid alone cannot establish currency or available funds. Unknown invoices block collection. Standalone refund and void links must match posted events one for one. Missing or contradictory evidence blocks correction and withholds affected reversal, net and allocation totals. Preserve raw history, verified gross receipts and independent invoice balances.

- **Access.** Correction shortcuts require `finance:view` and `finance:edit`. Invoice receipt actions also appear during a verified platform Super Admin visit to the matching active clinic. At installed beb41075 standalone corrections exclude platform visits. The everyday branch also permits the verified clinic visit for standalone corrections when receipt links are enabled. A global page, mismatched clinic or expired visit cannot submit a correction. The form carries the current workspace marker. Match clinic and patient before linking examinations (`examinations:view`) or contracts (`patients:view` and contract entitlement).
- **Edit.** Posted direct payments, refunds and adjustments allow changes only to `service_type`, `description`, `service_details` and `notes`. Blank service type preserves its value. Receipt-link history locks the document. No automatic reversal of direct refunds, adjustments or provider payouts.
- **Standalone.** [Verify](../app/Services/ReceiptAllocation.php) dates, amounts, original and booked currency, rate 1, method, custody and complete history. Source links, provider shares and ambiguous refunds block automatic correction. Confirm eligible older unlinked funds as an advance before use. Apply, move or release without collecting again. Void releases allocations and reverses the entire payment without returning money. Refund records money returned. Any prior refund prevents a standalone void.
- **Invoice receipt.** Select by ID and verify amount, currency, rate and custody. Show the original tender in its currency. Show the FX equivalent and reversible amount in booked currency. [Void](../app/Models/FinancePaymentModel.php) requires verified evidence and reverses the lesser of the receipt remainder and refundable invoice cash, even after partial refund. Voiding an untouched FX receipt in full preserves original cents and rate. Partial voids use the validated rate. Review the prior result before another refund.
- **Replacement.** For a wrong patient, amount, method or date, verify the permitted void before recording one replacement. If blocked, reconcile the source and cash records. Never use a second refund or payment to offset an error. Payment forms retain the key through validation. [Exact keyed retries](APP_API_CONTRACT.md#finance-creation-and-edits) acknowledge the original creation. Legacy unkeyed requests can create duplicates.
- **Patient ledger return.** Patient Finances alone uses AJAX `POST /patient/{id}/history-reference` for changed filters. It requires a matching web session and workspace, CSRF, `patients:view` and `finance:view`. Return links carry opaque references. On paged ledgers, `ledger_draft` restores pending controls separately from the applied filters, page and sort. [Patient history](../app/Libraries/PatientHistoryReturn.php) keeps up to 16 references per session scoped to actor, clinic, patient and impersonation. Reuse updates eviction priority without extending the ten-minute expiry. After full reversal, restore focus to View only for the same visible event in the verified context.

### Everyday branch · evidence and limits

Outstanding invoice positions already reflect applied payments. Subtract only free receipt funds and existing invoice credits. Withhold the account net if currencies disagree or a receipt cannot be classified. Voiding a mistaken receipt reverses collections once. Retain its original and match the reversal amount to the posted event. Refund only money actually returned.

For direct cash, [reports](../app/Services/FinanceCashReadService.php) prefer collection (`paid_date`) and the [transaction list](../app/Controllers/Finance.php) prefers posting (`transaction_date`). Each falls back to the other, then the date of entry (`created_at`). A collection on September 19 and posting on September 20 can therefore appear on different days. Display the stored values separately. The cause and timezone of any historical discrepancy still require evidence.

[Currency preview](../app/Services/BookingCurrencyReview.php) is a pure calculation for synthetic input. Supply a single clinic and record type, original booking days in local time, attested date ranges with source references and complete related booked units. An empty related list means no related records. Missing or malformed evidence stays unresolved. A conflicting range or related unit blocks inference. Only dated ILS evidence can propose a missing unit. The original tender, rate and today's setting cannot prove it. Totals are separate by status and unit. Never sum different record types as cash.

The offline testing method recover locks one clinic document and its receipts, checks conversion evidence, and appends sourced activity entries for missing units in one transaction. A conflict or incomplete evidence blocks the group. Repeating a completed repair adds no entries. Conflicting audit values appear as UNKNOWN and block settlement. No live importer or route is enabled. Production recovery requires independent verification of source ranges and separate authorization.

## Disabled features and gaps

**Invoice corrections stay off.** Approval requires `finance:approve_corrections`. Preserve invoices, payments and provider history. Replacement applications transfer backing at equal FX. Incoming credit cannot fund refunds. Return applications in full. After ledger activation source rollback alone is insufficient. See [policy](M2C_INVOICE_CORRECTION_POLICY.md), [evidence](M2C_IMPLEMENTATION_EVIDENCE_20261021.md) and [release procedure](M2C_RELEASE_PROCEDURE.md).

**Combined checkout stays off.** `FinanceCheckout.enabled` requires separate schema and activation approval plus create and edit. Keep separate invoice and payment entry available. Use invoice currency, clinic dates and canonical liquidity/payment/FX rules (base rate 1). One checked transaction covers invoice, receipt, explicit providers, selected charges, replay identity and audit. Match clinic, actor, request, decimal inputs and uploaded check content, excluding CSRF and return navigation. Completed retries keep the original receipt even after refunds and enqueue no duplicate reminder. Roll back new DB writes on failure. Filesystem atomicity is unproven. [Historical evidence](ui-evidence/product-ux/README.md) grants no activation.

[Open work](WORK_PROGRAM.md) includes invoice-to-charge and payment-to-line/provider allocation, production versus collection, liquidity opening/counts/reconciliation, bounced checks, fees, card delays, recurring bills and insurance claims, write-offs, denials and responsibility splits.
