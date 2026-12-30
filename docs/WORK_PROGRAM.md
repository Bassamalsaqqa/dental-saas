# DENTA+ work register

[Revision C](DENTA_FINAL_MILESTONE.md) records the previous milestone. [PROJECT_STATE](PROJECT_STATE.md) and [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md) govern release. Full historical test logs, R1–R13 tables, and matched perf series live in Git: `git show cb6d572d:docs/WORK_PROGRAM.md` and `git show c11a95fe:docs/WORK_PROGRAM.md`.

## December 30 · PR #50 completion checkpoint

The second review examined `3da26b40`. The [journeys register](ui-evidence/studio-redesign/journeys.csv) remains the acceptance record. The owner subsequently requested publication, integration and deployment after verification. Until the approved release has been installed and checked, PROJECT_STATE remains authoritative for the live system.

- The supplied booking cases passed 8/8, up from 4/8. An authenticated Arabic save and independent read after restart confirmed one Dec 31 visit, 09:00, 37 minutes, doctor 2 and Room 8. English and Arabic reopen matched. Setup, notes-only legacy edits, stale stage protection and recovery passed. The calendar uses the same pinned FullCalendar version locally.
- Signed examination history, addendum, clinical text and prescription recovery passed on marked profiles. Zero-match messages passed 24 viewport hit tests. The real treatment, inventory and settlement workflow passed 135 assertions on a date-only completion column.
- Withholding the response after a committed 75 ILS payment left 8,525 ILS due and one receipt on replay. A fault before commit rolled back every checked delta. Mixed currency, six distinct receipt references and statement, print and CSV reconciliation passed. The clinic and platform tests cover renewal projections, stale forms, billing, lifecycle, support scope and activity export. No operator dispute or receipt reversal action exists in the platform contract.
- The regenerated route comparison matched 615 active method and handler pairs. Three synthetic and three test-only entries remain outside normal routes. Both mobile runners passed six cases. The inspected isolated PHP profile passed 403 tests and 6,048 assertions. The default JavaScript suite passed 218 cases. The offline sandbox inventory now checks the current sources and rejects an unapproved all-source run. No installed database was migrated.
- The [gallery](ui-evidence/studio-redesign/completion/gallery.md) includes receipt recovery, two simultaneous room bookings, the visible zero-result state, reports and clinic tasks. [Bootstrap checks](ui-evidence/studio-redesign/completion/bootstraps.csv) matched 615 normal routes, 618 in testing and 621 in synthetic testing. The [view index](ui-evidence/studio-redesign/surfaces.csv) and [script index](ui-evidence/studio-redesign/scripts.csv) distinguish direct edits and references from observed use.
- Signed-in checks covered 60 shell states, access revocation in another tab and exact recovery of Arabic, Persian and mixed file queries. A follow-up found a failed lookup could retain a previous empty state. Both languages passed the interruption and recovery recheck. Both finance report links matched all five figures and both selected dates. Access denials were also checked.
- Independent review at `866b119c` cleared the three findings against `624fa07e`. The restricted patient timeline, summary and related records exclude examination evidence. Confirmation loss, interrupted dispatch and a paused worker under a replacement claim were exercised through a local SMTP peer and isolated ledgers. The final checks in these areas passed 61 tests with 2,518 assertions. No external message left the fixture.
- [Bilingual field review](ui-evidence/studio-redesign/completion/field-review.md) covers older users, physical devices, assistive technology and clinical confirmation. Signed-in report exports matched the selected dates in both languages.
- Follow-up to the design review put the tooth identity outside the drawing, removed menu-like marks from native choices, isolated bilingual appointment labels and brought support actions forward. The confirmed receipt now shows the matching amount, method and reference in the history lookup. The Arabic and English lost-response cases passed against the changed views. The JS suite passed 218 tests and the supplied booking regression passed all eight cases.
- At `c74e82bf` booking keeps registration available without granting patient search. A first denied optional lookup is local, while access loss and a changed clinic retire both open tabs. The authorized clinical history fixture already grants examinations.view. Correcting its direct call restored 27 tests with 1,007 assertions. The permission-restricted test remains separate. Report direction, native choice styling and the existing two shifted guardrail lines have direct checks.
- [Route observations](ui-evidence/studio-redesign/completion/render-checks.csv) retain failed and restricted cases alongside 138 full-height captures. The complete schema filled the missing template and prescription surfaces. The [layout log](ui-evidence/studio-redesign/completion/layout-checks.csv) adds mixed names, enlarged type and the font-loader repeat.
- Independent review found that a supplied patient ID could still prefill a restricted booking. A routed reproduction failed in five of seven scenarios before the fix. Nine cases now pass, including an allowed registration handoff, denied unrelated submissions and changed operator, visit and permissions. Credential and remembered login both request retirement of the old session, covered by a standalone regression and a registered login workflow.
- At `d8ad8d84`, the [browser ledger](ui-evidence/studio-redesign/completion/browser-runs.csv) records passing final outcomes for 35 Chromium configurations, eight in Firefox and eight in WebKit. The last 60 signed-in shell observations passed, including both languages. Real session storage confirmed retirement of the previous login record and preservation of unrelated records for clinic and platform.
- The [PHP repeat ledger](ui-evidence/studio-redesign/completion/php-runs.csv) includes all 46 appointment cases and 27 clinical handoffs. A council follow-up exercised treatment booking without directory access in English and Arabic. It preserved the patient, treatment and selected doctor across setup and retry, retained the room after validation, wrote nothing on invalid submit and saved one 37-minute visit. Four cases and 144 assertions passed.
- The [clinical and financial records](ui-evidence/studio-redesign/completion/README.md) now link evidence fingerprints, test counts and [money reconciliation](ui-evidence/studio-redesign/completion/financial-checks.md). The platform invoice contract has no operator dispute or reversal action. The [field review](ui-evidence/studio-redesign/completion/field-review.md) separates physical device, assistive technology, unaided use and clinician checks.
- The bilingual review at `057964b8` led to clearer clinic access, receipt and grouped currency labels and consistent location names in the selector, table and printout. All four signed or baseline chart PDFs and 16 new captures were checked. The [rechecks](ui-evidence/studio-redesign/completion/recheck.csv) distinguish earlier results from the latest application runs.
- At `483a60f0`, confirmed patient registration survives a failed permission check without granting a booking handoff or inviting a second save. The regression reproduced the failure before correction. All 403 package tests then passed with 6,091 assertions. The routed checks passed 61 cases with 2,166 assertions. Independent review cleared the handoff. At `ad1fa941`, Arabic confirmation was aligned with English after an unavailable booking.
- The [expanded finance ledger](ui-evidence/studio-redesign/completion/finance-cases.csv) has 220 passing cases. A second database connection verified the four signed-in provider runs with 932 assertions. The receipt purpose and a single completed request were checked independently of the creation audit. The entry footer now passes the existing separation check. Synthetic employee links and exchange defaults use their canonical schema.
- PR feedback on the post-save booking dialog was reproduced and corrected at `48144b07`. Six [signed-in outcomes](ui-evidence/studio-redesign/completion/intake-handoffs.csv) confirm one patient, one creation audit and no appointment per save. Independent review then identified a native Save only return to an inaccessible booking form. Both denied cases failed before `fc7d42d9` and passed afterward. The full routed files passed 69 cases with 2,234 assertions. The 28-file PHP profile passed 403 cases with 6,105 assertions. All 218 JavaScript tests passed. Two existing guardrail line references were corrected without changing the SQL. [Recheck details](ui-evidence/studio-redesign/completion/recheck.csv) retain earlier failures.
- At `0f99f368` the council rechecked the reception corrections against the saved-file, stale draft and permission-refresh states. A denied staged request returned 403 without writing. [Two script-free bookings](ui-evidence/studio-redesign/completion/native-booking.csv) preserved the chosen doctor, Room 8 and a 37-minute duration. Both languages passed the reception suite at five widths. The [updated rechecks](ui-evidence/studio-redesign/completion/recheck.csv) include negative runs.
- Finish the paired runtime analysis and final evidence review, then verify integration and rehearse recovery on the approved tree. The release is source-only. Keep installed flags, storage, data and schema unchanged.

## December 29 · Draft PR #50 follow-up

[Current gallery and test results](ui-evidence/studio-redesign/follow-up/README.md) and [58 acceptance journeys](ui-evidence/studio-redesign/journeys.csv) supersede the earlier evidence below. This pass changes native views, controllers and models. It repairs room retention, medical text preservation, payment feedback, Operations and messaging reads. Read-only POSTs now reach the signed-in capture runner. No route, schema or activation changes.

The custom 37-minute booking was verified after restart. The remaining 57 of 58 journeys have partial evidence, including routed clinic switch, credit replay and tenant messaging denials. Keep the PR in draft. Next, complete clinic switching, credit allocation and channel policy checks on compatible isolated fixtures, profile the five increased browser medians, and verify versioned clinical history and grace-period behavior. Device review and clinical approval remain open. No release authorized.

## December 29 · Original Studio redesign for external review at 6b382afd

