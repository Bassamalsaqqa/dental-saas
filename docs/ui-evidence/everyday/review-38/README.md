## PR #38 workflow evidence

These checks used synthetic records at the revisions shown.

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
