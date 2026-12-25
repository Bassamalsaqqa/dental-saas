# M2-C focused acceptance and release boundary

Historical Oct 21–23, 2026 PR #20 evidence (`f86376a4a6c8f6bf0fe4471f08093af71e76e042` / runtime `f754f1f`). Full campaign logs, SQL/browser harnesses, and native rehearsal prose: `git show cb6d572d:docs/M2C_IMPLEMENTATION_EVIDENCE_20261021.md`. Release gates: [M2C_RELEASE_PROCEDURE](M2C_RELEASE_PROCEDURE.md); invoice correction policy: [M2C_INVOICE_CORRECTION_POLICY](M2C_INVOICE_CORRECTION_POLICY.md); current installed baseline: [PROJECT_STATE](PROJECT_STATE.md).

## Summary of accepted outcomes and retained limits

- **Accepted scope (historical PR #20):** Append-only invoice correction/approval/application/full-return ledger (exact cents, original basis immutable, `InvoiceCorrections.enabled = false`), duplicate-path storage quota containment (count exact binary clinic/path once with max size; missing paths per-row), default-OFF checkout replay identities, manual appointment contact notes, patient-timeline/odontogram HTML-safe JSON serialization flags, trusted-proxy IP resolution, inventory usage tenant scoping, bounded 100-key/25-match patient timeline presenter, hardened scheduling/charge-index migration preflight with fail-closed `down()`, and physical global-user/clinic deletion refusal (deactivation/suspension remain available).
- **Retained backlog & limits:** Print GET metadata duplication and pre-existing visit-stage concurrency race remain backlog; WhatsApp `workflowAlreadyQueued` lacks atomic reservation/unique key (must resolve before sending pilot); no issued-correction reversal/cancellation document exists; fiscal/tax treatment requires accountant validation; `braces <= 3.0.3` dev-only npm advisory (`GHSA-vfj7-8cjw-p6xm`) remains open pending Tailwind toolchain change; synthetic/native checks do not certify host power-loss or peak production capacity.
- **Licensing:** All Rights Reserved proprietary root metadata with preserved `LICENSE`, `THIRD_PARTY_NOTICES.md`, and `THIRD_PARTY_LICENSES/CodeIgniter-MIT.txt`; `postcss-selector-parser` override `7.1.6` preserves identical compiled CSS rules.

## Final bounded security guardrail classification

Owner directive: "Fix unsafe paths; preserve legitimate exceptions with evidence. Do not weaken the checks to manufacture a pass." No detector, regex, route permission, query or chart implementation is changed by this classification. The existing exact-line allowlist mechanism deliberately rejects modified or additional lines. These are inspected legitimate exceptions, not waived unscoped queries. A second Codex reviewer inspected all 28 controller findings independently; no unsafe tenant query was substantiated.

| Exact source locations at f754f1f | Evidence supporting the exception |
|---|---|
| Api/Finance.php166,171 | Authenticated API runtime clinic/actor, finance-create route permission, newly inserted clinic/id predicate, audit with same actor/clinic; owned transaction rolls back either write failure. |
| FileController.php216,251,277,316,387 | Active global user lookup validates identity (users has no clinic ownership). Canonical tenant role or validated impersonation; attachment and fixed ENTITY_MAP entity scoped to clinic, per-module permission, clinic-scoped patient/finance/settings lookups, deleted-record checks and realpath/junction confinement. |
| Finance.php1507,1564 | Finance-view route; inventory and payout bases constrain clinic, joins correlate clinic plus owning record; user joins only label scoped history. |
| Finance.php2283,2387,2489,2559,2832 | View/report route authority, explicit base clinic predicates and clinic-correlated payment/payout/finance/patient joins and historical subqueries; bound/escaped dates. |
| Finance.php3222,3449,3611,3925 | Finance-edit route; clinic/id-bound lock and update; owned refund/void transaction, locked current settlement reconstruction, scoped payment lookup, rollback on failure. |
| Inventory.php473,479,633 | Routed delete/view authority; deletion service owns transaction and locks clinic then item; clinic/id-bound history and JSON probes; receipt and finance join both correlate clinic. Invalid history fails closed. |
| Reports.php1198,1303,1400,1610 | Reports view/export route; explicit base clinic constraints, correlated clinic joins/subqueries, bounded AR detail; global user names only label scoped provider obligations. |
| Settings.php579,584 | Settings view/edit tenant/subscription routes; roster requires active membership/user/role and global-or-current-clinic role eligibility, excludes super-admin; profiles explicitly clinic-scoped. |
| Treatment.php686 | Both route aliases require treatments-edit; scoped initial treatment; protected parent locking in transaction; clinic/id-bound NOWAIT lock revalidates patient/examination before treatment/stock/charge writes. |
| contracts/create.php1416 | Exact RHS is the immutable source literal `<i class="fas fa-pen text-xs"></i>`. No interpolation, concatenation, API, database or user data reaches the sink. Surrounding tooth labels/statuses use textContent and the click handler preserves existing chart behavior. Chart internals are separately protected by Owner scope; an exact-line exception preserves them. Any payload/source-line change or new sink must fail the unchanged detector. This is not approval for dynamic HTML. |

Allowlist references: [dom-sinks.allowlist](SaaS/guardrails/dom-sinks.allowlist), [raw-tenant-queries.allowlist](SaaS/guardrails/raw-tenant-queries.allowlist).
