# DENTA+ Studio · PR 50 follow-up

Draft for independent review. [Acceptance register](../journeys.csv) · [Original comparison](../README.md) · [150 timing samples](samples.csv)

**One complete journey on an isolated fixture, 57 with partial evidence.** Booking used a 37-minute visit. A partial result can be an isolated regression, an API check or a screenshot. It does not establish the complete workflow. See the outstanding proof column for each of the 58 journeys.

## Review gallery

Each image opens at its original resolution. The reviewed revision is `6b382afd`. Fixtures have synthetic data and can differ across views. Earlier screenshots can be shorter than the page. Fixed controls appear at their viewport positions in long captures. Dialogs show their active viewport. Scrollable regions show the visible records only.

| Reviewed in Arabic | Follow-up in Arabic |
|---|---|
| ![Patient list with failed read](reviewed-directory-ar-390.png) | ![Loaded patient registry](directory-ar-390.png) |
| ![Prior payment preview](reviewed-payment-ar-320.png) | ![Neutral preview with visible label](invoice-ar-320.png) |

| Area | Evidence |
|---|---|
| Reception | Room 8 after discarding a walk-in in [Arabic](queue-ar-390.png) and [English](queue-en-1440.png). Reopened custom visit in [Arabic](reopen-ar.png) and [English](reopen-en.png). |
| Patient care | [Patient shortcuts](patient-ar-390.png), [tooth locator](chart-ar-390.png), [examinations](exam-ar-390.png), [treatments](treatment-ar-390.png), [prescriptions](prescription-ar-390.png), [empty search](empty-ar-320.png) |
| Money | [English preview](invoice-en-320.png), uncertain result in [Arabic](uncertain-ar-320.png) and [English](uncertain-en-320.png), [ledger](money-ar-390.png), [platform invoice](platform-detail-en-1440.png) |
| Operations | [Inventory](inventory-ar-390.png), [reports](reports-en-1440.png), [clinic](clinic-ar-390.png), [clinic registry](clinics-ar-390.png), [platform users](operators-ar-390.png), [diagnostics](operations-ar-390.png), [WhatsApp](platform-whatsapp-ar-390.png), [activity](platform-activity-ar-390.png) |

The offline comparison pack has 178 follow-up captures including intermediate workflow evidence, with 100 matching earlier views. Its main screen matrix covers 320, 390, 768 and 1440 CSS pixels in Arabic and English. These are selected states, not exhaustive pixel comparisons. The PR includes a smaller set for direct review.

## Findings and checks

- **Lists.** The previous capture runner blocked read-only POST requests. The follow-up runner allowed the specific list reads. The earlier prescription fixture also lacked the expected deletion column. A compatible existing synthetic fixture returned a prescription. No authorization rules changed. The application now keeps failure, retry and no matches distinct.
- **Booking.** Form reset left the room disabled after a walk-in. The four supplied queue and walk-in variants pass. The live synthetic board retained Room 8 and passed it to the full form after discarding Room 7. A separate booking posted once and matched patient, visit type, date, time, provider, room and 37 minutes after database restart and fresh login.
- **Clinical.** Text-only updates survive the final flag being cleared. An omitted field preserves the previous note. An explicit empty value clears editable text. Checked drawer and full form, invalid submission, stale edit, reopening, stale signing and the final signed snapshot. The historical version branch could not run without `clinical_versions`. Chart mapping covered all 32 source keys. The mobile locator selected and focused key 11 in each language.
- **Cashier.** ILS 75.00 paid on ILS 8,600.00 left ILS 8,525.00 on reopening. The next unsaved projection stays neutral and labelled at 320 px. The uncertain-result test intercepted submission before transmission. It showed a lookup instead of another payment. Post-commit network loss and a complete new receipt journey still need browser proof. Four review tests initially assumed access while the default gate refused the request. A scoped PHPUnit configuration double now supplies their review context and restores the original. Separate assertions check default denial and no mutation. The synthetic credit test checked replay, balances, cash and audit rows through two allocations, two releases and one void.
- **Platform.** The Operations check called an unavailable method on ClinicModel. WhatsApp compared channel columns with incompatible collations. Both reads now constrain each channel to WhatsApp and preserve clinic scope. A synthetic attempt matched only its operator and clinic. A failed count remains distinct from zero. Missing tables returned 503 with retry context. No message was sent. A USD 100.10 invoice and its single USD 40.05 card payment survived restart. The reopened balance was USD 60.05.
- **Compact layouts.** Both shells keep navigation accessible on focus. Very short displays keep links in flow. Common patient destinations follow permissions. Activity retains the 100-row default with a bounded mobile region. A 21-row Arabic capture at 390 px was 1,268 px high. A 25-row ledger at the same width shrank from 11,038 to 2,580 px by scrolling records separately. Home, End and a deep refresh were checked in each language at 320, 390 and 768 px.

