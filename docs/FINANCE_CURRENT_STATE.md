# Finance Current State

Installed workflows and the December 10, 2026 accepted source are documented below. Installed release and activation authority: [PROJECT_STATE.md](PROJECT_STATE.md). Current usability findings and work: [WORK_PROGRAM.md](WORK_PROGRAM.md).

## User Surfaces

- `/finance`: daily clinic finance workspace.
- `/finance/reports`: owner/accounting summaries.
- `/finance/payables`: unpaid expenses, including salaries and supplier/vendor obligations.
- `/finance/payouts`: provider obligations and payments.
- `/finance/transfers`: movement between liquidity accounts.
- `/finance/expenses/create`: expense entry, including the Salaries category; this is distinct from patient-linked provider shares.

## Canonical Lanes

| Lane | Owns |
|---|---|
| Patient finance | Charges, invoices, payments, refunds, adjustments, balance due |
| Payables | Unpaid expense balances (including salaries), supplier/vendor bills and settlements |
| Provider payouts | Shares owed and paid to clinic/outside providers |
| Treasury | Safe cash, bank, checks, and internal transfers |
| Inventory COGS | Material cost posted as an expense with source linkage |

Provider payouts and supplier payables follow their own obligation and settlement records. Internal transfers only change the location of recorded funds.

## December 10 accepted source

Root accepted the December 10 baseline and installed its focused Finance follow-up at `567821b0` by verified source-only cutover. Financial read/write improvements and unlinked statements are live. Both reviewed staged migrations and conditional activations subsequently completed at `f3849e74` (73/84); optional employee salary associations are live under existing Finance access. [PROJECT_STATE.md](PROJECT_STATE.md) remains the authority for installed behavior.

- Finance analysis groups money received and money paid for the selected period. Recorded funds, patients owe and clinic owes show positions at the ending date. There is no profit or equity headline.
- Dates on documents establish obligations and dated receipts, payouts and corrections establish movement. Summary queries use the full set of records. Detail pagination has no effect on totals. The Reports overview and legacy Finance report entry follow the same cash evidence. The Reports patient snapshot uses the same receivable projection.
- Invoices and supplier/salary bill balances use the proven booked currency. Provider positions retain native units. A stored receipt uses its booked unit and payment date. Legacy direct transactions prefer the paid date, then document date and row date. A later currency preference cannot relabel historical amounts. Undated expense cash and unprovable accounting history leave affected totals unavailable, including recorded funds when custody is affected.
- Account statements search patients, suppliers, clinic providers and unlinked salary payees. Opening, closing and cash detail use one read snapshot over the dated projections. Rows show net balance movement and dated receipts separately. Print and CSV apply the selected account, date window and provider currency. Statement settlement actions open the canonical current-balance writer and its replay controls. Reports and statements use existing tenant and permission rules.
- An expense is recorded unpaid by default. Initial payments require an explicit amount, method and date. The amount must agree with the selected payment status. The stock receipt records only quantity, movement and cost. The operator can use its reference to prepare one supplier bill against the receipt. The bill transaction locks the receipt and resolves an exact retry to the existing bill. Changed terms return a conflict. Unconfirmed commits lead to the source receipt for reconciliation. Actual settlement receipts count as cash, including receipts on COGS-category expenses. Source-linked usage without a settlement is noncash.
- An optional tenant employee association can be recorded when creating a salary bill. Identity and display-name snapshot persist with the bill, including after deactivation. A historical free-text bill stays unlinked. The reviewed association schema and new-write flag are deployed and enabled; existing Finance authorization still applies.

## Finance overview access and payment navigation

Policy selected for the Owner’s simple Finance workspace: all five overview figures are available under existing `finance:view` within the authorized clinic. Detailed Reports retain their separate report permission and plan entitlement; overview access grants no settlement, export or mutation authority. No roles, permissions or plan flags are automatically changed.

The Finance homepage uses the same dated owner position and undated-cash uncertainty rule as Reports, with five labelled figures: received, paid, recorded funds, patients owe and clinic owes. The overview defaults to the clinic-local current month; closing balances include all qualifying history through the ending date. The transaction list remains explicitly labelled as all dates. Receive payment uses current patient statements rather than an analytical cutoff, opens an unpaid invoice, and uses the existing locked settlement dialog. Standalone receipts are clearly separated and do not settle an invoice. Invoice/bill record drawers expose the same payment path. Named visiting-provider payouts remain separate source allocations; unified provider account statements use durable clinic-user identities and do not guess that matching guest names identify one person. No additional guest identity system or historical salary association was introduced.