The working copy is based on `63f44263`, including [PR #48](https://github.com/Bassamalsaqqa/dental-saas/pull/48). Its expense correction POST is the additional route relative to the supplied 588 entries. Local route comparison matched 615 registered method and handler pairs. Three synthetic and three test entries were inactive. No controller, route, model, schema or activation changes.

The native [component guide](UI_STUDIO_COMPONENTS.md) covers the shared shell, local typography, responsive navigation and controls. Clinic details now has six directly accessible tasks. Other changes cover Today, booking and the room view, patient and clinical workspaces, correction review, reports, access, kiosk and shared styles for management and stock. Keep disclosure triangles out of both directions. Preserve scope, currency, dates, role restrictions and explicit review steps.

Local evidence includes 33 passing offline browser suites, 230 paired captures of 19 synthetic scenarios in English and Arabic, chart mapping, isolated presenter checks, layout and focus checks, SaaS guardrails and 25 alternating timing samples. The captures had no page-width overflow or uncaught script exceptions. They use synthetic view fragments and do not establish pixel parity across the 344 inventoried view files. After independent review of the full controller change, the CSV guard now pins both the previous and current controllers and asserts PR #48’s exact effective settlement method and account expressions. The controller is unchanged.

Authenticated acceptance used four independent copies of existing synthetic MariaDB fixtures through the native login, isolated writable directories and a private database socket. The repository preflight, live identity and disposable ownership marker passed for each. The authenticated gallery adds 206 working-copy captures in 33 states, including 186 matched to HEAD. Arabic and English platform navigation reached all six clinic sections and returned with Back. The clinic header keeps logged workspace entry separate from 15-minute support. Check both actions with `node tests/regression/StudioClinicOffline.cjs`.

A receptionist booked a 45-minute consultation. A fresh login reopened it in both languages. A manager recorded one ILS 75 cash payment on an ILS 8600 invoice. The preview and reopened invoice showed ILS 8525 outstanding. After restarting the fixture databases, the saved visit matched its patient, doctor, room, time and duration. The single cash posting matched the invoice and balance. Each browser made one submission. Concurrent financial settlement remains a separate acceptance case.

On five signed-in Arabic routes the median main-request query count was unchanged over 15 trials per version. Median browser load time increased by 20–38 ms with network interception, local fonts and caching disabled. The baseline external fonts were blocked. These timings do not predict live performance. The platform WhatsApp overview returned 500 on both revisions. The platform fixture lacks `notification_attempts`, and invoice reads returned unavailable data. No migrations ran. A test-only role received calendar access during the isolated route suite.

The [comparison gallery and evidence](ui-evidence/studio-redesign/README.md) cover synthetic signed-in states. Compact patient navigation now restores ledger and timeline focus. Today leads with booking and shows clinic identity in the toolbar. Manrope is packaged as WOFF2 with the original character maps and widths. The shared CSS and JS total 135,869 bytes against the 136,000 byte test limit.

The review pass verified 215 JavaScript tests and 81 isolated PHP tests across eight suites, including 37 appointment route cases. The initial stock fixture lacked required scheduling columns. The compatible booking fixture passed the scheduling, chart handoff and rollback checks. Two additional mobile browser runners require a dedicated TCP installation. Their PHP suites passed on isolated sockets. Print and export checks matched 50 expected handlers and 16 expected unmatched cases across 22 patterns.

Next, verify the remaining cases on a compatible synthetic installation that includes platform billing, messaging and correction data. Complete the role and denial matrix, stale writes, duplicate requests, correction and statement reconciliation, clinical signatures, print and export checks, accessibility and clinician and staff observation. The 58 journeys remain partially verified. No deployment, migration, activation or merge.

## December 29 · Settled expense corrections released

The [expense correction evidence](ui-evidence/expense-correction/README.md) covers bilingual manager and platform-visit review, dated cash and supplier statements, unchanged stock, drawer custody, reversal and replay. [PR #48](https://github.com/Bassamalsaqqa/dental-saas/pull/48) now isolates cancellation and outcomes by preview, derives payment methods from effective postings and verifies two simultaneous confirmations. Installed definitions passed 9 cases / 448 assertions. Expanded fixtures passed 17 cases / 684 assertions. The suites overlap. Chromium completed the English and Arabic manager journeys including Back and reopening. Independent review findings were addressed and rechecked. Six standalone finance checks and SaaS guardrails passed. The [source-only release](PROJECT_STATE.md#december-29-expense-release-1fe66fe6) passed verification and independent evidence review. No migration or customer financial edits. Keep recovery checks on UTC and verify correction history before any rollback. Vendor refunds and unsupported legacy or foreign amount changes remain outside this release.

## December 29 · Desktop header alignment released

[PR 46](https://github.com/Bassamalsaqqa/dental-saas/pull/46) aligned the navigation control and the page brand with their respective columns. Six offline navigation cases and ten search and menu cases passed, including RTL and 200% text. The shell used 135,945 of 136,000 budgeted bytes. See the [release verification](PROJECT_STATE.md#december-29-header-release-87a5c862). The authenticated historical review below remains separate.

## December 29 · Historical review controls released

[PR 44](https://github.com/Bassamalsaqqa/dental-saas/pull/44) shipped at [738c7cd7](PROJECT_STATE.md#december-29-review-release-738c7cd7). The app supports exact document review and expense settlement labels. Salary evidence requires team-finance view and edit access. Synthetic registered routes covered classification, split allocation, move, release and correction for managers and validated platform visits. The dedicated pre-link and post-link runs passed 69 tests and 2,745 assertions in total. Arabic number fragments now trigger clarification at ambiguous name boundaries. The assistant remains disabled.

Next, verify approved human confirmations against the append-only audit trail and report totals. Preserve unlinked payments pending evidence of their purpose.

## December 28 · Sidebar released

[PR 42](https://github.com/Bassamalsaqqa/dental-saas/pull/42) shipped as [`e9219329`](PROJECT_STATE.md#december-28-sidebar-release-e9219329). The dark sidebar sits below the full-width toolbar. Six Arabic and English browser fixtures passed, including platform notices, header wrapping, scrolling, toggle persistence, keyboard, touch and 200% text. The controls and search suites passed. The synthetic search shell loaded 135,923 local CSS/JS bytes within the 136,000-byte budget. Real operator feedback remains the next usability check.

## December 28 milestone · Core released

[PR 40](https://github.com/Bassamalsaqqa/dental-saas/pull/40) merged and shipped as [`86013e25`](PROJECT_STATE.md#december-28-release-86013e25). Core payments, shared controls, clinic administration and reporting changes are installed. Receipt links remain enabled. No migration, historical correction or optional activation ran. Both WhatsApp channels, assistant processing, OCR and speech remain inactive.

Next, verify representative operator journeys in both languages and measure completion time. Keep any historical evidence submission separate and require explicit approval after private reconciliation. Earlier review notes below describe their respective checkpoints.

### Pre-release verification against a6635a7b

Each standalone patch applies to the original base. A separate ordered series recreates the integrated source and tests. Each standalone patch passed syntax, SaaS guardrails and focused offline runtime tests on exported base source. These covered payment focus and navigation, duty access, snapshot and drawer calculations, patient rehearsal and assistant interpretation and browser interactions respectively. Database results below describe the integrated checkout. No hosted workflow exists at this revision. All fixtures are synthetic. Counts overlap.

### Feature freeze · 5541b113

**At feature freeze.** The recommendation was to merge with installed flags preserved and defer deployment pending release checks. The accepted 5ef10e6b payment layout is unchanged. The app and staff channel now use the same payment question check. Both require finance view and edit plus patient view for payment guidance. “No, print the appointment card” and “لا، كم قبضنا اليوم كاش” no longer trigger payment guidance or denial. Independent review reproduced the original issue and the unrelated correction cases. A separate recheck found no remaining material issue.

**Local acceptance.** On PHP 8.3.6 and 8.4.29, 152 changed PHP files passed syntax checks and 19 offline suites passed per runtime, covering receipts, retries, booking currency, statements, reporting, recovery, assistant and messaging. The assistant stayed disabled under the production environment constant with synthetic opt-in set. Isolated CI4 configuration checks with registrar discovery disabled loaded the lowercase receipt link override, kept checkout and corrections off and left booking history empty. StorageService resolved separate synthetic clinic directories, rejected a symlink and read back a restored synthetic file. These checks did not load deployed settings or exercise a real restore.

The 132 app and public file changes applied and reversed exactly in an isolated Git index against installed a9f99281. The reverse restored one historical whitespace-only line. Front controllers, rewrite rules, dependency locks, active migrations and tracked writable files are unchanged. The five previous standalone patches still apply with the new correction added to delivery five. The ordered series, register and correction reproduced 5541b113. The earlier 75/88 MariaDB rehearsal below remains applicable to unchanged finance and schema paths. No new SQL or browser run is claimed for this text and classification change.

**Remaining gates.** Confirm queue scoping before future messaging activation. Keep optional migrations, checkout, corrections, external providers and both messaging channels off pending separate authorization.

### Corrective review after 2ea182a7

- Follow-up on eeac33c9. The independent review accepted the receipt layout and the original parser fixes. Additional cases now reject common fused Arabic hundreds and teens inside the patient name. Staff payment format guidance requires payment access and a payment clarification. It uses the existing clarification queue type. Both language suites and signed offline continuation were rerun on PHP 8.3.6 and 8.4.29. SQL and rendered results below predate this parser-only follow-up. Tight Arabic balance spacing near 390 pixels and a shared 640 pixel breakpoint remain minor layout observations with no measured overflow.
- Arabic payments and edits now parse the entire amount. Spaced hundreds and thousands preserve the patient and produce 120 and 1,200 ILS in both offline channels. Use مبلغ between a compound Arabic name and its amount. Unrecognized forms request clarification. Council reproduced extra number words inside names and a spoken stock purchase regression. Both now have passing cases, including signed staff continuation and purchase overpayment refusal. The four focused standalone suites passed on PHP 8.3.6 and 8.4.29. The final synthetic assistant SQL run passed 3 tests and 261 assertions on 8.4.29. The receipt selection passed 6 and 222.
- [Eight additional bilingual payment pairs and raw layout measurements](ui-evidence/everyday/pr40-correction/README.md) show notes and confirmation together at 390 × 844 with all methods available. The 320 screen still scrolls. Both languages passed the payment focus, late response, reopen and enlarged text checks. The settlement read stays mandatory. No general performance gain is established.
- Core remains a review candidate. The installed-definition rehearsal below does not cover exact PHP 8.3.38, deployed configuration, storage or real record recovery. The historical currency still requires authoritative dated evidence. No customer investigation or repair was performed. Assistant, credit and messaging activation remain separate. Next acceptance work needs an authorized matching environment and evidence, plus physical usability and provider validation where applicable.

### 1 · Payments and shared controls

- **Locally verified.** A cashier can return to the chosen receipt and provide its reference to a manager. English “Copy review reference” and Arabic “نسخ مرجع المراجعة” have a manual fallback. With two identical 120 payments on 500, correcting only the second to 80 moved outstanding from 260 to 300 once. Replaying preserved the first payment. The credit case reconciled 8,600 less 1,690 to 6,910 due, then 1,190 credit and 7,410 due. A lost response must be reconciled before another entry.
- **Locally verified on configured evidence only.** An Arabic invoice for 800 and receipt for 200 were reviewed together on different booking days. The original amounts stayed intact, leaving 600 due. A failure on the second entry rolled back both. Concurrent edits invalidated review. Unsupported 800 and conflicting foreign evidence stay unresolved. A manager cannot select a currency to resolve them. FinanceCheckout bookingHistory defaults to empty. Historical ranges, source and clinic time zones need documented approval per clinic before operational use. The focused SQL selection passed 5 tests and 192 assertions. A separate print, settlement and reversal selection passed 13 and 1,867.
- **Locally verified on selected surfaces.** EN and AR browser fixtures covered navigation, drawer and sidebar, search, dashboard, focus, interrupted payment, metadata and refund dialogs. Finance reflow reached 320 CSS pixels with enlarged text. The same search shell loaded 135,951 local CSS/JS bytes instead of 139,281, saving 3,330 bytes (2.39%) by limiting finance assets to consumers. The 29-file reference selection passed 152 cases and the focused finance and clinical JS selection passed 155. Physical print, every module and API entry, all correction variants, calendar and clinical workflows, assistive technology and unaided operator trials remain unverified.

A broader 239-case clinical finance, payroll, settlement and inventory selection passed 226 on its first combined run. Twelve child-process cases needed the private database bootstrap. All twelve passed there with 496 assertions. One stale gross-versus-net expectation was replaced by checks for the exact gross label and amount alongside the separate net assertion. It passed with 57 assertions. The dedicated migration-47 test passed on the pre-adjustment fixture. Rerunning it on the upgraded schema correctly rejected the starting state. No migration was reversed. Moving the clinic date initializer before the patient drawer restored binding before provider rows are cloned. All 36 browser and SQL recovery scenarios passed 1,578 assertions at 390, 820 and 1366 pixels in Arabic and English. The two server-driven live-provider browser cases were outside this run. A final integrated check of destination changes, shared contacts, withdrawal and replay of the second equal receipt passed 4 tests with 184 assertions.

### 2 · Clinic operations

- **Locally verified.** A newly provisioned manager created a room and booked a first appointment with a fixture clinician and patient. A duplicate was refused. The fresh setup selection passed 4 tests and 57 assertions. Tests exercise role counts, assigned duties, scoped support and restoring the designated administrator while the plan remains expired. Renewal is separate. “Needs attention” and “بحاجة لمتابعة” lead to scoped support. Exit records the operator. A booking created after team review blocked deactivation, left the membership untouched and allowed deactivation after the appointment was cancelled. Two assignment checks passed 35 assertions. Expiry recovery passed 2 tests and 94 assertions. The control-plane selection ran 52 tests with one two-connection skip, covered in a separate guarded matrix of 22 tests and 703 assertions.
- **Implemented with partial coverage.** The setup link, defaults, team access changes and platform follow-up list retain clinic and plan checks. Full guided onboarding with unaided staff, every role and revenue combination, reassignment of outstanding work, every operational exception and return path still need proof. Existing customer roles were not synchronized or replaced.

### 3 · Reports and storage

- **Locally verified.** The same 12 tests and 1,889 assertions passed on both fresh and expanded MariaDB fixtures, including report paging, concurrent snapshot, interrupted export, receipt keys and currency review. Fixed test provisioning order for role scope and employee payees. Verified initial and repeat provisioning. Only the expanded fixture added schedule amendments. Neither fixture represents a restored customer database.
- “Gross incoming entries across all methods” and “إجمالي القيود الواردة بكل طرق الدفع” show 160 gross while finance reports 150 after corrections in the same fixture. A report viewer can open patient receipts and drawer detail directly when authorized. Patient receipts 300, patient net 280, gross incoming 340, cash movement 80 and total movement 320 are distinct. The signed incoming filter retains supplier returns. An opening of 50 and count of 130 reconciled to zero difference in the browser calculation. No saved physical count was tested.
- [Matched measurements and storage inventory](ui-evidence/everyday/reports-d/README.md) cover 30 paired renders per language. EN fragment size fell from 40,624 to 15,351 bytes, AR from 41,868 to 16,608. Median/p95 milliseconds went from 2.170/3.372 to 1.580/2.434 EN and 2.091/3.366 to 1.591/2.794 AR. One directory preload and one detail count were avoided in the fixture. Snapshot transactions add work. Net SQL timing and production latency are unknown. Retain historical readers and switches until the installed migration inventory, rollback window, restore and full parity checks are known.

### 4 · Patient communication

- **Locally verified with simulated transport only.** “Connect demo clinic” and “اربط العيادة التجريبية” start the rehearsal. A manager can rehearse connecting a sender, selecting language and purpose, reviewing a reminder, delivery, pause, reschedule and withdrawal. Two synthetic clinics routed separately. Settings passed 70 browser scenarios. The testing-only chart binds permission to the verified destination, method, notice, language, actor and purpose. Arabic and Latin formatted shared numbers suppress permission. Replacing a number invalidates a grant. Withdrawal after enqueue stopped dispatch with zero transport attempts. Chart and routing checks passed 3 tests and 236 assertions.
- **Unverified externally.** [Simulation boundaries](PATIENT_WHATSAPP_SIMULATION.md) distinguish the session exercise, database-backed chart and fake driver from a real provider connection. The offline simulator also checks a verified guardian fixture, rejects an ambiguous reply, assigns reception follow-up, and preserves withdrawal after recovery. No real OAuth, sender, template approval, durable production queue integration, staffed response route, real guardian verification, price, delivery or emergency recovery is certified. Patient transport stays closed.

### 5 · In-app and staff assistant

- **Locally verified in synthetic mode.** English “No, 75.50 card” and Arabic “لا، خمسة وسبعين ونص بالبطاقة” replace the earlier proposal. A stale confirmation failed. One 75.50 card receipt left 44.50 due with zero cash. Retry and refresh recovered the same receipt. Clearing chat keeps recovery pending. “I checked this payment” and “راجعت هذه الدفعة” acknowledge the receipt separately from confirmation. A new payment first returns any unacknowledged receipt. Booking uses the existing final workflow. Week-to-date means Monday through today compared with the same weekdays. This convention is limited to the local assistant.
- The operator can preview an image locally, type one stock line or paste labelled bill text. Arithmetic is checked locally and on the server. The imported quantity is bound to the reviewed draft. The ordinary expense form remains the final review. A 1,000 bill with 400 paid left 600 payable and added 125 units once. Two drafts with different items and one supplier reference produced one bill. The final 600 was paid on the next date and replayed. The balance was zero, with two payments and one stock movement. SQL passed 3 tests and 199 assertions. The intercepted browser exercised six EN/AR combinations from 360 to 1280 pixels. A deterministic set covered 174 cases plus a translation check. It measures fixture behavior, with no unseen model evaluation.
- **Staff adapter locally verified for a subset.** Signed offline messages, candidate lifecycle and dispatch used simulated dependencies. One SQL dispatch test passed 2,992 assertions. Thirty synthetic staff runs measured 42.52/57.06 ms median/p95 across local stages. No network or human time is included. The browser offers dictation only with an available local language pack. A test double exercised interruption after an early result, late callbacks and manual editing. No microphone, real speech recognition or image extraction was tested. Full cross-channel parity, durable handoff, broad document extraction, arbitrary clinical and financial actions, real AI, voice, OCR and WhatsApp remain unverified or unavailable. No provider was selected.

### December 28 acceptance checks against the 49 decisions

These checks supplement the historical register below. A tested example does not certify every entry point. No operator trials took place.

| Decisions | Current local evidence | Limits |
|---|---|---|
| 1–5 | Two equal receipts, selected correction, 700 split, replay, transfer and linked reversal. Refund activation passed 1 test with 107 assertions on a separate synthetic database provisioned without the receipt link migration. The other 65 receipt cases passed 2,547 assertions after activation. | No customer import or complete bilingual statement and print trial. |
| 6–11 | Dated currency evidence and unresolved contradictions, correction permissions, refund ownership, cross-month activity, closing and reopening checks. | Unproven historical entries stay open. No repair or backfill. |
| 12–18 | Paid commission differences preserve payout history. Cross-visit billing, price corrections and document review use existing financial records. | No verification of real clinician agreements, printers or every entry route. |
| 19–31 | Sixteen visit tests with 911 assertions covered staged registration, rollback, walk-in, rebooking and return. Erroneous examinations omit Edit and Print even with inconsistent draft status. Signed records retain Print. | Optional details and walk-in storage were exercised on synthetic tables only. Full chairside and disability-access trials remain open. |
| 32–35 | Reviewed stock receipt, supplier balance and replay. Zero on hand stays selectable under existing shortage rules. | A complete lot and cost transition still requires a representative baseline. |
| 36–38 | The calculator shows 148.00 counted against 149.50 expected as −1.50 without posting. Daily, analytical and method views reconcile. | No physical drawer count, automatic posting or period closure. |
| 39–43 | Roles, support, lapse and renewal were exercised separately. The platform selection ran 136 tests with one skip. That two-connection retirement case passed separately with 14 assertions. Platform role, billing and directory fixtures passed 13 tests and 10,525 assertions. | The finance export permission is now in the catalog. No installed role or grant changed. Verify effective permissions before any synchronization. |
| 44–49 | Desktop sidebar, mobile navigation, patient return, contextual search, keyboard focus, dialogs and selected EN/AR flows. | No complete mobile, accessibility, slow-host or unaided task study. |

### Compatibility and council recheck · 02c4e122

- The assistant now opens the real booking form in both languages. The test checks the selected patient, doctor, room, time and duration against availability, submits the form and repeats it. Exactly one visit was recorded. The duplicate returned SLOT_UNAVAILABLE. The three assistant cases passed 223 assertions before and after the upgrade.
- On an isolated synthetic target, the test provisioner stopped at LinkStandaloneReceipts with 87 tables and 93 migration records. It refused to initialize over an existing target. After adding a synthetic invoice, payment and treatment, the next nine migrations preserved the original values in all seven compared tables, including memberships, role grants, subscriptions and patients. A second upgrade changed neither those snapshots nor the migration count. The same eight report and receipt cases passed 1,860 assertions on each side. This approximates a migration boundary. It differs from the installed 75 tables and 88 migrations.
- Three independent perspectives covered finance and reporting, clinic and patient permissions, and assistant recovery and booking. Regressions reproduced malformed expired support, missing authority on the follow-up list and loss of suppression when a formatted number moved to another chart. The fixes passed 14 cases with 443 assertions. A follow-up caught case-insensitive SQL role matching. The mixed-case regression reproduced and passed after strict matching. The final administrator suites passed 73 cases with 1,378 assertions. Five offline messaging cases passed 440 assertions. No real sender was contacted.

### PR 40 review follow-up

Both findings reproduced locally on the initial review branch. The access list now resolves active clinics in batches of 100 before limiting the result to 100 issues. An unassigned clinic following 100 healthy legacy clinics appears in the list. Receipt lookup follows the same actor, clinic and membership for the remaining session recovery window. Leaving the clinic invalidates the draft. After returning, the previous token cannot authorize a payment and a new collection first recovers the unacknowledged receipt.

The combined administrator and assistant run passed 77 tests with 1,621 assertions. Independent source review found no material issue in these two fixes. There is no Actions workflow on the base or head. At that revision the disabled invoice-credit retry concern and customer restore parity were still open.

### PR 40 · Installed definitions, credit retries and staff continuation through 31c68c02

**Customer compatibility.** Both private metadata files matched the installed a9f99281 recovery snapshot hashes. The new [fixture](../tests/_support/Database/InstalledDecember27.php) accepts only these definitions and journal entries on a fresh, preflighted disposable target through `scripts/provision_test_db.php --installed-dec27` with a private `DENTA_SCHEMA_DIR`. A repeat on an existing target was rejected. MariaDB 12.3.4 matched 75 application definitions and 88 migration entries, apart from the documented ordering of the two prescription constraints. The marker is separate. No application migration ran on this fixture. PHP 8.4.29 and synthetic roles and records were used. The final integrated finance selection passed 15 tests with 472 assertions, including historical review, correction, replay, void authority, credit, patient statement and revenue. This closes the schema identity gap for those paths. PHP 8.3.38 parity, customer records, deployed settings, storage, recovery and the remaining routes still need separate evidence. The earlier 87/93 upgrade fixture exercises a different history.

**Historical currency at fixture review.** Only metadata was used at this stage. The checkpoint definitions and migration journal cannot attest the clinic’s historical unit. [The operational procedure](OPERATIONS_RUNBOOK.md#historical-booking-currency-review) separates read-only investigation from correction. The clinic history remains empty by default.

**Optional invoice credit.** A rotated retry returned 200 after a successful link before the fix. Successful link, allocation and return now invalidate that document’s retries. The routed partial application test confirms one 30 application, 70 on each side, expired retry URLs, preservation of another draft, return and full reapplication. The focused pair passed 124 assertions. Seven expanded-schema finance tests passed 233 assertions, including the closed-period case unavailable on the installed schema. Invoice corrections remain disabled.

**Rendered comparisons and measurements.** [64 captures and 80 raw timing samples](ui-evidence/everyday/pr40/README.md) cover payment, correction, sidebar, patient account, booking, staff, financial reporting and platform administration. No broad speed claim is supported. Eleven administrator, routing and booking tests passed 278 assertions. The assistant browser check covered six language and viewport combinations with simulated endpoints.

**Reports and assistant.** Shared read-only snapshots now cover daily receipts, drawer totals, assistant summaries and their breakdowns. Two concurrent snapshot and ledger tests passed 41 assertions. Each patient comparison window is aggregated by day in one query. The assistant keeps payment method, partial-week boundaries and patient scope. An ambiguous afternoon needs a time and an invalid numeric reply preserves the booking. The structured interpreter accepts bounded read proposals without requiring example phrases. Language interpretation remains offline and the application pilot remains synthetic. The final assistant SQL and currency selection passed 11 tests with 388 assertions.

**Staff handoff.** Staged tables retain one current event per binding, a digest of the single-use handle and references to the admitted journal. No new message copy or automatic migration. Context expires with its sources, stops after 12 linked turns and requires current authority. Fresh workers restored weekly cash filters and comparison, then rejected replays. Simulated dispatch passed 3,067 assertions. A separate MariaDB fixture admitted a follow-up while another connection held the predecessor command lock, and verified server restart, cancellation and suppression. Thirty recording-only staff runs measured 41.34 ms median and 107.27 ms p95. No provider or staff pilot was involved.

**Council.** Huda Gmail reproduced the credit retry and identified the staff lock inversion. Adam identified inconsistent report reads and time recovery gaps. Bassam reviewed the installed fixture. Huda Hotmail independently rechecked the lock and report fixes at 31c68c02. These reviews covered code and supplied evidence. The integrated execution was local. No external approval of this follow-up is implied.

### Review and release boundary

Independent reviews identified recovery, duplicate document, permission, historical evidence and integration issues. Focused retests cover the corrections. An independent reviewer rechecked the payment, speech and bill fixes and identified a remaining recovery case after a failed commit. Recovery now reads the journal under the invoice lock, keeps an uncertain attempt and releases a confirmed absent one. Acknowledgement now requires a successful journal lookup even when the original token is presented. Independent review confirmed that the original token cannot dismiss an unavailable lookup. This was a focused review of receipt recovery. There is no complete independent sign-off. No new runtime dependency was added. No measured unaided clicks, staff time, completion rate, matched host HTTP, complete SQL counts, operator contention, provider costs or full 49-decision acceptance result is available. At that review, pilot and production clearance were pending.

The subsequent [source-only release](PROJECT_STATE.md#december-28-release-86013e25) leaves storage transitions, external processing, retention, staffed reply ownership, budgets and each channel’s activation separately gated.

## Everyday clinic work · Released December 27, 2026

[PR 38](https://github.com/Bassamalsaqqa/dental-saas/pull/38) shipped as `a9f99281` after independent review and Owner approval. [Installed state](PROJECT_STATE.md#december-27-release-a9f99281) and [recovery](OPERATIONS_RUNBOOK.md#pr-38-source-recovery) govern future work. The [full release register](https://github.com/Bassamalsaqqa/dental-saas/blob/a9f9928195f7b52beb107585af3fa1a26acaf520/docs/WORK_PROGRAM.md) preserves each revision, superseded finding and test boundary.

- English and Arabic synthetic journeys covered receptionist booking, dentist signing, cashier collection and reconciliation. Separate checks covered correction history, failed financial printing, retry and duplicate prevention. Missing currency evidence must never become a guessed total. Preserve independently supported periods.
- The Owner accepted measured performance trade-offs and outstanding physical-device, printer and unaided staff trials. The evidence below records coverage at the time of testing. It grants no activation or migration authority.
- Keep historical document recovery separate and high priority. Follow up privately on provider snapshots, verify ownership and identity before proposing recovery, and obtain separate authorization before any restoration. Keep operational details outside Git.
- Next product evidence for [issue 36](https://github.com/Bassamalsaqqa/dental-saas/issues/36) is an unaided payment correction and balance explanation on real devices. Retain the [payment evidence limits](#remaining-payment-evidence).

### December 27 · Owner decisions and acceptance

**39 observed · 7 conditional · 3 partial.** These classifications carry forward the evidence at `f5e05e6b` across multiple revisions. Later checks through `c690c4dd` supersede only the cases they exercised. Every row still has acceptance work.

- **Conditional** — 2A, 5A, 14A, 15A, 16A, 19A and 28A depend on compatible storage, configuration or approval. Synthetic success does not authorize activation.
- **Partial** — 44A needs product-wide interaction checks, 47A needs return and recovery across workflows and 48A covers the manager receipt correction and separate-role signed visits in both languages. Broader mobile journeys remain open.
- **Observed** — the other 39 rows have evidence of a core outcome. Use the last column for the remaining checks. See [appointment return](ui-evidence/everyday/review-38/README.md#return-to-an-edited-appointment), [expense editing](ui-evidence/everyday/review-38/README.md#expense-editing) and [enlarged collections](ui-evidence/everyday/review-38/README.md#monthly-collections-at-200-text) for examples of bounded coverage.


B denotes browser evidence, S synthetic SQL or routed persistence, O offline checks. R numbers refer to lines in the [945d6d02 register](https://github.com/Bassamalsaqqa/dental-saas/blob/945d6d02debb977dae723939e9bc2c1e893a081f/docs/WORK_PROGRAM.md). Capture commits preserve artifacts. They do not identify the running build. Historical results do not certify later changes.

- P = 5cd1bfca, EN/AR desktop, verified support via Clinics, manager and same-day editor, separate sign-ins, statement return and SQL checks. C = bbc0b638, separate care and finance fixtures.
- K = c7f8f472. E = ef12ec68, targeted checks of bb78890f only. Browser widths are CSS pixels. Mobile touch was emulated.
- [Recorded installation](PROJECT_STATE.md) at beb41075 used PHP 8.3.38 and MariaDB 12.3.4, 75 tables, 88 applied migrations and 11 deferred. Receipt links enabled, combined checkout and invoice replacement disabled. This entry describes the earlier fixture. P included optional membership and provider fields. Selected later SQL runs used PHP 8.4.29. Repeat lint and affected workflows on PHP 8.3 and 8.4. Verify web and CLI versions, extensions, SQL mode and collation before release.
- OptionalPatientDetails and WalkInArrival remain proposals outside discovery. Branch migration files for grace, periods, provider basis, issued line prices, provider differences, scoped permissions, clinical versions, treatment terms and membership roles are distinct from the historical deferrals. Compare installed, missing, partial and expanded synthetic schemas. Require safe fallback or refusal without partial writes. Check dependencies, retained records and recovery before activation.

| ID | Implementation and bounded evidence | Remaining acceptance |
|---|---|---|
| 1A | ReceiptAllocation and InvoicePaymentCorrection. P B/S each voided the released 500 once, retained originals and actor, no refund. | Recheck linked cancellation, history, printed evidence and no-return wording across roles after later changes. |
| 2A | InvoiceCorrectionService, correction switch off. Capture aedb08dd B 190 excess refunded, later 100 reused. R287 S direct and linked 90 returned plus 100 reused. | Show paid 1,000 → 800, 200 available, one actual refund and rejected duplicate across accounts and reports. |
| 3A | ReceiptAllocation and payment drawer. R197 O oldest 500 + 200, S edited 400 + 300 leaves 800. P S distribution replay and rollback. K saved 200 + 100. Move and Release each reached 10 review. Self-only destination hid Move. | Post both operations and retry the 700 case from both forms. First 100 suggestions only. |
| 4A | ReceiptReplacement and InvoicePaymentCorrection. Capture 25eab658 B restored 8,600 outstanding and 400 destination credit. P S both patients, linked replay, denial and rollback. K EN phone interrupted responses and replayed replacement 400 → 300 and separate 600 transfer once each. Originals, earnings, drawer, clinical and payroll checks passed. | Complete AR posting, linked transfer and both statements on the candidate. |
| 5A | Capture 38c51d24 B/S independent invoice moved, original receipts retained. R152 linked wrong-file addendum preserves source and blocks reuse. K retained terminal evidence and denied archive replay. E verified the cashier warning and neutral heading on a synthetic review marker. Earlier references · [Move an independent invoice](ui-evidence/everyday/invoice-transfer-en.png), [Arabic on mobile](ui-evidence/everyday/invoice-transfer-ar.png), [new debt](ui-evidence/everyday/invoice-moved-ar.png), [receipts stay on the original account](ui-evidence/everyday/invoice-retained-credit-ar.png) | Resolve clinically linked debt disposition. Neither the marker nor addendum moves debt. Confirm authorized history and API behavior. |
| 6A | BookingCurrencyReview. R157 S dated evidence, preserved FX, midnight, rollback and replay. R108 O synthetic report. B —. Earlier references · [evidence limits](FINANCE_CURRENT_STATE.md#everyday-branch--evidence-and-limits) | Demonstrate unknown 800 ILS at 1.00, withheld net, review and dated resolution through reports. Reconcile dry-run totals, conflicts, rerun and recovery. No live inference or repair. |
| 7A | PermissionService and verified clinic visit. P B/S support entry, writes, actual actor and exit. R221 S repayment IP and before/after. | Same correction with actor and IP, stale clinic switch rejection, restricted files, exports and API across roles. |
| 8A | Receipt correction authority and optional extension. P B own-day editor, S historical denial, other collector and revoked rights. | Clinic midnight, extended staff versus manager across entry types and closed periods. |
| 9A | ReceiptAllocation. P S refund attribution and competing allocation. R285–287 B/S refund versus reuse. | B partial then remaining refund, method, prior return, duplicate denial and statement, drawer and commission reconciliation. |
| 10A | Receipt dates and settlement writer. R203 S invalid dates and replay, R229 S backdated full payment. No separate backdating grant identified at R157. | September 19 collection and September 20 posting verified on screen and print. Check historical zones, open-period authority and unresolved report units without inventing a grant. |
| 11A | FinancePeriod, optional. Capture 7310c3e5 B close and reopen, R164 S contention, separate authority. P S closed-day recheck. | Verify default off, missing schema, audit and all affected writes including stale sessions. |
| 12C | ProviderEarnings. Capture 234f60b2 B unpaid 0/300, S 400 collected → 120, fixed 100 unchanged. R124 serial through 73f5f482. 054a2003 S legacy and payout-only 2/42 each, basis 6/190, full 13/604 including delayed billing, mixed bases and manager resolutions. | Check rendered defaults, delayed payouts and compatibility on candidate. Historical tests on sparse fixtures cover narrower cases. |
| 13B | ProviderDifference, optional. Capture a218be76 B paid 300 revised to 240, 60 repayment. R162/221 S absorption, deduction and races. P S prior payout preserved. 054a2003 full S includes five resolution cases. | Confirm visibility through subsequent payout, retry and export. |
| 14A | InvoiceLinePrices and correction service. Capture 3de8986e B issued line 100 → 75.25. R227 S issued price history. | Optional line storage and corrections enabled in isolation only. Reconcile original clinical charge, payout, statement and reports. |
| 15A | Invoice creation and drawer. R165 B 10% off 0.05 → 0.04 and 12.5% plus tax → 115.50. Capture a82b9a63 saved line prices. | Verify single amount/percent discount after issued edit, no compounding across reload, print and export. |
| 16A | InvoiceCorrectionReadService and document history. R253/285 B original and corrected copies, S original 8,600 preserved. | Verify stable public reference, linked numbering and prior print replay. Fiscal document rules need qualified approval. |
| 17A | MoneyTrailService and patient ledger. P B/S outstanding / available / net 8,600 / 1,690 / 6,910 → 6,910 / 0 / 6,910 → 7,410 / 500 / 6,910 → 7,410 / 0 / 7,410. Retained 1,190 each. K verified removed-only and filtered history, receipt return and viewer zero writes. E verified empty and recovered results. | Confirm mixed currencies, uncertain subtotals, print and statement parity on candidate. |
| 18A | Receipt reasons and correction preview. P B visible void reason, S audit. R201 B/S Arabic credit return reason. K rejected 400.01 above 400 and invalid precision with localized guidance, preserved reason, focus and unchanged payment snapshot. | Check sensitive edits, routine descriptions and submitted refund reasons. |
| 19A | PatientIntake, nullable proposal. Capture 992c04e7 B/S no phone and first booking. R408 S three nullable fields. See December 27 local handback. | Keep the legacy fallback until the nullable proposal is separately approved. |
| 20A | Patient match and staged registration. R168 S shared phone, changed authority and rollback. See December 27 local handback. | Repeat expiry in English and verify physical touch when available. |
| 21A | AppointmentSchedulingService. C B/S stale 15:00 slot inserted no patient, retained pending reference, 15:30 retry created one patient and booking. | Rejected request used fetch. Repeat rendered validation, shared phone, double submit, interrupted save and expiry. |
| 22A | ClinicSchedulingConfigurationService and slot controls. R167 O presets, custom and invalidation. C B/S direct 30 minutes. | Verify clinic default and custom duration independent of treatment across save and edit. |
| 23B | Room lifecycle and scheduling locks. C B/S blank required room, retained reservation and explicit selection. R167 S contention. | Repeat room-first, setup, conflict, unavailable legacy room and reschedule. |
| 24C | DoctorWorkspace and scheduling. C B/S doctor alone invalid, both resources required, eight conflicts without extras. See December 27 local handback. | Retest queue, individual hours, changed eligibility and simultaneous saves. |
| 25A | Walk-in chair partial. C B/S direct arrived, queue null resources then same visit in chair with arrival preserved after manual reload. 945d6d02 added fresh availability GET and localized confirmation. | Verify repeated reservation expiry with and without dashboard return, focus and AJAX and redirect success. |
| 26A | AppointmentStageReview and TodayRoutingService. Capture 98271420 B finish. R170 S 14/887. C S occupied interval survived earlier finish. | Resolve Studio stage expectations against valid transitions, verify cancellation, no-show, follow-up, reschedule and legacy confirmed display. |
| 27B | ClinicalAppointmentContextService. C B/S start opened linked exam, saved and reopened. R173 S duplicate and override checks. See December 27 local handback. | Check reuse across procedures and fresh follow-up without copied findings. |
| 28A | ClinicalChargeLineService and FinanceCheckoutRequestService. Capture 7a36f177 B two visits, 75 of 200, 125 due, no reselection. R229 S unpaid, partial and full. C passed SQL and disabled browser checks. 945d6d02 added scoped recovery with offline doubles. | Check enabled browser, expired claims, actual commit recovery, absent schema, stale selection and rebill races on candidate. |
| 29A | Quote and independent advance. R315 B 150 estimate, later 50 and 100 receipts. R339–346 B saved advance. | Tie printed quote to zero SQL debt before issuance and separate advance through subsequent use. |
| 30C | ClinicalVersions and signed governance. Capture ed97c168 B prior assessment and charge context. R124 S correction and print through 73f5f482. K S chart admission and replay denial, retained evidence, invalidated commands and archive replay. Earlier references · [English desktop](ui-evidence/everyday/exam-versions-en.png), [Arabic mobile](ui-evidence/everyday/exam-versions-ar.png) | Check publication race and metering with two connections, amendments, original signed print restrictions, authorship and clinical sign-off. |
| 31A | Doctor room preference. R171 B explicit 32 suggestion, room-first 31 retained. S saved, reloaded, rejected stale clear and retired the suggestion without moving the visit. Capture a82b9a63. | Repeat changed doctor and nonexclusive booking after reload on the candidate. |
| 32A | TreatmentStock. Capture 58b199d9 B opted into two boxes then adjusted to one, S costs 16 and 8. See December 27 local handback. | Preserve clinic, clinician and treatment type boundaries when defaults change. |
| 33B | InventoryUsageService. R175 S signed stock −2, replenishment to 3. R275 B warning and S −3. See December 27 local handback. | Retain signed-schema and lot compatibility checks before rollout. |
| 34A | InventoryMovementService and supplier bill. Capture d94e76aa B 125 × 8, 400 paid, 600 due. R176 S dropped confirmation, rollback and exact cents. Earlier references · [Arabic mobile entry](ui-evidence/everyday/purchase-ar-mobile.png), [result](ui-evidence/everyday/purchase-result-ar.png), [English stock](ui-evidence/everyday/purchase-stock-en.png), [bill](ui-evidence/everyday/purchase-bill-en.png), [2,494 px](ui-evidence/everyday/purchase-before-en.png), [1,472 px](ui-evidence/everyday/purchase-after-en.png), [bill before](ui-evidence/everyday/purchase-result-before-en.png), [100.00 bill after](ui-evidence/everyday/purchase-result-en.png), [stock receipt](ui-evidence/everyday/purchase-stock-ar.png), [100.01 Arabic bill](ui-evidence/everyday/rounded-bill-ar.png) | Confirm supplier statement, later settlement once, stock correction and no duplicate expense. Catalogue estimates do not prove historical cost. |
| 35A | Finance task dialog. R177 B EN/AR attachments, S three files matched three expenses. R303 S bank, card, cash and override. Earlier references · [English dialog](ui-evidence/everyday/quick-attachment-en.png), [Arabic mobile](ui-evidence/everyday/quick-attachment-ar.png) | Verify four-field no-file path, date, retained input, entitlement and drawer after retry. |
| 36A | CashCount. R178 B/S 149.50 expected, 148 counted, −1.50, bank excluded. P S discrepancy retention. Earlier references · [Arabic mobile count](ui-evidence/everyday/quick-count-ar.png), [reloaded result](ui-evidence/everyday/quick-count-reloaded-ar.png) | Repeat disabled, concurrent stale count, reload and confirm no posting or period lock. |
| 37A | Capture 4a81b13c B shared 170 versus personal 100 before opening. R247 S replay, refund actor and original custody. P S linked drawer preservation. | Confirm default and separation across operators, correction dates and reports. |
| 38A+C | FinanceAnalysis, FinanceCashReadService and reports. Capture 6832286d B 1,000 billed, 1,200 collected, 200 returned. R233 S historical. f004d862 drill-down, 4c0ad11f O entitlement and fixture changes. 929f8506 S 11/405 historical moves, FX and rollback. 054a2003 S move 1/35. K S dated treasury totals. | Reconcile revised paging fixture and strict grants, exact cents, unknown metrics, date cutoffs, statements, mobile charts, print and CSV. Profit withheld without reliable costs. |
| 39A | Capture b1774474 B personal earnings 240, paid 150, due 90 and limited balance. R180 S/API combined role, export revocation, JSON 403. 929f8506 combined role saw 25 rows, stats, employees and payables denied with 403. Earlier references · [Personal earnings](ui-evidence/everyday/dentist-earnings-ar.png), [patient balance](ui-evidence/everyday/dentist-balance-en.png), [Arabic mobile view](ui-evidence/everyday/dentist-balance-ar.png) | Check own prices and leakage in charts, counts, files and APIs after duty changes. |
| 40A | MembershipReview and PermissionService. Capture bc417616 B combined duties. R126–128 through c73aafa4 S 38 cases each legacy and migrated, contention and rollback. 929f8506 linked S pause revoked token and retained booking, stale update 409, primary-only resume, reassignment and revocation. AR saved duty required confirmation. Earlier references · [staff presets](ui-evidence/everyday/team-duties-en.png), [optional membership links](../app/Database/Migrations/2026-12-27-070000_AddClinicMembershipRoles.php) | Verify preset customization, grants and EN/AR legacy single-role fallback. |
| 41A | ClinicMembershipService. Capture c0f047e9 B enroll, grant, disable and resume. R172/199 S same identity and booking. | Follow one login-free doctor through care, compensation and enablement, including multi-clinic denial. |
| 42A | ControlPlaneSubscriptionService. Captures 99779f8b and 6c0975cf B reminder, archive, print, CSV and renewal. R219/279 S file replay, cutoffs and old schema. | Optional grace only, legacy denies at lapse. Verify contracts, all roles, blocked writes, extension and intact records after recovery. |
| 43A | Activity history. Capture b3b0b63b B bilingual localized reason, keyboard and restricted dialog. R221 S actor, IP and before/after. | Confirm trusted origin configuration, time, redaction and restricted history across modules, exports and legacy events. |
| 44A | Studio layouts and shared controls. Capture 695f173e B shorter patient header. C B 48 ledger spacing checks. S via underlying workflows only. 054a2003 passed all 12 ledger layouts. K passed six correction and ledger cases. | Review remaining screens, enlarged text, errors and empty states. |
| 45A | StudioVisitAccess R186 O seven mixes, EN/AR primary and More. 4c0ad11f O strict report grants. B partial P support entry, S permission endpoints only. | Verify navigation and direct URLs under revocation, malformed grants and keyboard access. |
| 46B | Shared dashboard, TodayRoutingService. R186 O five mixes, S MariaDB HTTP 3/36. Capture 98271420 B completed count. | Compare receptionist, dentist, combined and manager on identical data including order, hidden totals, chart endpoints and action denial. |
| 47A | Patient history and ledger return. P B statement → four records → Back. C B/S staged retry. R201 B Escape restores focus. K restored Move and removed receipt focus, localized invalid exam drafts and visit return. E kept hidden actions closed under an injected filter change. | Verify natural cross-page filter changes, paging, drafts, scroll, refresh and stale sessions. |
| 48A | Responsive Studio controls. C B EN/AR 390, 820, 1366 ledger and AR touch emulation. S via care and account rows only. K tested EN Enter and AR RTL emulated taps at all three widths. | Complete broader interaction, zoom, mobile tasks and physical device trials. |
| 49A | OnboardingService and support. Capture 992c04e7 B/S clinic to first booking. Capture 99779f8b billing and renewal. P B/S support entry and exit. | Repeat payment, extension, staff customization, history, technical controls and safe return as one journey. |

### Remaining payment evidence

The 548-case financial matrix records scoped execution across revisions for **7 of 80** origin-to-outcome rows (M300–302, M324–325, M356–357). The other 73 remain unverified. The inventory tracks 11 PR items and 40 separate follow-ups. The cause of the reported clinic symptoms remains unknown.

- Start at Patient → Finances with synthetic legacy records, a cashier and restricted roles. Distinguish source review from a completed correction. Keep unverified balances unavailable and unsupported reversals blocked. Check native browser Back from a drawer-selected invoice on page two with pending filters. The in-app Back link passed.
- Test wrong-patient recovery through permitted void, verified replacement and retry. Verify the return destination and reconcile both charts, receipts, cash and audit under the appropriate grants. A duplicate needs no replacement. Never reassign posted history or collect twice.
- Test full-name search across EN/AR workflows. Compare bilingual audit logs with the recorded actor, clinic, event and IP. Leave missing IPs unknown. Observe unaided staff on physical devices, including RTL, keyboard, zoom and recovery after interruption. Engineering checks do not establish human acceptance.

### Earlier proposal · Application-wide simplification and performance

For DX-02, PERF-01–10 and J39, profile 20 representative tasks in isolation under matching Hostinger PHP, MariaDB, schema, flags and resource limits. Start with the Finance list, slower in all 72 synthetic pairs (19→28 queries). Trace repeated reads, simplify navigation and refactor duplicate controller, view and script logic one workflow at a time. Retire unused code only after checking consumers and proving parity.

Compare cold and warm p50/p95, query counts, memory, transferred bytes, duplicate code, steps, completion time and errors. Preserve existing workflows, API contracts, EN/AR and RTL behavior, tenant isolation, permissions, clinical evidence and audit history. Require exact balances and single posting under concurrent retries, with locking and rollback verified.

## Standalone refund continuity • 25 December 2026

[PR 34](https://github.com/Bassamalsaqqa/dental-saas/pull/34) merged at `ae7417bf519c25b5c9aa2b22389b8f44c7de3db4`. [PR 35](https://github.com/Bassamalsaqqa/dental-saas/pull/35) merged and deployed Dec 25 at `9a69a87c2ca3384253c22ac3b5c7ec48ba4ed522` (tree `db5f3e4b69497177b74c9df678a019c95e3cc249`; 0-byte diff vs `214fab38`; [frontend guard](../scripts/ci/frontend_rebuild_guard.php) keeps app pin `0eed4a0911c2b59d9c1acbcd46d01442bf404eb8` / `c9bb41dd07bdf3afa07dc9b2ad863de7fdf31e16`). Record: [PROJECT_STATE](PROJECT_STATE.md#december-25-release-9a69a87c).

- **Contract:** Legacy refund entry redirects (`303`) to `/finance#refund-source`. Incomplete API refunds return localized `400`. `financecheckout.receiptLinksEnabled = false` returns **`403 RECEIPT_LINKS_DISABLED`** even with missing schema; `true` with missing/incompatible schema returns **`503 RECEIPT_LINKS_SCHEMA_REQUIRED`**. No generic refund or inferred receipt identity.
- **Verification:** Isolated `--receipt-links` (`20/1,218`), `--api` (`49/354`), `FinanceTaskEntry` EN/AR, MariaDB 11.8.6 rehearsal (`156` assertions), and native MariaDB 12.3.4 constraint/restart parity passed. Live cutover (`08:18:50Z` apply, `08:21:21Z` enable, `08:23:26Z` reopen, `08:25:05Z` post-reopen) ran only `LinkStandaloneReceipts` (`74→75`, `87→88`, `batch=66`, `0` links, 11 deferred absent) with zero live financial POSTs, 17 EN/AR routes, 93/93 CDN assets, 6 retired `404`s, unauth API `401`, `/activity-log/api` JSON denial (`302` HTML), 18 Chromium renders (`0` errors/5xx/overflows), 54 durable-storage digests matched at closeout, archive manifests `4/4,3/3,3/3,20/20`, CSRF logout (`ar` restored), `64/64` public postflight & `2.16 GiB` reclaimed (reported).
- **Remaining acceptance / next bounded task:** Monitor without synthetic writes; after any first write, pause via `financecheckout.receiptLinksEnabled = false` and keep link-aware readers. Address PR #35 **P2** in a separate follow-up (Finance search matches first/last/tx# separately, not full name; workaround: surname or receipt #). Still open: physical devices/printers, midnight/period close, global `PROCESS` visibility, single-location timing, 1 unexpired eligible legacy API token (`0` active in 30d), operator `/activity-log` HTML (`302`), and 11 deferred migrations.

## Evidence boundaries

### Money evidence and rollout

Run [the isolated runner](../tests/regression/administrator/run.py) serially with [prepared donor prerequisites](DEVELOPER_ONBOARDING.md). `POST finance/receipt-draft` stages only; `POST finance/{id}/receipt-link` previews and confirms under fresh locks. PR 34 R1–R13 invariants (full per-thread tables in `git show cb6d572d:docs/WORK_PROGRAM.md`):

- **R1–R2:** Same-day direct use requires clinic-today `paid_date` and `transaction_date`; older/drifted unlinked receipts require explicit `patient_advance`/`separate_income` classification and lock classified terms. Refunds attribute per receipt; ambiguous unlinked legacy refunds stay restricted.
- **R3–R6:** `Correct payment` supports atomic release+linked void/move/refund/apply with preview revision hashes (`SETTLEMENT_STALE` on mismatch); API refunds require `finance:create`+`view`+`edit` plus `patient_id` or `expected_revision`; switch defaults off (`403`) independently of table (`503`); `>100` open invoices page cleanly.
- **R7–R13:** EN/AR multi-source refund cap wording, localized API error envelopes, `320@200%` finance/receipt/transfer reflow, `MoneyTrail` separating gross/write-offs/reversals, effective void/refund status, batched Apply/Move payout exclusions, and Phone validation order.

Arabic test-data review steps: (1) duplicate payment → open invoice → duplicate receipt → «إلغاء دفعة سُجّلت بالخطأ» (no cash handed back); (2) separate receipt → «تصحيح الدفعة» → «ربط بفاتورة» (confirm once, no new payment); (3) «سجل النشاط» → read «عنوان IP المسجّل» (never infer missing IP).

### Booking evidence

[Reception](../tests/regression/ReceptionOffline.cjs), [registration](../tests/unit/PatientRegistrationNavigationRouteTest.php), and [setup](../tests/unit/DoctorIdentityWorkflowTest.php) cover phone-first lookup, shared phones, booking recovery, and missing providers/rooms. Selecting a visit keeps its stage unchanged; check-in, completion, and payment stay separate.

### Clinical evidence

[Handoff](../tests/unit/ClinicalHandoffWorkflowHttpTest.php) uses linked exams, preserves stored chart/costs on unrelated drafts, rejects stale edits, and keeps signed records and prior narratives intact. See [CLINICAL_CURRENT_STATE](CLINICAL_CURRENT_STATE.md).

### Finance and stock evidence

[Settlement](../tests/unit/FinanceSalaryWorkflowHttpTest.php) covers stale requests, replay, receipt history, and currency (first full FX void uses original cents). [Daily inflow](../app/Services/FinanceCashReadService.php) separates cash from all methods; combined checkout stays off. [Platform billing](../tests/regression/PlatformBillingOffline.cjs) tracks separate partial settlements.

### Workspace and performance

PR 33 dev batching cut directory queries `967→30` (clinics) and `1,965→30` (users); across 24 local AR samples, median visit open fell `350→50 ms`, while **patient search p95 rose `379→811 ms`** and **new clinic p95 rose `534→1,098 ms`**. Repeat on representative devices/networks before production conclusions.

### Communications and administration

[WhatsApp](WHATSAPP_CURRENT_STATE.md) separates staff access, patient preferences, and provider setup; withdrawals survive number changes; live activation/dispatch need separate approval. [API](APP_API_CONTRACT.md) version checks are opt-in; legacy clients without versions cannot detect stale reads.

### ADM-01 and ADM-06 • December 24 verification

On `c2cd9906`, the [membership regressions](../tests/unit/P0MembershipMutationReviewTest.php) initially failed two signed-in checks because the patient heading now uses automatic direction. The tests now check the name and left-to-right identifier in the identity header. No application change was needed. Both departure routes preserved other-clinic access. Verified roster-only return, booking and history, separate login resume, platform override denial, quota and audit rollback. Older suspensions without versioned evidence still require platform review.

The [administrator runner](../tests/regression/administrator/run.py) used a focused PHPUnit filter for administrator contention, transaction boundaries, audit rollback, signed-in membership and doctor departure. All 172 tests passed with 8,049 assertions on a verified private MariaDB 11.8.6 donor copy. Role deactivation blocked assignment, replacement, restoration and staff demotion without a success audit. Expiry checks established valid authority after the observed lock wait began and expiry before release. Preflight, marker, listener ownership, shutdown and scratch retirement passed.

Offline sandboxed Chromium checked rendered profile and edit forms in English and Arabic at 390, 768 and 1366 px. All 12 checks passed for direction, Enter, confirmation guidance, Escape and restored focus. CI4 dispatch was tested separately. Next bounded P0 evidence is a fresh sign-in and clinic selection after one local departure on an isolated fixture. Live browser authentication remains unverified.

### Release status

[Role name uniqueness](../app/Database/Migrations/2026-12-20-000001_ScopeRoleNamesToClinic.php) remains pending (separate DB op; global index blocks cross-clinic duplicate names until rollout; rollback refuses conflicts). Never rename existing roles to force it.

### Issue 29 verification

[Historical baseline proof](https://github.com/Bassamalsaqqa/dental-saas/blob/c11a95fe32f973d2d3100ef601ea410a072aa1d1/docs/WORK_PROGRAM.md#issue-29-verification) covers 77 applied definitions, 69 tables, and 37 foreign keys.

### Remaining product evidence

- **BASE-06/07, ENG-05, COM-02, REL-06:** Frequency, competitive timings, portal demand, support terms, and consented migration of records/balances/attachments remain unverified (`git show d10afd1b:docs/WORK_PROGRAM.md#remaining-product-evidence`).
- **DX-02, PERF-09:** Parity required before extracting Finance/Patient/legacy layouts; cache headroom, cron ownership, and concurrent web load remain open.
- **DX-07:** [NotificationCommands](../tests/standalone/NotificationCommands.php) covered 35 subprocess cases; invalid clinic args fail, omission still selects all clinics.
- **Human acceptance:** Observe older Arabic-speaking manager, English speaker, cashier, and clinician on real phones/workstations/printers (shared-phone family, moved visit, partial payment, chart/tooth/surfaces, meds, duplicate/void/refund, activity lookup). Historical journey count: 26/40 verified, 12 in progress, J35 blocked, J40 investigating; 288 views pending acceptance.

## Task index

Only **VERIFIED** counts as complete. Format for VERIFIED/NOT_APPLICABLE: `<40-hex commit> · <evidence link> · <outcome>`. For DEFERRED: `<gate> · <reason> · <re-entry condition>`.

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
|F01|IN_PROGRESS · SEC-02 global POST conversion (`5101d1ce`); remaining GET/HEAD map open.|
|F02|IN_PROGRESS · PERF-02 legacy imports removed (`cf2d4c0c`); full waterfall open.|
|F03|IN_PROGRESS · FIN-06 statement batches (`4de4ea33`); full-history scaling open.|
|F04|IN_PROGRESS · FIN-01 decimal cases and Dec 17 precision decision; preserve historical rates.|
|F05|IN_PROGRESS · SEC-01 CI 4.7.7 (`f3031454`); release compatibility open.|
|F06|IN_PROGRESS · PERF-03 offline shell/icon budgets; remote fonts, full routes and DX-03 open.|
|F07|INVESTIGATING · DX-02 extraction boundaries for Finance, Patient and layouts.|
|F08|IN_PROGRESS · SEC-04 CLI gates/local 404 checks; host rules unresolved.|
|F09|IN_PROGRESS · PERF-08 [release checks](PROJECT_STATE.md#recovery-and-evidence) passed 46 assets/138 URLs; wider cache/old-page compat open.|
|F10|INVESTIGATING · FIN-10–12 gaps in [finance state](FINANCE_CURRENT_STATE.md).|
|F11|IN_PROGRESS · CLN-06/08/10 gaps in [clinical state](CLINICAL_CURRENT_STATE.md).|
|F12|INVESTIGATING · API-03 [app contract](APP_API_CONTRACT.md) and compiled client need supported-consumer evidence.|
|F13|IN_PROGRESS · QA-01/02 scoped manifests; no full-suite inference.|
|F14|BLOCKED · UX-01 consented staff, physical touch and assistive tech open.|
|F15|OPEN · ENG-03 live WhatsApp transport and monitored pilot pending.|
|F16|IN_PROGRESS · PAT-03 matched history and limits in linked evidence.|
|F17|IN_PROGRESS · PERF-05 mixed directory and read parity in linked evidence.|
|F18|IN_PROGRESS · ENG-04 exact phone/shared selection/consent (`c979b3ac`); large-registry cost open.|
|F19|IN_PROGRESS · UX-04/CLN-05 recovery/treatment checks; stock-bearing edit replay open.|
|F20|IN_PROGRESS · PERF-05 detail hydration removed; picker scale/SQL open.|
|F21|IN_PROGRESS · PAT-01/02 registration and shared-phone review on isolated SQL; operator acceptance open.|
|F22|IN_PROGRESS · OPS-01 day list, keyboard, stages, missed-visit return; operator observation pending.|
|F23|IN_PROGRESS · PAT-01 permission loss/competing creates verified; duplicate-request replay open.|
|F24|IN_PROGRESS · ADM-03 tenant backup denial (`be9882f7`).|
|F25|IN_PROGRESS · ADM-03 fallback removal (`be9882f7`); browser/messaging open.|
|F26|IN_PROGRESS · CLN-04 keyboard/32 keys/frozen history/print HTML; clinical validation pending.|
|F27|IN_PROGRESS · SEC-04 local routing diagnostic sweep only.|

## Supplemental index

|IDs|State|Task anchors|Evidence boundary or gap|
|---|---|---|---|
|C01|IN_PROGRESS|BASE-01 BASE-06|Installed/recovery commits verified; historical feedback incomplete.|
|C02|INVESTIGATING|REL-01|[Coordination rules](../AGENTS.md) updated; AGY live invocation unverified.|
|C03|BLOCKED|UX-01|Representative bilingual operator trials outstanding.|
|C04|IN_PROGRESS|FIN-01 FIN-03 FIN-13|Posting/reversal/balances/history/reports/guards passed; combined checkout off.|
|C05|IN_PROGRESS|PERF-01 PERF-02|Paired local records; real hardware/delivery/full timing open.|
|C06|IN_PROGRESS|ENG-03|EN/AR activation/opt-out offline; live channel/pilot unverified.|
|C07|IN_PROGRESS|ENG-06|Linking/intake/quota/recovery/receipts isolated; live delivery gated.|
|C08|IN_PROGRESS|SEC-02 SEC-07|Print/file controls only; full matrix open.|
|C09|IN_PROGRESS|BASE-02|Tree count/delta measured; ownership/retention review incomplete.|
|C10|IN_PROGRESS|REL-03|PR 33 shipped; [release record](PROJECT_STATE.md#recovery-and-evidence). Role-name migration, WhatsApp, combined checkout deferred.|
|C11|IN_PROGRESS|BASE-01|One checkout; temp restore/cookies removed; pins/recovery/evidence retained.|
|C12|IN_PROGRESS|QA-06|Independent release checks passed; full product acceptance open.|
|J01 J02|IN_PROGRESS|SEC-05 ADM-04|Signed-in access/switching slices; reset/isolation matrix incomplete.|
|J03|VERIFIED|OPS-05 OPS-06 COM-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · First no-login doctor, sole room, saved hours, first booking.|
|J04|VERIFIED|OPS-02 OPS-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Room retirement kept history; 4 doctors/rooms parallel.|
|J05|VERIFIED|PAT-01 PAT-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · EN/AR search, shared phone, retained booking (simulated browser saves).|
|J06|VERIFIED|OPS-02 OPS-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · 3 decisions post-slot; reopened calendar matched.|
|J07|VERIFIED|OPS-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Contention/adjacency, 1 winner (stale slot intercepted).|
|J08|VERIFIED|OPS-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Scheduled date vs entry audit distinct; no stale charge/completion.|
|J09|VERIFIED|OPS-04 OPS-10|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Revisions/original evidence survived refusal, replay, reload.|
|J10|VERIFIED|OPS-08 ENG-01|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Cancelled/missed rebooked once; walk-in same-day.|
|J11|VERIFIED|OPS-01 OPS-09|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Stage progression + role boundaries.|
|J12|VERIFIED|OPS-06 SEC-02|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Booking evidence](WORK_PROGRAM.md#booking-evidence) · Suspension kept bookability; departure removed eligibility, kept history.|
|J13|VERIFIED|PAT-03 PAT-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Clinician updated contact without changing history/restricted finance.|
|J14|VERIFIED|CLN-01 CLN-02 CLN-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Booking, draft, signature, correction, hash, bilingual print.|
|J15|VERIFIED|CLN-01 CLN-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Visit-free records required eligible doctor distinct from creator.|
|J16|IN_PROGRESS|CLN-04 PERF-04|Keyboard chart recovery/interruptions passed; orientation, surfaces, physical print open.|
|J17|VERIFIED|CLN-05 CLN-06 CLN-11 INV-03|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Procedure, correction, stock, charge through replay.|
|J18|VERIFIED|CLN-09 ENG-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · Staff consent kept signed content; kiosk under J33.|
|J19|VERIFIED|PAT-06 SEC-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Clinical evidence](WORK_PROGRAM.md#clinical-evidence) · PNG/PDF upload, preview, recovery, private download, tenant refusal.|
|J20|VERIFIED|OPS-09 FIN-04 FIN-13|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · No-charge/seeded checkout; combined flow off.|
|J21|VERIFIED|FIN-01 FIN-02 FIN-03 FIN-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 2 partial receipts, separate accounts, 24.46 ILS remaining.|
|J22|VERIFIED|FIN-03 FIN-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Contention/reversal reconciled; changed retry denied.|
|J23|VERIFIED|FIN-06|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Full/filtered statements agreed across paging, print, CSV.|
|J24|VERIFIED|FIN-07 FIN-08 OPS-07|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · ILS/USD salaries separate from shares.|
|J25|VERIFIED|FIN-07 INV-04|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Stock, bill, cash, supplier, 14 ILS unpaid reconciled.|
|J26|VERIFIED|FIN-09 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 3 dated treasury views matched transfer legs/movements.|
|J27|VERIFIED|INV-01 INV-02 INV-03 INV-04 INV-05|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · Movement balances, expiry, shortages, race, rollback, reorder.|
|J28|VERIFIED|FIN-05 FIN-14|20fb3ff61955ca17d8f8b120abebdd65354d9c2c · [Finance and stock evidence](WORK_PROGRAM.md#finance-and-stock-evidence) · 5 dated figures, currencies, export permission verified.|
|J29 J30 J31|IN_PROGRESS|ADM-01 ADM-03 ADM-05|Role edits, settings, platform entry only.|
|J32|IN_PROGRESS|ENG-03|Synthetic only; live activation separate.|
|J33 J34|IN_PROGRESS|ENG-04 API-01|Kiosk/API boundary checks; client matrix incomplete.|
|J35|BLOCKED|MOB-01|Physical network interruption trial missing.|
|J36|IN_PROGRESS|COM-02|Synthetic patient preview/rejection/reconciliation; provenance/rollback unverified.|
|J37|IN_PROGRESS|BASE-03|Isolated CSV/replay checks; production delivery pending.|
|J38|VERIFIED|REL-01 REL-02 REL-03 QA-05|c2cd99065a58f6697001b4aace9f9a666c82e986 · [Recovery and evidence](PROJECT_STATE.md#recovery-and-evidence) · Dec 21 source release: 10,401 rows, 74/87, protected files, recovery bundle, bilingual pages, 339 asset responses/pass.|
|J39|IN_PROGRESS|PERF-01 PERF-05 PERF-07|Twenty HTML routes, paired patient/stock measurements; save-to-confirm/physical/human open.|
|J40|INVESTIGATING|COM-04|Supported demo and public claims unverified.|
