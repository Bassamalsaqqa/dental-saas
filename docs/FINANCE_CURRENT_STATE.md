# Clinic finance

[Installed PR 32 and activation](PROJECT_STATE.md) · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · [Clinical traceability](refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md#canonical-chain)

## Access and balances

[Routes](../app/Config/Routes.php) enforce separate grants within the authorized clinic. No automatic grants or plan changes.

| Under `/finance` | Authority |
| --- | --- |
| Home, statements and print, payables, payouts, transfers | `finance:view`. Home shows all five figures. Transaction list spans all dates. |
| `/reports` | `finance:reports` and report entitlement for detailed analysis |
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

PR 22 (`9e1f8558`) deployed [settlement protection](../app/Services/FinanceSettlementRequestService.php). Require `finance_settlement_requests`, server-issued identities and locked revisions for payments, refunds, supplier and provider settlement. Fail closed on missing prerequisites. Exact retries return original results. Reject changed terms and stale writes. Preserve original calculations, receipts and history.

### Local candidate on `c11a95fe`

- [Review](../app/Libraries/SettlementReview.php) a lost acknowledgement against the same request and receipt before starting another entry. [Rejected edits](../app/Libraries/FinanceEditRetry.php) retain eligible fields only while document and allocation versions match. Reattach files. Reconcile conflicts and unknown saves before retry. [Public conditional writes](API_CONTRACT.md#optional-conditional-writes) remain optional.
- [Receipt copies](../app/Controllers/Finance.php) use passive GET `/finance/{id}/invoice?receipt={paymentId}` for a payment on that patient invoice. Keep full invoice print and archive independent. Show [balance after payment](../app/Services/InvoiceReceiptHistory.php) only when booked unit, receipt ID order, creation and audit sequence, matching acknowledgements or detailed payment evidence, reversals, adjustments and final balances reconcile. Backdated dates cannot establish posting order. Cancellation, correction effects, partial schema or incomplete proof withhold historical balances. Never substitute current due.
- [First full void](../app/Controllers/Finance.php) of an untouched supported foreign receipt preserves valid original cents and stored rate. After refunds, convert only the remaining reversal at the validated rate. [Daily receipts](../tests/standalone/FinanceDayReceipts.php) separate physical cash from all methods.

## Disabled features and gaps

**Invoice corrections stay off.** Approval requires `finance:approve_corrections`. Preserve invoices, payments and provider history. Replacement applications transfer backing at equal FX. Incoming credit cannot fund refunds. Return applications in full. After ledger activation source rollback alone is insufficient. See [policy](M2C_INVOICE_CORRECTION_POLICY.md), [evidence](M2C_IMPLEMENTATION_EVIDENCE_20261021.md) and [release procedure](M2C_RELEASE_PROCEDURE.md).

**Combined checkout stays off.** `FinanceCheckout.enabled` requires separate schema and activation approval plus create and edit. Keep separate invoice and payment entry available. Use invoice currency, clinic dates and canonical liquidity/payment/FX rules (base rate 1). One checked transaction covers invoice, receipt, explicit providers, selected charges, replay identity and audit. Match clinic, actor, request, decimal inputs and uploaded check content, excluding CSRF and return navigation. Completed retries keep the original receipt even after refunds and enqueue no duplicate reminder. Roll back new DB writes on failure. Filesystem atomicity is unproven. [Historical evidence](ui-evidence/product-ux/README.md) grants no activation.

[Open work](WORK_PROGRAM.md) includes invoice-to-charge and payment-to-line/provider allocation, production versus collection, liquidity opening/counts/reconciliation, bounced checks, fees, card delays, recurring bills and insurance claims, write-offs, denials and responsibility splits.
