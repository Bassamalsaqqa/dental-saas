# Project state

December 30, 2026. DENTA+ reopened at 09:48:58 UTC. Public and authenticated checks passed. Product decisions: [PRODUCT.md](../PRODUCT.md). Open work: [WORK_PROGRAM](WORK_PROGRAM.md). Procedures: [OPERATIONS_RUNBOOK](OPERATIONS_RUNBOOK.md). Full release chronology: `git show cb6d572d:docs/PROJECT_STATE.md`.

## GitHub and production

| Item | Verified state |
| --- | --- |
| GitHub | [Bassamalsaqqa/dental-saas](https://github.com/Bassamalsaqqa/dental-saas), default branch `main`. |
| Installed source | [PR 51](https://github.com/Bassamalsaqqa/dental-saas/pull/51) at `9f0c5d55fa75829ff45758432c6634e42fcc08ca`, tree `f189afee2f63acb88eeea96b276a3bf4a6e5ced5`. Exact reviewed tree, parents `c60bd94a` and `144d677b`. |
| [Hostinger](https://denta.palsync.net) | **Open.** Root redirected to the login page (200). Preserve historical tracking, root rewrite overlay and enrolled demo revocation policy. |
| Runtime | PHP CLI 8.3.38, MariaDB 12.3.4. **75 tables / 88 migrations** (`2026-12-22-000001_LinkStandaloneReceipts` applied, batch 66; all unapplied migrations deferred). |
| Feature flags | ON: `linkedScheduleAmendments`, `employeeSalaryPayees`, `financecheckout.receiptLinksEnabled`. OFF: `manualAppointmentContacts`, `financecheckout.enabled`, `invoicecorrections.enabled`, theme persistence, outbound WhatsApp. All clinics use clinic hours, qualified doctors and named rooms. |

Compare future releases against the **installed commit**. Preserve archive/production tags and [PR 30](https://github.com/Bassamalsaqqa/dental-saas/pull/30) dual history (`a931d48c` matches `0935a8ce`).

<a id="installed-implementation-at-5b69670e"></a>

## Installed implementation

- [Studio](UI_STUDIO_COMPONENTS.md): booking/payment first, patient codes in search, short-lived history-return refs.
- [Scheduling](SaaS/DOCTOR_SCHEDULING_CONTRACT.md): clinic hours, qualified doctors, named rooms; 15-min booking draft preservation; linked amendments keep original evidence; reconcile uncertain saves before retry.
- [Clinical](CLINICAL_CURRENT_STATE.md): treating doctor distinct from creator/signer/payee; prior exam narrative survives answer changes; staff/kiosk consent reject blank signatures.
- [Finance](FINANCE_CURRENT_STATE.md) & [Stock](WORK_PROGRAM.md#finance-and-stock-evidence): dated receipts drive balances; 5 owner totals/reports/exports separated; salaries need explicit employee links; stock receipt does not pay supplier.
- [Messaging](WHATSAPP_CURRENT_STATE.md): settings separate from delivery; live staff WhatsApp stays disabled.

## Recovery and evidence

### December 30 Studio release and recovery

[PR 50](https://github.com/Bassamalsaqqa/dental-saas/pull/50) installed the Studio redesign under maintenance. PR 51 added account-scoped authentication revocation. The controlled forward update preserved production data, configuration and feature state. No migration or production database restore took place. Maintenance lasted 8,300 seconds. Both checkpoints, separate keys, incident records and private controller journals remain required evidence.

All 75 table fingerprints reconciled with the authorized demo login, including 16 financial comparisons. All 88 migration records matched. The public checks covered 24 authenticated page responses, English and Arabic with RTL, locale restoration, logout, access denial, API JSON 401, three retired paths and 154 asset comparisons. [Incident report](release/2026-12-30-recovery.md) records the separate expiry review and two unattributed public session additions. No future release may remove the revocation reader or its private policy.

### December 29 expense release 1fe66fe6

Source-only upgrade from `87a5c862` after a fresh encrypted off-host backup and isolated restore. Maintenance ran 10:11:41–10:14:33 UTC (172 seconds). All 23 runtime PHP files passed PHP 8.3.38 lint. Under maintenance, 75 table fingerprints matched. All 16 financial digests, closing balances, historical currency evidence, protected files, uploads and runtime settings were preserved. No migrations or activations. Temporary currency review policy remained absent.

All 20 authenticated English and Arabic demo checks passed. Production checks covered forms and reports without submitting corrections. [Synthetic journeys](ui-evidence/expense-correction/README.md) cover confirmation, cancellation, reversal and history. Login and session effects were accounted for. A subsequent read-only administration visit added one audit row with prior history intact.

**Recovery boundary.** Before any source reversal recheck for posted corrections. After the first correction, suspend submissions and fix forward. Older readers can count correction voids as refunds. Match production MariaDB UTC on restores before comparing historical currency evidence. Mixed TIMESTAMP and DATETIME comparisons can change eligibility under other session time zones. Clinic-local audit timestamps need separate validation before cross-zone use.

### December 29 header release 87a5c862

The shared Studio stylesheet was the only runtime change. Maintenance ran from 05:27:39 to 05:30:05 UTC (146 seconds). The fresh encrypted backup passed isolated restoration. All 75 database fingerprints and protected non-session files matched the post-login checkpoint after verification. Both assets, 14 authenticated English and Arabic demo checks, logout, the JSON 401 response and retired routes passed. No migration, feature activation or financial posting was part of this release.

### December 29 review release 738c7cd7

- Four runtime PHP files changed. Maintenance ran from 05:03:28 to 05:05:54 UTC (146 seconds). No migration, provider activation or automatic financial posting occurred.
- The encrypted off-host checkpoint passed isolated restoration. All 75 table fingerprints, 16 financial digests, protected storage and 24 installed-versus-candidate comparisons matched. The authorized demo login updated its login time and sessions. The post-logout check matched the checkpoint for every table and non-session file.
- Both Studio assets, 14 authenticated Arabic and English checks, RTL, logout, JSON 401 and retired route checks passed. The signed-in clinic manager or a validated platform visit must separately confirm any approved evidence. Preserve private records outside this repository.

### December 28 sidebar release e9219329

- The desktop sidebar now uses dark Studio frame colors and starts below the visible full-width header. It clears the security banner and platform session notices in both directions. Compact navigation and the phone dock remain available.
- The only runtime changes since `86013e25` are Studio CSS and navigation JavaScript. Maintenance ran 19:12:50–19:18:44 UTC (354 seconds). The encrypted off-host backup passed isolated restoration. All 75 table fingerprints matched the post-login checkpoint, and protected configuration and non-session files remained unchanged. The release preserved the schema, 88 migration records and feature settings.
- A stale stylesheet required a DENTA-only CDN purge. Both assets then passed bare and versioned checks. All 14 authenticated EN/AR demo page checks, logout, API JSON 401 and retired route checks passed after reopening. Normal session expiry and the demo login rotation were reconciled separately. [Recovery rules](OPERATIONS_RUNBOOK.md#pr-42-source-recovery) apply from reopening.

### December 28 release 86013e25

- The source-only update from `a9f99281` changed 278 paths, including 132 runtime files. Maintenance lasted 174 seconds, 18:37:11–18:40:05 UTC. The encrypted off-host backup passed isolated restoration. Both source versions agreed on all 24 measured comparisons. The release preserved configuration, migration history, feature flags and protected storage.
- The authorized demo login changed its last-login timestamp and created sessions. All 75 table fingerprints matched the post-login checkpoint under maintenance and again after logout. The English and Arabic profile checks restored the original locale. After reopening, appointments, patients, finance, payment entry, reports, users and roles returned authenticated pages with the expected language and direction in both locales. These were read checks. No live booking or financial transaction was submitted.
- Five stale asset responses required a DENTA-only CDN purge. All 20 assets matched at bare and versioned URLs. The unauthenticated API returned JSON 401, retired paths remained unavailable and logout revoked demo access. [Recovery rules](OPERATIONS_RUNBOOK.md#pr-40-source-recovery) apply from reopening.

### December 27 release a9f99281

- Source-only update from `beb41075`. Maintenance ran 21:24:51–21:30:31 UTC (340 seconds). The encrypted checkpoint passed isolated restoration. All 75 tables, schema, migration history, durable files and protected configuration matched across deployment. Feature settings stayed unchanged.
- Record checks ran on the isolated copy. Live authenticated checks were limited to the approved demo profile in English and Arabic (RTL). The original locale was restored and maintenance access revoked. After a site-specific CDN purge, 50 assets matched at bare and versioned URLs. Retired scripts were inaccessible. HTTPS and unauthenticated API denial passed after reopening.
- [Recovery constraints](OPERATIONS_RUNBOOK.md#pr-38-source-recovery) apply from reopening. Documentation updates on main do not change the installed version.

### December 26 release beb41075

- Maintenance ran 14:12:38–14:16:41 UTC (243 seconds). The update from `9a69a87c` ran no migrations and changed no feature flags. Encrypted backup restore checks passed. All 75 tables and protected files matched.
- Authenticated checks used only the demo profile. English and Arabic passed, including RTL. The original locale was restored and maintenance access revoked. After a CDN purge limited to DENTA+, all 18 assets matched at both bare and versioned URLs.
- After reopening, the unauthenticated API returned JSON `401`, three retired paths denied access, and logout and subsequent access denial passed. These checks did not exercise live financial transactions or establish human acceptance. See [recovery](OPERATIONS_RUNBOOK.md#pr-37-source-recovery) and [remaining checks](WORK_PROGRAM.md#remaining-payment-evidence).

### December 25 release 9a69a87c

[PR 35](https://github.com/Bassamalsaqqa/dental-saas/pull/35) at `9a69a87c2ca3384253c22ac3b5c7ec48ba4ed522`, tree `db5f3e4b69497177b74c9df678a019c95e3cc249` (identical to `214fab38`). Base `c2cd99065a58f6697001b4aace9f9a666c82e986` / `47a41725c634d3a6e4375b0c5e89341861b421f0`. Guard pin `0eed4a0911c2b59d9c1acbcd46d01442bf404eb8` / `c9bb41dd07bdf3afa07dc9b2ad863de7fdf31e16`.

- **Source & checkpoint:** 262 paths vs `c2cd9906` (180 M, 82 A, 0 D; 201 PHP files; lint passed per release prep). Off-host encrypted backup `denta-checkpoint-20261225T073343Z` (started `07:32:36Z`, separate key custody) passed socket-only MariaDB 12.3.4 restore (74 tables, 87 migrations, 10,463 rows, digests, durable files) and teardown. Zero pre-maintenance drift.
- **Cutover:** Maintenance 503 verified (incl. POST probe). Applied at `08:18:50Z` (flags OFF, no separate pre-DDL gated `postflight.json`). Ran only `LinkStandaloneReceipts` (`74→75`, `87→88`, `batch=66`, `0` link rows, `compatibleDefinition()` true, 11 deferred absent). Gated `off` check (`08:19:01Z`) passed before enabling lowercase `financecheckout.receiptLinksEnabled = true` (`08:21:21Z`, `.env` `1,844→1,845` B, `0600`, `exact_single_line_diff: true`; other flags OFF; `GMT`/`;` operator fixes recorded privately; `37/37` offline rehearsal reported). Gated `on` passed (`08:21:35Z`), reopened `08:23:26Z`, gate revoked, `public/index.php` restored (`0644`).
- **Verification (zero live financial POSTs):** Post-reopen ungated `on` (`08:23:41Z`, recorded `08:25:05Z`). 17 EN/AR routes passed before and after reopen; restricted legacy payment default & `?correct=1` showed `#receipt-links`, no `writesDisabled`, expected restricted notice, no write form; `/finance#refund-source` showed `linkRefund`; legacy refund redirected `303`; unauth API returned JSON `401`; 6 retired paths returned `404`; 93/93 CDN asset variants matched (no purge); `/activity-log/api` returned JSON `200` `success: false` (`302` HTML); `/finance/{transfers,payables,payouts}` and `context-provider-split.js` passed; single-location timings `/dashboard` `625.7 ms`, `/finance` `563.8 ms` (`64/64` independent postflight reported); 18 Chromium renders (`1366`, `390`, `320@200%`) had 0 errors/5xx/overflows; `ar` restored and CSRF logout verified (`303`→`302`).
- **Preservation & cleanup:** `08:29:36Z` custody receipt confirmed 75/88, 10,464 rows (`+1` migration row), `0` link rows/`0` receipt activity, exact baseline digests, intact protected files (private hashes). Durable storage digests (`48` uploads `24,856,822` B, `2` contract-signing, `4` recovery) matched backup at closeout. Redacted private archive manifests verified (`4/4`, `3/3`, `3/3`, `20/20`). Pre-DDL vault object `3b0b011dce7fac6abe943d8be20be6dcef0bb4b3` is evidence only; [post-DDL recovery](OPERATIONS_RUNBOOK.md#pr-35-source-recovery) pauses writes and fixes forward. Cleanup reclaimed net `2.16 GiB` (reported), removed merged PR 33/34 branches (local+`origin`), and retained active PR 35 worktree, two local candidate/recovery branches, and pinned MariaDB 12.3.4 runtime.
- **Open limits:** No live receipt-link POST exercised; PR #35 P2 full-name refund search (workaround: surname/receipt #); global `PROCESS` visibility; physical devices/printers; midnight/period close; operator `/activity-log` HTML (`302`); single-location timing; 1 unexpired eligible legacy API token (`0` active in 30d).

### Historical releases

| Release | Date | Schema | Recovery ref (evidence only after reopen) | Detail |
| --- | --- | --- | --- | --- |
| `c2cd9906` (PR 33) | Dec 21 | 74/87 | `refs/recovery/c2cd9906` (`bbaf2ac4`), prior tree `5b98ed41` (Hostinger-only backup exception expired) | [Runbook](OPERATIONS_RUNBOOK.md#pr-33-source-recovery) · `git show cb6d572d:docs/PROJECT_STATE.md` |
| `d10afd1b` (PR 32) | Dec 19 | 74/87 | `refs/recovery/d10afd1b` (`d3ff89d8`), prior tree `eaee996c` | [Runbook](OPERATIONS_RUNBOOK.md#pr-32-source-recovery) · `git show cb6d572d:docs/PROJECT_STATE.md` |
| `ef936f02` / `5b69670e` | Dec 19 | 74/87 | `refs/recovery/ef936f02` / `refs/recovery/5b69670e` | `git show d10afd1b:docs/PROJECT_STATE.md#recovery-and-evidence` |

Future releases require separate authorization and a fresh verified off-host checkpoint.