### Registry response evidence

| Read | HTTP | Rows returned |
|---|---:|---:|
| `/patient/get-data` | 200 | 6 |
| `/inventory/getInventoryData` | 200 | 2 |
| `/examination/getExaminationsData` | 200 | 1 |
| `/treatment/get-treatments` | 200 | 1 |
| `/prescription/get-prescriptions` | 200 | 1, then 0 with a nonmatching search |
| `/controlplane/clinics` | 200 | 1 |
| `/controlplane/users` | 200 | 3 |
| `/finance/getFinancesData` | 200 | 25 |

## Local regression scope

- 216 JavaScript tests passed. PR2DoctorIdentityMobile and ScheduleImpactMobile require a separate TCP fixture and were excluded. The supplied room reproduction passed in all four modes. The standalone patient history and SaaS guardrails passed.
- 14 targeted offline browser runs covered activity, chart entry and mapping, examination details, directory and history, platform billing, reception, controls, dayboard, finance views, navigation and search.
- 133 selected PHP checks passed on preflighted synthetic database copies. The first eight suites covered appointment transition routing, doctor identity, clinical atomicity, schedule impact, payment correction, odontogram, edit review and visit stage (81 total). Other passes covered examination and prescription (22), salary and statements (13), finance workflow (9), first-party clinic context (4) and WhatsApp (4). Two expired-clinic cases skipped because the subscription grace column was absent. Six additional database-free PHP checks passed.
- Independent review led to follow-up corrections in the examination drawer, consecutive bookings, activity page size, WhatsApp retries, quiet-mode counts, mixed collations and ledger position after grid formatting. The last offset fix was retested against a real mobile-sized ledger in Chromium. This is engineering review, with product and clinical sign-off still outstanding.

## Comparable local measurements

Values show the reviewed revision followed by the follow-up. The same synthetic data, signed-in paths, local fonts, Arabic locale, Chromium viewport of 1440 × 920, loopback routing and disabled browser cache were used on both sides. Each route received two warmups and 15 measured navigations per revision. Browser load uses navigation loadEventEnd. Transfer sums navigation and resource transfer sizes after fonts settle. PHP and query counts cover the main request. The nearest-rank p95 is the largest of 15 observations.

| Page | Load p50, ms | Load p95, ms | PHP p50, ms | Queries | Transfer, bytes |
|---|---:|---:|---:|---:|---:|
| Clinic | 196.6 → 214.6 | 272.7 → 258.3 | 36.7 → 38.9 | 47 → 47 | 596996 → 596843 |
| Today | 186.3 → 197.7 | 252.1 → 276.1 | 44.93 → 47.72 | 51 → 51 | 747692 → 748703 |
| Booking | 198.5 → 224.1 | 245.7 → 329.8 | 31.48 → 31.56 | 30 → 30 | 625635 → 626656 |
| Patient | 163.3 → 194.6 | 177.2 → 288.9 | 42.8 → 43.2 | 56 → 56 | 621478 → 619539 |
| Invoice | 234.5 → 239.7 | 281.9 → 320.1 | 72.41 → 68.28 | 59 → 59 | 624833 → 624901 |

Median load increased on all five paths. Query counts were unchanged. These sequential measurements on a shared host provide no evidence of a speedup. Repeat on a quiet host with interleaved, warm-cache and higher-volume runs before drawing deployment conclusions.

## Review limits

The browser work used synthetic copies, role-specific sessions and Chromium viewport emulation. Mobile Safari, physical keyboards and touch, assistive technology, broader chart and report data, every permission combination, end-to-end clinic switching, configured messaging, clinical version history and full financial journeys remain open. No migration, deployment, merge, feature activation or outbound delivery was performed.