## Clinical Traceability

- Treatments may explicitly capture a clinical charge line.
- Charge lines retain patient, examination, treatment/procedure, appointment, provider, amount, currency, and source context where available.
- Money Trail views connect clinical source -> charge -> invoice -> payment -> provider obligation -> inventory cost.
- Procedure transitions never bill automatically.
- Invoice/payment/provider calculations remain backend-owned.

## Remaining Gaps

- Invoice line allocation to individual clinical charges.
- Payment allocation by line/provider and production-versus-collection reporting.
- Opening/counting/reconciliation workflows for liquidity accounts.
- Bounced checks, bank fees, delayed card settlement, and recurring bills.
- Insurance claims, write-offs, denials, and responsibility split.

Implementation sequencing is in `refactor/CLINICAL_FINANCE_TRACEABILITY_PLAN.md`.

## Operational boundaries

- **Settlement protection is deployed** in PR #22 at `9e1f8558`, including `finance_settlement_requests`. Payment/refund/provider/supplier tasks require server-issued request identities and locked revisions; missing schema/preconditions fail closed. Matching retries return the original result; changed terms or stale state cannot silently produce another payment. Original calculations and receipts remain authoritative. [Recorded implementation evidence](ui-evidence/product-ux/README.md) contains historical pre-release status; [PROJECT_STATE.md](PROJECT_STATE.md) governs actual deployment.
- **Invoice corrections remain OFF.** Original invoices, receipts and provider history are preserved. Incoming replacement applications transfer existing backing; refundable capacity excludes incoming amounts. Full returns, equal-FX applications and no automatic provider clawbacks remain policy limits. An activated correction ledger prevents treating source-only rollback as complete recovery. Policy, implementation evidence and rollout requirements live in [the correction policy](M2C_INVOICE_CORRECTION_POLICY.md), [its evidence](M2C_IMPLEMENTATION_EVIDENCE_20261021.md) and [its release procedure](M2C_RELEASE_PROCEDURE.md).
- **Combined invoice/receipt checkout remains OFF.** `FinanceCheckout.enabled` requires both `finance:create` and `finance:edit`, separate schema/activation approval and no automatic permission grants. The receipt uses invoice currency and canonical payment/liquidity/FX rules (base currency requires rate 1), with clinic-local dates. Invoice, receipt, explicit provider entries, selected clinical lines, replay identity and audit share one checked transaction. Exact actor/clinic/request terms include uploaded check content, exclude CSRF/return navigation and retain decimal input identity; equivalent completed retries preserve the original receipt even after refunds and never enqueue another creation reminder. Failure rolls back new database writes, without claiming database/filesystem atomicity. Separate invoice/payment entry remains available.

No new financial feature, migration or production change is authorized by a usability review. PR24 deployed the currency-disclosure correction and salary/share/history entry improvements; remaining limits and acceptance scope are tracked in [WORK_PROGRAM.md](WORK_PROGRAM.md). No live financial form submission was used as a postflight test.

## Deployed workflow distinctions (PR24, 2026-11-06)

Salaries use the existing expense writer, category `salaries` and a free-text payee. They are not linked to employee user IDs, do not recur automatically, and are not included in the provider history on user detail. Record salary -> paid/unpaid/partial -> settle remaining balance in Bills & payables -> dated history on the expense detail.

Provider shares are entered on their patient transaction as fixed amounts or percentages of its total in base currency. The financial selector lists active clinic members; named outside providers are supported separately. It is not the scheduling doctor directory. There is no verified automatic compensation agreement/default: the deployed interface leaves new rates blank and requires explicit entry, preserving stored/validation values. Pay a share through Provider balances; dated history is on transaction detail `#provider-payouts` and the existing user payout view. Do not enter the same outflow again as a salary expense. Existing no-automatic-clawback policy is unchanged.

The homepage and Finance analysis share the dated owner summary; detailed cash reporting remains in Finance analysis. Current candidate evidence and limits are recorded in [WORK_PROGRAM.md](WORK_PROGRAM.md).
