# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) defines acceptance. [Installed state](PROJECT_STATE.md) and [operations](OPERATIONS_RUNBOOK.md) govern release. The [PR 32 register](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/WORK_PROGRAM.md) preserves earlier reproductions, timings and decisions. The indexes below retain those evidence boundaries.

## Everyday clinic work • local review, 22 December 2026

GitHub `main` was rechecked at `c2cd99065a58f6697001b4aace9f9a666c82e986`. The [December release record](PROJECT_STATE.md#december-21-release-c2cd9906) is historical evidence. This milestone had no production access, messaging, merge, release or activation. Source candidate `c9296b8306ec39d065da9cf700fab15c1be440ce` is local. Run `git log --oneline c2cd9906..c9296b83` for the sequence, beginning with `0ea93a9b` (baseline reconciliation).

### What changed and what still needs review

| Journeys and entry | Finding, correction and proof | Boundary |
|---|---|---|
| J01–02, J29–31 · clinic and platform administrators | Old pages could resurface patient or report context. Revalidate on return. Review identity, defaults, plan and suspension before submitting. `d735722f`, `41660da1`, `d0a94230`. SettingsReview, workspace and preferences tests. | Existing membership, administrator, plan and subscription rules still govern. No automatic reinstatement, role migration or new authority. |
| J03–12 · reception, Today, patient file and booking | An unconfirmed registration could repeat. The form now keeps issued attempt identity, preserves shared phones and asks for review after expiry. Rebook from a missed or cancelled visit using its revision and availability. Duplicate replacement returns the original replacement reference. `43200825`, `984a031b`, `5648bf9f`, `1c7f23b6`. ReceptionOffline and journeys. | Scope is session-bound. Search before retry after a lost session. Archive recovery needs recorded evidence. No automatic patient merge, forced slot or reinstatement over a conflict. Doctor and room setup reuse existing actions. |
| J13–20, J33 · dentist, chart, draft, signed files, kiosk | Keep draft comparison on the same patient. Withhold destructive actions when linked records or print evidence exist. Lock current patient status at kiosk signing. `68c3bf3f`, `41660da1`. ClinicalReview, PrescriptionWorkflowTest, ContractSigningInk. | Signed changes, wrong-patient care, completed treatment and effects on charges, stock or shares need authorized clinical review. No retroactive reassignment. |
| J20–26, J28 · cashier, patient statement, invoice, standalone receipt, daily money | Previously, choosing an invoice could lose the draft and a separate receipt could lead to double collection. `5cc526a1` keeps a scoped draft, pages all eligible invoices, previews the new balance and distinguishes correction, refund and debt relief. Finance edit and applicable view/create checks still apply. See fixture evidence below. | Manager review for unsupported receipts. Counted cash needs an operator-verified opening. No automatic variance, cross-patient movement, implicit credit or change to paid shares. |
| J23–28 · expenses, suppliers, inventory, reports | `f3ef359e` flags possible duplicate supplier bills and retains report periods. `28d73895` compensates a proven stock movement at original cost, including a verified depleted batch and source outside the first 100. Inventory editors use movement history. Stock and workflow suites. | Recount uncertain lots or units and reconcile bills first. No cost rewrite. Prior salary, commission, transfer, cheque and card-timing policies remain in force. No new automatic two-leg transfer reversal. |
| J29–34, J36–37 · audit, support, imports and external clients | `0bca9cb7` localizes activity and exposes recorded IP on authorized history and export. Use the record link when allowed. Standalone IP, activity history and export checks. Existing API and preference suites exercise selected boundaries. | No fabricated IP, historical backfill, new WhatsApp flow or dispatch. Missing client revisions still cannot detect old reads. External apps, import replay and every producer/export combination have no new end-to-end certification. |
| J35, J38–40 · operator and Owner | See performance and release boundaries below. The existing 40 journey IDs still total 26 verified, 12 in progress, 1 blocked and 1 investigating. | Historical status remains separate from this review. Physical reconnect, human trials, clinical acceptance, WebView, printer and public claims remain open. |

### Money evidence and rollout

Run [the isolated runner](../tests/regression/administrator/run.py) serially with the [prepared donor prerequisites](DEVELOPER_ONBOARDING.md). `--receipt-links` first checks the absent-table case, then installs [one additive migration](../app/Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php) on a disposable MariaDB copy. No source automatically allocates past receipts. Route `POST finance/receipt-draft` only stages values. `POST finance/{id}/receipt-link` previews and confirms under fresh locks. Never treat a draft as settlement. Review the saved history before issuing another payment.

- ₪200 applied against ₪500 leaves ₪300 with no additional cash. A separate mistaken ₪200 is voided once without refund. Split ₪150 as ₪100 + ₪50 on ₪250 + ₪100, leaving ₪150 + ₪50. Move ₪50, leaving ₪200 + ₪0. Concurrent retry, independent cashiers, changed payload, wrong patient or clinic, lost permission, stale invoice, expiry, page two, second-leg failure and failed audit are exercised. Test source in [ReceiptAllocationTest](../tests/unit/ReceiptAllocationTest.php).
- The registered-route case in `4c541928` voided a duplicate ₪200 against ₪500, restored ₪500 due with zero net and zero refund, replayed without another void and later rejected ₪250 against ₪200 due. A ₪50 refund against the chosen ₪200 receipt leaves ₪150 reversible. Without an identifiable original, new standalone refunds are rejected on web and API. Existing records remain. The [daily projection](../tests/standalone/FinanceDaySummary.php) separates ₪100 supplier returns from ₪1,000 gross patient collections less ₪200 same-day voids, giving ₪800 patient net. Prior-day corrections are distinct from money returned.
- New linking covers same-clinic, same-patient, same-day direct receipts with exact native units, compatible custody and clear history. Up to two destinations per split. Movement only applies to existing allocations. Linked direct receipts cannot be voided in place. Stop for uncertain currency, prior unlinked refund, issued dependencies, paid shares or earlier days. No general advance wallet, correction of ownership, method or account, automatic reversal of an invoice-native allocation, or new waiver policy. Keep invoice replacement and combined checkout disabled.
- Before any release, obtain explicit rollout approval, fresh recovery evidence and a real upgrade rehearsal with reconciled counts, totals, references and compatible readers. Table presence enables the new handler for eligible staff. Do not mix old writers with new links. Before first use, the previous application can read unchanged records while leaving the empty table intact. After first use, stop writes and keep link-aware readers, reconcile and fix forward. The migration refuses destructive rollback. No production rollout was tested.

### خطوات للمراجعة على بيانات التجربة

1. إذا سُجلت دفعة مرتين، افتح الفاتورة واختر الإيصال المكرّر من سجل الدفعات. اختر «إلغاء دفعة سُجّلت بالخطأ». راجع اسم المريض والمبلغ والمتبقي واكتب السبب ثم أكّد. لا تسلّم المريض نقودًا.
2. إذا استلمت المال وسجّلته منفصلًا، افتح الإيصال ثم «تصحيح الدفعة» ثم «ربط الدفعة بفاتورة». طابق اسم المريض ورقم الفاتورة. راجع المتبقي ثم أكّد مرة واحدة. لا تسجّل دفعة جديدة.
3. افتح «سجل النشاط» وحدّد الموظف والإجراء. اقرأ «عنوان IP المسجّل» وافتح التفاصيل لمعرفة السبب. إذا لم يُسجّل العنوان فلا يمكن استنتاجه.

### Engineering checks

- [Runner](../tests/regression/administrator/run.py), MariaDB 11.8.6, isolated synthetic donor only. `--workflows` 132 tests / 6,122 assertions, `--journeys` 64 / 6,066, `--preferences` 46 / 1,417, `--api` 47 / 269 (foundation and patient subset), `--stock` 25 / 687, `--receipt-links` 1 / 158, `--finance-boundary` 58 / 4,933, `--registration` 13 / 384, `--history` 11 / 1,160. `--routes` resolved 596 routes. Suites overlap. Run each alone. Registration, finance and scheduling reviews caught stale retries, unassigned refunds, lost exchange rates, ambiguous stock cost and a duplicate rebooking. No external dispatch.
- `--workspace` checked 41 viewer routes per language including the restricted stock redirect. Set `DENTA_WORKSPACE_EDITOR=1 DENTA_VALIDATE_ACTIONS=1 DENTA_WORKSPACE_REFLOW=1 DENTA_WORKSPACE_BROWSER=1` for 45 editor pages per language and 360 layouts with zero measured overflows. `node tests/regression/ReceptionOffline.cjs` exercises 320/390/768/769/1366, keyboard and enlarged text. Rendered correction tested in Arabic at 360–1366 including 200% root font size, English preview at 390, with submission separately verified by routed PHP tests. Local paired captures (80 synthetic PNGs, clinic and platform activity, finance day and void, five viewport/scale combinations per language) use PHP fixtures and intercepted data. They predate the final small refinements. The rendered IP went from one disclosure to directly visible. No production records or screenshots in Git.
- PHP lint, JS syntax, 65 selected Node tests, 11 focused activity and booking tests (1,308 assertions), 18 IP attribution checks, key parity in 13 changed language pairs, `bash scripts/ci/saas_guardrails.sh`, `python3 -B tests/regression/FrontendReleaseGuard.py`, `python3 -B scripts/verify_milestone.py`, `git diff --check c2cd9906`. The pinned inventory in `5158ba96` preserves PR 22 and 33 comparisons. Current inventory 321 entries, 262 prior bilingual observations plus the new correction view, 58 without a paired trace. No blanket recertification of inherited views. `--final` correctly remains open for 288 entries. All 20 changed standalone PHP programs ran with synthetic data, including 168 clinical checks per language. Locked offline dependencies in private scratch produced identical temporary Tailwind builds for PR 33 and this source (`68d0b4d9`). Neither replaces the different pinned runtime stylesheet (`3a51d2ff`). The conflict summary uses the shared Studio rule for bidirectional multiline text (`c9296b83`).

### Measured performance

`python3 -B tests/regression/perf-http/interaction.py --everyday` at `e2bafbbe` and again at `d0a94230`. Final local SHA-256 `a967fa2f28651dfdf9082d98828e524880bea67b5b29c1ba814a5493f97d2357`. Alternating builds, 100 synthetic patients, same PHP/MariaDB and browser harness, local assets, external requests blocked. Each build has 24 samples per task (6 each at 390 and 1366 in EN and AR), 624 total, no task failures or horizontal overflow. Median / nearest-rank p95 in ms, query counts identical between builds. First and repeat navigations share a PHP process. Asset sizes exclude HTML.

| Task | PR 33 | Local | Queries | Local asset bytes |
|---|---:|---:|---:|---:|
| Today first / repeat | 174/276 · 133/149 | 172/256 · 133/149 | 46 | 212925 |
| Registry first / repeat | 225/266 · 216/266 | 233/283 · 216/267 | 49 | 199381 |
| Registry search | 233/250 | 250/250 | 20 | 0 |
| Picker open / search | 67/83 · 237/238 | 67/83 · 237/238 | 9 / 8 | 0 |
| Patient timeline first / repeat | 216/250 · 199/233 | 217/250 · 201/232 | 78 | 244833 |
| Examination first / repeat | 133/150 · 117/133 | 133/150 · 117/150 | 21 | 184411 |
| Statement first / repeat | 165/198 · 133/167 | 166/198 · 133/150 | 44 | 198826 |

The context split removed 15,078 bytes from the first local registry and timeline builds. Registry remains 6,120 bytes larger than PR 33 and its p95 rose 17 ms. Separate offline Chromium measurements at 1280 EN used five fresh contexts then 15 reused-context navigations, HTTP cache disabled. Clinic activity cold 60/71 → 64/65 and warm 44/49 → 41/57. Daily receipts cold 40/41 → 45/46 and warm 31/33 → 32/37. Void dialog warm 18/85 → 19/79. Small samples and intercepted responses exclude the server write. No speedup claim for saves, slow networks, reports, booking under load or live customers.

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
