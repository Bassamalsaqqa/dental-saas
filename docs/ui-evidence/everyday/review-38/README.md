## PR #38 workflow evidence

These checks used synthetic records at the revisions shown.

### Installed schema compatibility

December 27, application at `f0769abc`. Independent review supported keeping the draft open. This pass changes offline fixtures and evidence only.

**Schema verified.** Matched the encrypted offline checkpoint, receipt and attestation against the existing recovery proof for `beb41075`. The separate schema-only file and ordered migration history matched the attested hashes. The previous fixture shared only 56 installed names among its 59 application tables. It omitted 19 installed tables and added two clinical note tables and a combined-checkout request table.

On two fresh, preflighted local fixtures, created all 75 application tables from those definitions plus a separate disposable ownership marker. Compared SHOW CREATE TABLE including indexes, constraints and collations. The first attempt stopped at prescriptions. MariaDB reversed the two named prescription foreign keys, as recorded in the recovery proof. Normalizing only their order gave an exact match. Loaded and compared all 88 journal records through batch 66 as metadata. No migrations ran. PHP 8.3.38, MariaDB 12.3.4, receipt links, salary payees and linked schedule amendments on, combined checkout and invoice corrections off. Settings and records were synthetic.

**Workflow verified.** Repeated the [separate-role procedure](#separate-roles-and-signed-examinations) at 390 × 844 CSS pixels in English and Arabic RTL. Each signed note remained locked on reload. SQL independently verified both snapshots, dentist identities, hashes, completed appointments and treatments, charge links and cashier audit pairs. Two cash receipts settled two 150.00 ILS invoices exactly once. The two older 210.00 invoices retained 50.00 paid and 160.00 due each. The 2018 case withheld collection and the 2023 case offered it in both languages. The overview showed 300.00 received and unavailable historical receivables.

**Files and deferred behavior.** Reception and cashier downloaded a synthetic patient attachment. The dentist downloaded the examination attachment. Cashier access to that exam file returned 403 and a nonexistent file returned 404. Both samples contained identical text, so this verifies access and bytes but cannot detect swapping the two files. The two invoice correction GETs and checkout credit GET returned 404. Five correction POSTs with edit permission and empty business payloads returned 404. Approval returned 403 at the permission check. Invoice and payment counts and sums, link count and journal count stayed unchanged. No notification attempts or WhatsApp delivery events appeared during the visits. Offline checks included clinical export invalidation, attachment command default-off, CSV replay, report exports, patient file recovery, receipt classification, locked source review, history, EN/AR statements, checkout schema and simulated messaging. No outbound provider was exercised.

**Reports follow-up.** At 6,026 transactions on the installed definitions, two immediate browser navigations from search to Reports reached the page in 2.99 and 2.98 s versus 1.61 and 1.62 s for repeat Reports. All five totals matched. HTML finished in 1.50–1.54 s. The single PHP worker then served the previous page’s overview for 1.27–1.29 s while stylesheet requests waited. The stylesheets finished around 2.80 s. In one control using the application link, no late overview ran and DOMContentLoaded occurred at 1.61 s. This explains the local delay under that navigation pattern. It does not establish production latency. Preserve the financial checks and treat this and the earlier 36 ms row difference as follow-ups.

**Decision.** The prior isolated restore verified row counts, financial digests and archived file integrity without booting the candidate. The encrypted archive remained sealed here. Existing customer workflows, historical signatures, file-to-record identity and reconciliation on those records remain unverified. For that final check, authorization must cover use of the separately held key, isolated restoration, read-only comparisons using the frozen candidate, private handling and verified cleanup of disposable decrypted material. No live access is needed. No feature activation or production action is implied.

### Separate roles and signed examinations

December 27, frozen application at `4cb6aee4`. Local PHP 8.3.38 and MariaDB 12.3.4 matched the documented versions. The test server used the repository preflight, an empty isolated database and direct fixture definitions for 59 application tables and one ownership marker. No migrations ran. Linked schedule amendments, employee salary payees and receipt links were on. Combined checkout and invoice corrections were off. The fixture omitted supplemental membership roles, finance periods and the correction ledger. It does not reproduce the full 75-table installation, production server settings, exact indexes or customer histories.

- In T3 Chromium at 390 × 844 CSS pixels, use distinct primary roles from the reception, doctor and cashier duty definitions. Log out between duties. Test EN and AR RTL with separate synthetic patients, one qualified dentist and a named room.
- Reception booked and checked in both visits. The dentist started each visit, saved and finalized a periodic assessment, attested and signed, then completed treatment with an accepted 150.00 ILS charge and handed it to reception. The cashier selected the captured line from each patient account, invoiced and collected 150.00 cash. Reload showed zero due. Reception completed both visits without an override.
- SQL confirmed two completed visits, exams and treatments. Both stored signature snapshots were valid JSON. Both hashes matched the clinic, exam, dentist, signing time and snapshot. Each patient and treatment linked to its own paid invoice. The cashier owned both receipts and both create and payment audit pairs. Direct navigation sent reception away from Finance, the dentist away from invoice creation and the cashier away from exam details. These are route checks, not an exhaustive permission audit.
- Two older invoices each had 210.00 charged and 50.00 received, without explicit booking events. With a currency setting dated 2020, the 2023 record offered collection on 160.00 due. The 2018 record warned about missing currency evidence and withheld collection in both languages. The overview showed 300.00 received today and marked historical receivables unavailable. Both older rows retained their original balances and payments.
- Browser observations used rendered forms on a simulated phone. SQL independently verifies persistence, not localized wording or focus. No hardware or operator trial. The standalone CSV test failed on its missing examination service dependency and then warned about a missing stored filename. Supplying both in the test fixture restored creation, replay and download checks on PHP 8.3.38. All 501 changed PHP files passed syntax checks. Both revisions logged framework deprecations for lowercase HTTP methods. Independent council review confirmed the signed records and settlement results and recommended keeping the draft open.

#### Paired timings with receipt links enabled

Run the installed source first and the candidate second on fresh copies of the same synthetic schema. Same clinic day, manager, single PHP worker, active OPcache, Chromium 1280 × 800 and measurement procedure described [below](#matched-browser-timings). Five warm medians in milliseconds per size. Distinct from the earlier PHP 8.4 comparison with receipt links off.

| Records and source | Daily | First rows | Search | Reports |
|---|---:|---:|---:|---:|
| 26 · `beb41075` | 263 | 297 | 383 | 205 |
| 26 · `4cb6aee4` | 246 | 279 | 383 | 193 |
| 6,026 · `beb41075` | 364 | 391 | 1,666 | 1,994 |
| 6,026 · `4cb6aee4` | 260 | 427 | 416 | 2,026 |

All Daily receipts, row ranges, single search results and five report totals matched between sources at both sizes. Large Daily improved in this run. Initial rows remained 9% slower. Large candidate Reports following Daily took 3,195 and 3,294 ms in the two warm samples, versus 1,643–2,026 ms following Reports. The first SQL summary grouped requests by query count across sizes, which obscured slow baseline requests. Matching the single-worker HTTP log to completed SQL traces by order on the large fixture gives these medians, including warm-up.

| SQL time per request, ms | Installed source | Candidate |
|---|---:|---:|
| Daily | 38.3 | 51.9 |
| Initial rows | 31.3 | 58.5 |
| Search | 54.2 | 52.6 |
| Reports | 1,737.7 | 1,508.1 |
| Overview | 1,676.7 | 1,323.0 |

Six completed requests per cell except three candidate overviews. The last overview started after the last search measurement and had no completed trace at shutdown. On the baseline, the server handled overview before search. On the candidate, search came first. Each slow Reports navigation followed Daily, but the server logged Reports **before** the late overview. These observations do not establish that Reports waited behind overview SQL. The 27 ms rise in first-row SQL is consistent with much of the browser regression. The correction audit join from earlier expanded-schema profiling was absent here, so it cannot explain this remaining delay. Fixture activity and payment indexes differ from the source baseline. Preserve eligibility checks and uncertain currency handling. Host scheduling and run order limit timing conclusions.

### Mobile visit and receipt correction

December 27, `af241334` plus the Print change. T3 Chromium 159 at 390 × 844 CSS pixels, EN then AR RTL on separate synthetic patients. Browser actions used rendered forms and a manager account with a separate assigned dentist. No physical touch or operator trial.

1. Book a named room, mark arrival, start the visit and save an unsigned exam draft. Start adult prophylaxis, accept the 150.00 ILS charge and finish treatment.
2. Invoice the captured line, record 90.00 ILS and check 60.00 due. Review and confirm a replacement of 80.00. Reload history and complete the visit acknowledging the balance and follow-up.
3. SQL checks found two completed appointments, two pending exams and two completed treatments. Each invoice remained partial at 150.00 charged, 80.00 paid and 70.00 due. Each retained the 90.00 receipt, linked 90.00 void and 80.00 replacement. Finance audits recorded two creates, four payments and two voids. Daily net was 160.00 and the overview showed 140.00 receivable.

The regression test reproduced two print calls before the fix. In both routed locales, hold the overview response and activate Print twice. Print stayed disabled until HTTP 503, then re-enabled with focus on Retry and zero print calls. Retry with real figures and repeat while pending. One call followed success. A later deliberate activation produced a second. The browser probe counted calls with a print stub. Earlier PDF evidence below covers layout. Independent review found no issue.

The isolated MariaDB 12.3.4 fixture checked linked schedule amendments, salary payees and receipt links on, combined checkout and invoice corrections off. PHP was 8.4.29 versus installed 8.3.38. This subset cannot establish compatibility with all 75 tables or historical customer data. An obsolete test observer assumed a payment existed before first collection. Removing that observer from the private harness let the real form load. SQL verification remained separate.

### Failed overview and retry

December 27 acceptance round from `bafa4dfd`. Release remains on hold.

- **Before** — the real finance presenter with a synthetic optional 403 reproduced the omission in EN and AR. The app called Print with no ready figures. Applying the print rules hid the entire panel.
- **After** — with export permission, intercept the first overview request with HTTP 503, then allow the real request on Retry. The Print button stopped, displayed a localized error and focused Retry. At 390 px Enter on Retry returned focus to the start date. Printing during retry waited for the same request and printed once. Both requests used December 1–27, retaining the unsubmitted December 4 edit. Tests also reject incomplete and wrong-period responses. A manager without the export grant saw neither app Print nor CSV.
- **Print media** — T3 Chromium did not expose print media in its events. Sandboxed Chromium 159 printed the routed synthetic page through Page.printToPDF. Eight PDFs covered 390 and 1280 px source viewports, EN and AR, failed and recovered. Each had eight pages. The failed overview named the unavailable period. The recovered overview grouped all five figures on one page. In ILS, received 325.00, paid 0.00, recorded funds 325.00, patients owe 8,600.00 and clinic owes 0.00. These checks used the installed receipt-link setting and disabled combined checkout and invoice corrections. The subsequent grant refactor preserved the export and report keys. No OS dialog, physical print or physical phone trial.
- **Mobile and keyboard** — StudioWorkflowBrowser and StudioInteractionBrowser passed on finance at 390, 820 and 1280 CSS pixels in EN and AR RTL, with 26 and 100 visible rows. On the large 390 px fixture, next page, previous page, search for one transaction, open its drawer, close, return focus and clear search restored rows 1–100 of 6,026 with no body overflow. This covers the ledger only.
- **Corrections** — enforced clinic-day ownership or manager scope on fresh price changes under lock. A receipt-only grant does not extend invoice price authority. Preserve completed replay identity. Offline checks covered Arabic and Persian digits, precision, a clinic midnight boundary with role doubles, scoped reason and allocation restoration, and fresh confirmation. The toolbar and reload use the same rotated retry reference. No activation or routed correction POST. Clinically linked debt remains excluded from independent invoice moves.

#### Matched browser timings

Local PHP 8.4.29, MariaDB 12.3.4, single PHP worker, synthetic manager, receipt links off for comparison with the saved benchmark. Chromium 159 at 1280 × 800. Alternate Daily and Reports order for six pairs, discard pair zero. Wait for figures, exact row range or one matching row and two frames. Search includes the 300 ms debounce. Values are median / maximum milliseconds for five warm observations. The release and previous candidate are historical measurements under the same protocol. Host I/O varied.

| Transactions and revision | Daily | Initial rows | Search | Reports |
|---|---:|---:|---:|---:|
| 26 · installed baseline | 228 / 258 | 261 / 291 | 383 / 383 | 183 / 193 |
| 26 · acceptance | 222 / 250 | 256 / 277 | 383 / 383 | 179 / 372 |
| 6,026 · installed baseline | 211 / 329 | 362 / 369 | 1,683 / 1,733 | 1,928 / 2,054 |
| 6,026 · previous candidate | 257 / 1,694 | 473 / 1,827 | 416 / 416 | 2,078 / 4,028 |
| 6,026 · acceptance | 260 / 290 | 415 / 490 | 416 / 416 | 1,993 / 4,021 |

All measured results matched the expected ranges, single search match and Daily receipts of 325.00 or 2,465.00 ILS. Large overview and Reports agreed on 113,485.00 received, 12,430.00 paid, 1,117,985.00 recorded funds, 160,350.00 receivable and 21,370.00 payable.

Automatic reveal waited about 260 ms before the 1.43 s stats read. Focus during search still loaded totals after the filter. Navigating from the page 80 ms after the match prevented a stats request in one controlled trace. Reports after Daily still took 3.38–4.02 s versus 1.93–1.99 s following Reports in the retained samples. Work already started can queue on the single worker. Large rows and Daily remain slower than the installed baseline. No production speed claim. An experimental grid wrapper showed no clear gain and was removed.

Follow-up review of large synthetic plans found about 25 ms for row eligibility, 15 ms for Daily positions and 12 ms for the directory query. The issued-correction lookup estimates 16,021 rows because the indexed entity identifies the source and the replacement ID is in JSON. Filtering by source could miss orphan evidence. Reusing projected invoice currency would recover only part of the directory query and needs fallback for missing or conflicting positions. No query change or new timing claim in the Print follow-up.

Recheck with `node tests/js/StudioMoneyStatusTest.cjs`, `node tests/regression/StudioMoneyExportStandalone.cjs`, `node tests/regression/provider-directory/recovery.cjs`, `node --test tests/js/ReceiptLinkControlsTest.cjs tests/js/FinanceCorrectionReasonTest.cjs`, `php tests/standalone/InvoiceCorrectionDocument.php`, `php tests/standalone/FinanceReadBounds.php` and `bash scripts/ci/saas_guardrails.sh`. The private fixture harness and sanitized observations are retained separately. Local preflight and owner, port, socket and database identity checks preceded each build. Disposable synthetic databases and exported trees were removed after clean shutdown.

### Finance overview loading and print

Historical checks before the failed-overview fix above.

The revised patch matches the four files tested against `004a2bb0`. With IntersectionObserver, an offscreen overview waits until visible or focused and lets the pending search and ledger read finish first. Focus still requests the figures if the panel moves offscreen. Without observer support it loads immediately. The print stylesheet hides the panel until a successful response and during refresh or loss of access.

The prior candidate failed the pending focus test. On the combined checkout, PHP and JavaScript syntax checks, StudioMoneyStatusTest, StudioMoneyExportStandalone and EN/AR provider recovery passed offline. These checks exercised mocked responses. No SQL, browser or performance runs were repeated during integration.

Saved Chromium 159 checks at 1280 × 800 used the real presenter, a mocked ledger and synthetic dates in English and Arabic RTL. Enter on Retry returned focus to the date field. App Print waited for the held response. The request kept December 1–25 despite an unsubmitted December 23 start. Five figures appeared after success with print rules temporarily applied to all media.

The fixture called window.print(), but the browser reported no active print media during either print event. Native print rendering, keyboard print shortcuts, the printer dialog, PDF pagination, touch and smaller viewports remain unverified for this change.

### Receivables and provider recovery

On December 27, the saved experiment paired `9f1fe6f4` with the same source plus the receivables guard. The integrated service matches the candidate byte for byte. Positive balances still require currency evidence even on cancelled invoices. Period billing also checks settled invoices. Payables are unchanged.

All 32 comparisons matched (16 variants with and without billing), including date boundaries, fallback dates, missing or conflicting evidence, cancellation, foreign currency and tenant separation. Large document evidence evaluations fell from 4,201 to 1,180. Payment evidence stayed at 4,201. The plan used one extra temporary table and the same single disk temporary table.

Reports alone used alternating request order on 26 and 6,026 transactions. All 128 HTTP responses returned 200 with the expected query fingerprint and matching extracted ILS values within each size (91 small, 440 large). After two warmup pairs per size, 30 pairs per size gave these medians.

| Fixture | Baseline | Guard | Change |
| --- | ---: | ---: | ---: |
| Small | 67.58 ms | 67.94 ms | +0.5% |
| Large | 2,108.14 ms | 1,858.11 ms | −11.9% |

Host I/O pressure was elevated at startup. These paired results do not establish production or concurrent performance. Integration reused saved SQL and HTTP evidence without reruns.

The provider recovery fixture now models the signed-in actor and team earnings permission. Offline PHP and Node checks passed in EN and AR, including finance-only denial and inventory access without team figures. The fixture uses permission doubles and a print stub. Routed permissions and print output remain unverified here.

### Return to an edited appointment

A manager filtered booked visits, edited a visit on page two, encountered a scheduling conflict, accepted a suggested time, saved and reloaded. At `132573fa` the filters survived but focus returned to the document. At `1d6f2829` the saved visit regained focus on return and reload.

| Input | Before | After |
|---|---|---|
| English keyboard, 1440 × 900 | ![Success message above the list with no focus outline on the saved row](visit-return-en-before.png) | ![Focus surrounds the saved 11:30 visit link on page two](visit-return-en-after.png) |
| Arabic RTL, 390 × 844 | ![The phone shows the filters with the saved visit offscreen](visit-return-ar-before.png) | ![The saved 2:30 pm visit is visible with its link outlined](visit-return-ar-after.png) |

English keyboard actions fell from **79 to 66** because reaching the suggestion took 13 fewer Tabs. Arabic emulated touch stayed at **14**. Each key or chord, text insertion, native selection, tap and reload counted once. Setup, waits and automatic scrolling were excluded. These are scripted counts, with no human timing.

### Monthly collections at 200% text

At 320 CSS pixels wide, the December row now fits the 380 px chart region. The `5aa21200` retest used captured report pages with a 32 px root font. Native device zoom remains untested.

| Language | Before | After |
|---|---|---|
| English | ![December wraps one character per line beside the amount, taking 390 px](collections-200-en-before.png) | ![December appears above 12,230.00 ILS in a 151.2 px row](collections-200-en-after.png) |
| Arabic RTL | ![The month breaks into fragments and extends beyond the chart at 638 px](collections-200-ar-before.png) | ![The Arabic month and year sit above the amount in a 200.8 px row](collections-200-ar-after.png) |

### Expense editing

At `a7263c04`, four paid rents kept their original payment and protected terms when notes and PDFs were saved. All four downloaded PDFs matched the originals. Four unlinked pending bills retained zero paid and the full outstanding balance after description edits. These are two pending bill examples from the same revision.

| English | Arabic RTL |
|---|---|
| ![Pending rent form with editable description, optional details and Update Transaction](expense-pending-en.png) | ![Right-to-left rent form with editable Arabic description and the update button at bottom right](expense-pending-ar.png) |

### Local performance

The matched series used 30 warm requests per route and revision after two exclusions. Across 12 workflows, 768 requests passed identity and status checks. The separate SQL experiment compared the original at `132573fa` with an experimental audit query change, using two blocks of ten per arm and dropping each block’s first request.

| Route | Warm HTTP median, beb41075 → 132573fa (ms) | Experiment HTTP median (ms) | Experiment summed SQL median (ms) |
|---|---|---|---|
| Availability | 35.94 → 29.27 (−18.6%) | — | — |
| Reports | 60.20 → 85.31 (+41.7%) | 175.17 → 168.93 | 51.65 → 49.00 |
| Daily | 52.99 → 68.47 (+29.2%) | 169.64 → 162.07 | 29.15 → 28.47 |
| Transactions | 31.61 → 40.78 (+29.0%) | 132.17 → 127.05 | 18.73 → 17.93 |

The matched launcher configured CLI OPcache off. Early alternating SQL trials mixed cached PHP versions and were discarded. The controlled rerun explicitly disabled OPcache. Compare only within each series. HTTP includes the safety probe and client overhead. SQL sums recorded query durations. Shared-host load and evolving caches limit interpretation. These measurements establish neither browser readiness nor production or current-head performance.

### Empty patient statement

A manager opened the synthetic Orchard Empty account for all dates. At `2d478048` the statement warned that the balance could not be verified despite an empty history. At `4b06e0e9` it showed a net balance, outstanding invoices and available credit of 0.00 ILS. The account totals and empty transaction lists stayed the same.

| View | Before · `2d478048` | After · `4b06e0e9` |
| --- | --- | --- |
| English desktop, 1366 × 900 | [Balance verification warning above zero totals](before-manager-en-4-screen.png) | [Net balance, outstanding invoices and credit each show 0.00 ILS](after-manager-en-4-screen.png) |
| Arabic mobile, RTL, 390 × 844 | [تعذّر تأكيد الرصيد رغم خلوّ الحساب من المعاملات](before-manager-ar-4-screen.png) | [صافي الرصيد والمتبقي على الفواتير والرصيد المتاح كلها صفر بالشيكل](after-manager-ar-4-screen.png) |

The comparison covered 48 English and Arabic outputs across screen text, print text and CSV. All six current empty outputs showed zero. The 42 control outputs matched their baselines byte for byte. These images predate the audit query and strict currency checks. See the [work register](../../../WORK_PROGRAM.md) for the subsequent MariaDB results.

### Everyday clinic screens at 9f7a0a90

Local T3 Preview captures of synthetic records at `9f7a0a90ff359856243b5903853bec1f9d734175`. English uses a 1440 × 900 viewport and Arabic uses a right-to-left 390 × 844 viewport, both at 2× device scale. These captures predate the subsequent print, validation and uncertain balance wording changes.

#### Verified empty patient account

![English account statement with all dates, a zero ILS balance and no recorded transactions](empty-en.png)

![Arabic mobile statement showing the verified zero balance and no recorded transactions below the filters](empty-ar.png)

#### Appointment desk

![English visit cards distinguish two doctors named Mira Noor by references 41 and 42](visits-en.png)

![Arabic mobile visit list retains references 41 and 42 beside the same doctor name](visits-ar.png)

#### New bill

![English unpaid bill form with payee and amount fields and the discount and tax section collapsed](expense-en.png)

![Arabic mobile bill form with the discount and tax section collapsed between amount and total](expense-ar.png)

### Local follow-up at `16644499`

Private QA report `final-NTvjD86Q/QA.md` on synthetic data. All 11 invoice action maps matched `4c22802b`. All-ineligible first calls used zero queries, down from three. Visible receivable and payable sections matched `beb41075` across seven allowed report cases. Disabled access returned 404 without aging detail. Full reports and concurrent writes were outside the comparison.

Sequential HTTP medians in ms over 30 measured requests per route after two warmups on a shared worker worsened against `beb41075`. Reports went from 60.14 to 72.00 (+19.7%), Daily from 52.80 to 62.40 (+18.2%) and Transactions from 31.82 to 39.18 (+23.1%). Run order and worker load limit attribution.

[Arabic expense creation at 390×844](discount-ar.png) shows the error for discount 30 on amount 25. The run recorded retained inputs and open adjustment panels. The subsequent offline English and Arabic regression checks the model exception through the edit message handler and generic fallback. It does not exercise HTTP, API responses or persistence.

### Daily cash count and routed checks at 6edb1a9f

T3 Preview used injected synthetic identities on loopback. English desktop was 1440 × 900 and Arabic RTL phone was 390 × 844. The selected screenshots show [visits in English](6ed-en-visits.png) and [Arabic](6ed-ar-visits.png), and the unpaid bill form in [English](6ed-en-create.png) and [Arabic](6ed-ar-create.png). Both visit lists had three links, accepted focus and had no horizontal overflow. Two unpaid bills reopened after edits with zero paid and the full amounts outstanding. Paid posting and script-blocked submission were untested.

Manager Daily failed “no concealed workflows” in both languages. The English diagnostic isolated Enter cash count. Restricted Daily passed in both languages and Reports rejected restricted XHR with 403. No Daily screenshot was captured.

The follow-up replaces the closed control with a heading for both entry and recount. Offline PHP partial renders with stubbed framework helpers passed first count, recount, changed drawer, unavailable cash and comparison without save in both languages. The Node cash-count checks passed. These checks exclude routed browser interaction, physical touch, screen readers and database writes after the change.

### Daily cash count at 8c42c058

The same browser audit passed with the form visible for managers and absent for restricted staff in both languages. The [English keyboard entry](8c42-en-entry.png) shows 25 ILS expected and 24 counted with Save focused. The [Arabic RTL recount](8c42-ar-recount.png) shows the previous 1 ILS surplus and a new difference of zero. The shared and personal drawers persisted four differences in order (−1, +1, 0, 0 ILS). Revoking access before a fifth submission left all four records unchanged. Restricted users retained Daily and expense creation access and received 403 for Reports XHR.

These synthetic sessions used keyboard and pointer input at 1440 × 900 and 390 × 844. Login, physical touch, screen readers, nonzero daily cash movements and concurrent submissions were outside this check.

### Finance benchmark at 4f62a012

December 27, 2026. Each size compares the original release, the prior draft and the revised aging reads. Small had 26 transactions and large had 6,026. Times are warm median / nearest-rank p95 in milliseconds. HTTP used 30 requests per cell after two warmups. The browser used five navigations after dropping the first, so its p95 is the maximum. FCP means first contentful paint.

| Measure | Small beb41075 | Small f5e05e6b | Small 4f62a012 | Large beb41075 | Large f5e05e6b | Large 4f62a012 |
|---|---:|---:|---:|---:|---:|---:|
| Reports HTTP | 60.8 / 77.6 | 72.2 / 80.2 | 67.09 / 70.88 | 1808.4 / 2004.7 | 5889.9 / 6242.8 | 2014.83 / 2122.18 |
| Daily HTTP | 53.2 / 58.8 | 63.1 / 64.9 | 62.87 / 65.28 | 76.5 / 84.1 | 102.8 / 121.5 | 102.30 / 108.51 |
| Transactions HTTP | 32.2 / 36.2 | 39.1 / 43.7 | 39.32 / 41.71 | 48.7 / 56.1 | 83.2 / 93.1 | 83.40 / 88.34 |
| Reports FCP | 152.0 / 160.0 | 160.0 / 168.0 | 148 / 160 | 1912.0 / 2044.0 | 6016.0 / 6020.0 | 2116 / 2328 |
| Reports figures | 182.6 / 192.7 | 194.8 / 195.8 | 191.4 / 193.7 | 1927.8 / 2054.1 | 6025.5 / 6030.6 | 2125.8 / 2359.5 |
| Daily FCP | 136.0 / 164.0 | 168.0 / 180.0 | 148 / 196 | 188.0 / 208.0 | 212.0 / 232.0 | 204 / 212 |
| Daily figures | 228.0 / 257.5 | 237.3 / 243.7 | 225.8 / 298.3 | 211.4 / 328.5 | 272.2 / 278.0 | 261.8 / 277.1 |
| Transactions rows | 260.7 / 290.8 | 261.5 / 271.7 | 252.4 / 331.5 | 361.8 / 368.5 | 428.0 / 462.9 | 410.7 / 422 |
| Search | 382.7 / 382.9 | 382.6 / 399.2 | 382.7 / 382.9 | 1682.8 / 1733.1 | 4949.5 / 5732.8 | 1566.4 / 1583.1 |

Large Reports recovered much of the prior slowdown. All six HTTP medians still exceeded the original release. Large Reports spent a median 1,936 ms in SQL, including about 825 ms in the receivables aggregate. Search includes debounce and waiting behind automatic statistics on one local PHP worker. These separate synthetic runs cannot establish production capacity, cold starts or concurrent performance.

Daily receipts, five report figures and ordered first-page transaction IDs, types, amounts, balances and statuses matched across revisions at both sizes. Each search returned the expected single row. The large fixture showed 2,465 ILS in net patient receipts today and 1,117,985 ILS in recorded funds.

### Daily and Transactions at 9f1fe6f4

December 27, 2026. The same fixture sizes and OPcache configuration were used for this follow-up. Times are median / p95 in milliseconds for 30 HTTP requests after two warmups and five browser samples after one discarded navigation. Browser p95 is the maximum. This run omitted Reports. The [earlier runs](#finance-benchmark-at-4f62a012) interleaved Reports and their numbers are reused here.

| Measure | 26 transactions | 6,026 transactions |
|---|---:|---:|
| Daily HTTP | 62.02 / 67.74 | 102.32 / 110.65 |
| Transactions HTTP | 38.38 / 42.11 | 78.47 / 86.64 |
| Daily first contentful paint | 172 / 180 | 204 / 248 |
| Daily figures | 200.9 / 228 | 244 / 308.9 |
| Transaction rows | 250.2 / 273.9 | 410.6 / 445 |
| Search | 382.8 / 383 | 1649.5 / 2216.2 |

On the large fixture, Transactions HTTP fell from 83.40 to 78.47 ms versus `4f62a012` and the history query fell from 29.60 to 23.62 ms. Daily was nearly unchanged at 102.32 versus 102.30 ms. Both remain slower than the release medians of 48.7 and 76.5 ms respectively. Search rose from 1,566.4 to 1,649.5 ms and its maximum rose from 1,583.1 to 2,216.2 ms. Debounce and queuing on a single worker contribute to search time. These runs cannot establish causality or production performance.

Daily receipts (325 and 2,465 ILS), ranges, every ordered first-page transaction field and the one expected search result matched the three earlier revisions at both sizes. Only ledger references and CSRF tokens varied in JSON. Daily HTML matched `4f62a012` after masking random hexadecimal form and metadata values.

### Plan and expense recovery

The following synthetic checks used separate exports of `02ee0862`. The intervening application changes through `9f1fe6f4` touched two finance read services. No browser or database checks were repeated on the combined revision.

- **Plan requests with the recovery patch.** A forced audit insert failure left no request or audit and preserved the subscription. English keyboard at 1440 × 900 and Arabic RTL keyboard at 390 × 844 returned focus to the alert and restored plan, yearly term and quoted reason without overflow. English retry failed safely again. After removing the fault, Arabic retry created one pending request and matching audit, preserved the exact reason and left the subscription unchanged. Reload showed pending status and cleared controls. Two focused database tests passed with 342 assertions. The separate interaction probe incorrectly ran Hours checks on Subscription. Its corrected tab and permission branches have offline coverage only.
- **Unpaid expense edits before the focus patch.** Excessive discounts retained the draft and opened the disclosure but left focus on the document. Rejection preserved finance, payment, attachment and period snapshots. Corrected edits saved once and reopened with 80.25 ILS due in English (85.25 less 5) and 88.25 ILS in Arabic (95.25 less 7). All seven payment rows stayed unchanged. English used 1440 × 900 and Arabic RTL used 390 × 844 with 125% root text.
- **Expense focus patch in a rendered fixture.** English and Arabic RTL at 390 × 844, 768 × 1024 and 1440 × 900 focused the visible alert and retained the rejected draft. Tab reached category for the generic discount error. A simulated field error linked to the discount control and marked it invalid. Clean edits had no alert or autofocus. This fixture did not exercise persistence or the full layout.

Physical touch, screen readers and mid-request permission revocation remain unverified.

### Appointment board and Hours

The paired synthetic renders use the appointment registry fixture at `9f1fe6f4` with and without the board CSS. At 1440 × 900, a single populated stage grew from 255 to 573 CSS pixels. With two populated stages each grew to 374. Empty stages kept their names and counts at 176. Fully occupied and entirely empty boards retained equal widths. The reviewed “Checkout and done” heading may wrap at 1351–1440 without clipping.

| View at 1440 × 900 | Before | After |
|---|---|---|
| English, three booked | ![Five equal stages](board-en-one-before.png) | ![Wider Booked stage](board-en-one-after.png) |
| Arabic RTL, three booked | ![Equal stages from the right](board-ar-one-before.png) | ![Wider Booked stage on the right](board-ar-one-after.png) |
| English, two occupied stages | ![Equal widths for two occupied and three empty stages](board-en-mixed-before.png) | ![Both occupied stages expand](board-en-mixed-after.png) |
| Arabic RTL, two occupied stages | ![Equal widths in RTL](board-ar-mixed-before.png) | ![Both occupied stages expand in RTL](board-ar-mixed-after.png) |

The 40 layout observations covered English and Arabic across widths of 390, 768, 820, 1350, 1351, 1440 and 1920 pixels. Labels, counts, order, overflow and card targets passed. Six keyboard checks at 390, 820 and 1440 confirmed focus and link destinations with navigation suppressed.

Separate routed acceptance on `004a2bb0` plus the same CSS passed for a synthetic practice manager in English at 1440 × 900 and Arabic RTL at 390 × 844. Enter opened the visit after correcting missing columns in the disposable detail fixture. Hours opened doctor creation with first name focused. Subscription skipped Hours. This run used the earlier interaction probe.

The tightened Hours probe passed 25 valid cases and rejected 18 injected regressions offline using the PHP partials and jsdom with visibility stubbed. Read-only pages allow disabled room names and Save, booking, doctor profiles and schedule reports. The probe rejects room actions, preference disclosure, edit shortcuts and additional schedule forms. It checks denied doctor creation throughout Hours and excludes roster and schedule controls on rooms-only booking return. Restricted browser sessions and server authorization were outside this offline check.
