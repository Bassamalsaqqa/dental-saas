# Studio frontend ownership and component contracts

Use the existing CI4 presentation layer. Preserve tenant permissions, signed records and native evidence. Keep [feature gates](PROJECT_STATE.md) under separate authorization. Render escaped scalars or trusted server partials. Never accept arbitrary raw HTML, execute downloaded markup or scripts, or evaluate dynamic code.

## Foundations and four header jobs

[studio-theme.css](../public/assets/css/studio-theme.css) owns the warm forest/sage palette, neutral and semantic colors, typography including Arabic fonts, line heights and weights, spacing, radius, elevation, focus, motion, layers and grid density. Use its roles for new work. Older skins still contain local spacing. The [versioned Theme Studio](ui-evidence/product-ux/README.md#theme-foundation-not-yet-an-enabled-feature) defaults to [disabled](../app/Config/StudioThemes.php). Keep domain permissions and scope-specific administration checks.

| Header job | Existing owner / input | Deliberate treatment and non-use |
|---|---|---|
| Brand/entry | `layouts/studio_access.php`; existing locale and auth form | Forest introduction, original subdued contour, compact language control; never safety/security claims |
| Operational command | Dashboard `page-title-row`, appointment heading; selected date/actions from server | Date/context and one dominant permitted action; contextual secondary navigation; motif only the existing dashboard heading |
| Patient identity | `patient/show.php`; canonical patient, alerts and header DTO | Clear identity/critical context without decorative pattern; no invented healthy/assessed state |
| Reading/form/money record | `record-heading`, finance record and existing form headings | Quiet reading surface and real record identity; no visual texture behind money, notes or signed evidence |

## Governed primitives and compositions

Use semantic HTML directly for simple controls, EN/AR language keys and logical layout for RTL. Preserve the appropriate direction for phones, passwords and money. The matrix pairs each shadcn pattern with its native owner and acceptance requirements. See [coverage limits](#whole-product-acceptance-state) before claiming parity.

| Pattern | Studio owner or input | Required behavior and limits |
|---|---|---|
| Sidebar / Inset / Trigger | Tenant and platform shells | One permission-filtered list with internal scroll and a responsive sheet. Keep global mode and impersonation conspicuous. Family-wide breakpoint checks remain open. |
| Breadcrumb / Avatar | Context and return presenter, account menu | Link real parent records without duplicating navigation. Name the authenticated identity and scope fully. Never infer privileges. |
| Button / IconButton / Button Group | `.button`, `.icon-button` | Use real links or explicit button/submit types, localized accessible names, visible focus and 44px targets where feasible. Explain disabled actions, show pending state and preserve submitter name/value. CSS grants no authority. |
| Input / Input Group / Field | `.form-field`, `.studio-form`, native password, date, time and file groups | Preserve labels, help, errors, names, required state, defaults, autocomplete and inputmode. Keep long notes in textareas, fields proportionate and complex forms on full pages. Server validation and CSRF govern writes. |
| Password | `components/studio_password_controls.php`, `studio-access.js` | Hide initially and on submit. Keep native label, name, ID, autocomplete, paste and selection. Change the accessible name per field without mixing `aria-pressed`. Keep Show/Hide on one line and rounding independent of LTR input. Leave MFA and consent fields intact. |
| Native Select | Short fixed types, statuses and currencies | Preserve native arrows and keyboard behavior restored in seven skins, required/disabled states, RTL and submitted values. Avoid blanket picker replacements and extra reads. |
| Combobox / Command / PatientLookup | Session `/api/search/patients`, governed appointment lookup and command search | Browse authorized records and search in one keyboard listbox. Use safe DOM, numeric IDs, stale-read cancellation and the canonical select. Preserve session, clinic and permission checks. Never reuse Bearer credentials. See [lookup rules](#overlay-and-lookup-rules). |
| Disclosure / Accordion / Collapsible | Optional narrative and settings fields. Registration `#optionalEnabled` controls `#optionalSection` | Use an unnamed `type=button` with stable ID, `aria-expanded`, focus and Enter/Space. Keep collapsed values. Disclosure never records a preference or medical answer. |
| Switch / Checkbox / Radio | Native preferences and choices | Preserve successful fields, labels and clinical meaning. Historical zero and unassessed values require a separate decision. |
| Tabs / section groups | `studio-patient-sections.js`, `.tab-button` and panel IDs | Wrap one permitted list. Preserve `aria-controls`, `aria-selected`, manual activation, arrows/Home/End within visible tabs, deep links and history. Route links stay navigation. |
| ActionMenu / Popover / Dropdown Menu | `studio-controls.js`, native button and `.workspace-action-menu` popover | Bind once. Anchor labelled secondary actions, dismiss outside or with Escape, and return focus to the visible trigger after closing. Keep critical warnings visible. Limit patient menus to secondary actions. Never create privileges or auto-checkout. |
| Card / Separator / Badge | Semantic surfaces and canonical status data | Space sections by task. Use text with justified colors. Never imply health, payment, income or readiness. Avoid fixed KPI templates and patterns behind clinical or money records. |
| Tooltip / Scroll Area | Accessible hints and bounded native sidebar, grid or panel scrolling | Keep identity, diagnosis and irreversible warnings available without hover. Support keyboard and zoom reflow. Avoid nested long-form viewports. |
| Table / DataTable / MobileRecord | `studio-grid.js` and bounded patient, chart and stock responses | Use fixed desktop tracks and rows, full-value disclosure, native links and actions. Show patient identity records on narrow screens. Keep spatial grids with focusable labelled two-dimensional scroll. |
| Grid lifecycle | `StudioGrid.refresh(root=document)`, `.metrics`, `.dispose()` | Idempotently prepare visible tables without fetching. Queue only affected tables. On disposal disconnect observers and stop pending work. The eight-table fixture measures scoped updates for development only. |
| Filter / pagination | Clinic, finance and clinical producers | Keep native search input stable, version or abort superseded reads and take page identity from the same response. Label stale results and clear denied records. Avoid simulating a full-page SPA. |
| Dialog | Authorized short forms with native lifecycle | Keep footer reachable, validation, pending, success, error, discard and full-page fallback. Preserve action, fields and CSRF. |
| Sheet / Drawer | `app-drawer.js` with explicitly rendered forms | Preserve parent context, logical inline-end or mobile bottom sheet, focus trap, Escape, opener return and queued-open cancellation. Keep long forms deep-linkable. Never execute fetched HTML. |
| Alert Dialog | `StudioDialogs.confirm(message, {title,subject,confirmLabel,destructive})`, `.reason(...)`, `.notice(...)` | Use native dialogs and `textContent`. Name subject and consequence. Cancel and Escape send nothing. Preserve financial bodies, CSRF and existing refund and approval policy. |
| Loading / Skeleton / Empty | `StudioLoading.begin(region,{initial,columns,rows})` → `finish()` | Producers own reads, bounded timeouts and retry. Show inert `aria-hidden` content shapes after 300ms with `aria-busy` and status. Never delay resolved data or simulate navigation, SSR or write progress. Distinguish empty, unknown, denied and transport failure. |
| Form feedback / Alert / Toast | Native submit, [field errors](#field-error-ownership) and server results | Only valid uncancelled submissions enter pending. Preserve successful fields, block duplicates and show success only after confirmation. Associate real errors and keep essential errors and clinical warnings visible. |
| AppointmentRecord / Inspector | `components/workflows/appointment_record.php` with `$visit`, `$stageLabels` and `$returnContext` | Escape actual identity, time, status and resource. Preserve canonical links and context without inferring transitions. Lanes and phone agenda use the same appointments. |
| Date Picker / Calendar | Native ISO date group and `appointment/partials/calendar_runtime.php` | Keep Western digits, locale/RTL spacing, actual hours, availability, gates, event mapping, details and booking. FullCalendar v5 list events need real anchors and modifier/keyboard support. Below 680px of calendar width default to `listDay` and retain the grid on wider layouts. |
| Charts / clinical chart frame | Finance or operational data and native patient clinical partial | Use real series and text or table equivalents where appropriate. Only adapt the clinical frame. Preserve SVG, paint, algorithms, snapshot fields and runtime. The historical preview mismatch requires separate review. |
| FinanceDecision / finance modal | `studio-finance-controls.js`, `finance/partials/modal_*` | Keep permission checks outside partials, numeric payment ID validation, enumerated bindings, explicit reason and record, exact fields and handlers. No inline evaluation, HTML injection, recalculation or new settlement power. |
| Contract builder | `studio-contract-builder.js` with four safely encoded inert JSON values | Retain the byte-preserved draft algorithm and allowlisted bindings. Leave signatures, print and storage intact. The item-sync finding limited draft preservation certification. |

## Source ownership and extraction limits

The following counts and parity checks describe the original extraction.

- Patient: nine `workspace_*.php` panels plus named field/history/clinical-presentation runtimes. Scope-preserving includes intentionally retain the original local DTO/permission variables. `patient/show.php`: 3891 to1257 lines. Two clinical/history scripts remain server-parameterized and unchanged; this is an incremental decomposition, **not fully externalized clinical logic**.
- Finance: payment/refund/provider-modal partials, field widgets and record runtime; explicit action bindings in a scoped asset. `finance/show.php`:2059 to990 lines. Money mutation functions/field payloads are retained; the record runtime is still PHP-parameterized.
- Agreements: original chart paint CSS separated from the existing builder layout asset, unchanged algorithm moved to an external file and four values carried as inert JSON. `contracts/create.php`:1560 to386 lines. No signed document, clinical charge or accounting behavior change.
- Calendar: existing server configuration stays in `calendar.php` (586 to133 lines), calendar behavior is isolated in `calendar_runtime.php`. It remains a PHP-parameterized runtime; no alternate framework or bundler. Optional scheduling stays OFF.
- Shared: duplicate byte-identical patient/finance CSRF presenter consolidated into one `studio_csrf_runtime.php`. Native intake initializer is a guarded external module. Main-file line reduction means separation of ownership, not deletion of functionality or a smaller total repository.
- Source parity checks expand the includes and compare all original successful name attributes: patient24, finance30, contract17; calendar0. Original native clinical/history scripts and contract builder algorithm remain exact. Enumerated inline handlers removed: finance19, contract10, calendar1, patient navigation13. Seven patient inline handlers remain around preserved clinical/evidence-related behavior; do not claim zero legacy source or expand into clinical fixes to improve a count.

## State ownership

`not requested -> initial loading -> populated | empty | denied | error`; `populated -> refreshing (labelled stale) -> refreshed | transient error with previous records | denied-cleared`. Forms keep existing validating/submitting/server-result contracts. Abort/version guards apply only to reads; do not cancel a financial mutation and infer that the server rolled it back. Shared helper makes shapes; producer owns records, tokens, errors and retry. A permissions change clears links/records before presenting denied feedback.

## Separate clinical-intake decision, not implemented

Explicit Unassessed / No / Yes answers require clinical Owner approval of wording, workflow and historical interpretation. Preserve original records. Never relabel or backfill unchecked or hidden zeros as assessed negatives or unknowns without evidence. Define provenance, required answers, audit history, versioning and display of older entries before changing policy. The original disclosure change preserved medical values, validation and stored defaults.

## Third-party ownership

The patient registry uses native server pagination in studio-directory.js. Calendar retains FullCalendar5.11.3 and locales. No dependency version/install changed. CDN availability, absent local fallback and lack of integrity attributes remain explicit operational/security follow-ups; graceful frontend error handling is not proof of offline operation or complete supply-chain certification. Do not conflate current upstream versions with an authorized upgrade. No Mobbin/Figma service was connected or represented as used; browser screenshots, installed frontend skills and publicly available primary design guidance were used.

## Acceptance evidence and remaining gates

The [modularization gallery and test matrix](ui-evidence/modular/README.md) recorded a draft review. It preserved role, tenant and CSRF checks and earlier backend evidence. It did not certify physical screen readers, touch hardware, password-manager extensions, native zoom or new clinical and finance writes. Owner visual acceptance and independent review of the exact revision were separate gates. That review involved no production access, migrations, source integration or deployment.

## Current workflow continuity slice

Patient Care/History tabs own presentation state, while the native patient runtime still owns clinical/filter facts. `studio-patient-sections.js` synchronizes only explicit same-patient return targets, designated quick forms and existing row navigation. Cross-origin targets and unrelated return destinations are retained unchanged. It does not rewrite clinical or money values.

Examination optional narrative fields now use a native disclosure button, not a persisted on/off switch. Hidden content remains in the form and entered values survive collapse. Medical assessment storage and positive-alert policy remain unchanged. Visit links distinguish opening an existing examination (`view`) from creating one (`create`), without granting either permission.

Inventory usage-history remains clinic-wide: the existing producer does not consume an item-ID filter. Its item-detail link is labeled honestly and preserves a local return to the item. Item-filtered history is a separately scoped backend follow-up, not simulated by frontend filtering. [Focused evidence](ui-evidence/product-ux/workflow-continuity.json).

## Shared compact scale and contextual creation

`studio-scale.css` owns the safe screen-only default. Route styles consume `--studio-font-*` roles with original pixel fallbacks; `StudioThemeCatalog` produces the same declaration map and enumerated Compact/Comfortable variants. Larger text expands row height, and mobile native inputs retain16px minimum to avoid focus zoom. No body transform or browser zoom is used. Print documents and diagnostic chart rendering remain excluded. Platform reads only platform layout declarations and never tenant colors. Theme feature remains defaultOFF until separately reviewed schema/activation.

`studio-create-dialog.js` matches registration and booking triggers, runs native validation and submits to the existing CSRF-protected JSON endpoints. Keep dirty discard and recovery, confirmed record IDs, no automatic retry after uncertain transport, focus restoration and full-page fallback. Load availability on open. Directory refresh preserves list context. The dayboard offers schedule refresh and the calendar refetches its established source. Complex initial stock, clinical and signing tasks retain full pages. [Rollout evidence](ui-evidence/product-ux/compact-rollout.json).

## Native component rollout ownership

`studio-controls.css` owns native switch/checkbox/radio/focus/disabled appearance. Switches retain successful checkbox values and persisted-preference semantics; permission sets and working-day multi-selection stay checkboxes.

`studio_native_create_dialog.php` and `studio-native-create.js` own fixed, application-selected form presentation, keyboard focus, dirty state, explicit discard, native validation/redirect recovery and full-page fallback. The finance dialog mounts one inert canonical form template at a time. Existing calculator, patient picker and provider presenter initializers are idempotent and scoped; no arbitrary HTML fetching or script execution is used. Hidden business payloads participate in dirty detection. Clinically complex and multi-step provisioning workflows remain full pages.

`studio-provider-allocations.js` extracts the original presenter body without changing monetary preview logic. Source equivalence is independently checked after PHP JSON/date configuration substitution. Durable accounting authority remains in existing services/controllers. Create rejection responses use plain session error arrays instead of nonserializable validator objects. These bounded response changes are explicit source exceptions, not a claim that all controllers are unchanged.

[Current actual gallery and coverage limits](ui-evidence/product-ux/component-gallery.html).

## Compact native control ownership (2026-10-29)

`studio-controls.js` owns dynamically mounted native date groups, button/popover row menus and explicitly marked icon actions. It performs no data requests or business mutations; initialization is idempotent and batched. Menus preserve native links/buttons, Escape, keyboard movement, focus return and RTL positioning. `studio-create-dialog.css` owns sizing and nested section spacing; native runtime owns pending/dirty/confirmed-success lifecycles. Finance's outer submit remains associated with the existing canonical form. Selected-patient identity and clear controls update that same canonical select; no parallel patient state or additional query is introduced.

[Actual changed component evidence and limitations](ui-evidence/product-ux/component-craft.json). Source-only preservation is relative tobc7; the broader branch still includes its explicitly documented theme and create-response exceptions. Kiosk touch/PIN controls and legal/native chart evidence are intentional separate surfaces, not compact CRUD dialogs.

## Settings and ledger-first finance refinement

[Current actual gallery](ui-evidence/product-ux/controls-gallery.html) and [scoped receipt](ui-evidence/product-ux/settings-finance-controls.json) cover integrated icon password controls, native time input groups, native file-selector styling, equal-height patient toolbar controls, balanced booking fields and full-width finance ledger. Existing canonical totals were moved above the ledger, without changing their producers/calculations. Action routes, fields, CSRF and permission checks remain unchanged.24 initial read-only cases,8 settled-state confirmations and14 tenant-dialog interaction cases pass; no writes. Native OS pickers remain intentional. Existing independent acceptance/recovery/release gates remain open.

## Current shadcn architecture contract (Owner directive 2026-10-29)

The previous **inspiration-only** direction is superseded. The UI vocabulary now follows the official [component catalog](https://ui.shadcn.com/docs/components), [blocks](https://ui.shadcn.com/blocks), [semantic theming](https://ui.shadcn.com/docs/theming) and [RTL guidance](https://ui.shadcn.com/docs/rtl). The chosen architecture is an **owned CI4/PHP/JavaScript port**, not the official React component package. No React island or SPA is necessary for the existing server-owned tasks; introducing one would duplicate state/CSRF/focus lifecycles and add a build/deployment dependency without a demonstrated benefit. No framework/dependency installation or blind Tailwind rebuild is permitted. Existing domain services remain the only business truth.

Parity means actual comparable composition, states, keyboard/focus, density, responsive direction and server-contract preservation; a renamed CSS class is not acceptance. Existing owned components are reused where they already satisfy those contracts. The CSV [screen/persona reconciliation matrix](UI_SHADCN_SCREEN_MATRIX.csv) starts with263 tracked view entries and97 statically controller-rendered templates. These are **source inventory counts, not97 accepted screens**; dynamic views, partials and intentional print/clinical exceptions stay explicitly classified until routed evidence exists.

### Single token authority

`studio-theme.css` aliases shadcn semantic vocabulary to the existing validated palette. `background/foreground` resolve canvas/ink; `card` and `popover` resolve reading surface/ink; `primary` resolves action/on-action; `secondary` resolves strong surface/ink; `muted` resolves tonal/muted ink; `accent` resolves selected-soft/on-selected; `destructive` resolves danger/on-action; border/input/ring resolve line/control-border/focus. Sidebar roles resolve existing frame/selection roles. Chart roles are aliases for actual existing factual-series presentation, not permission to invent charts or recolor diagnostic findings. There is no independent editable palette and no arbitrary request-selected CSS role. Existing theme normalization/type constraints remain authoritative. Print/native chart/signed evidence remain separate.

### Component parity and ownership matrix

The [component matrix](#governed-primitives-and-compositions) lists the native owner and required states for each pattern. The [screen matrix](UI_SHADCN_SCREEN_MATRIX.csv) tracks route coverage separately.

### Overlay and lookup rules

Short single-intent actions use Dialog. Bounded record-context editing uses Sheet/Drawer when it benefits from the visible parent. Signing, structured clinical work, reconciliation, role matrices and provisioning retain a full page when complexity warrants it. Converting every create link into a popup is not the goal. Retain canonical deep links and return context.

The Studio patient picker keeps the original select, name, ID and submitted option. Only a positive ID returned by the server can identify a patient. Show the patient code to distinguish shared names and phones. Editing the search clears the old selection. Cancel superseded requests, ignore stale responses and clear protected choices after session or permission loss. Escape closes the lookup first and restores a previous confirmed selection. Keep focus inside the native dialog. Local supplier and treatment lists use the same control with the existing options.

### Whole-product acceptance state

P0 migration/source correction, component port, route-family implementation and end-to-end operational acceptance are independent commit/evidence streams. Do not relabel inventory rows COMPLETE because a shell CSS rule applies. The full conversion/overhaul remains deferred by the Owner. Historical conversion coverage does not certify new changes. Physical AT, native 200/400% zoom, full contrast/CSP/print and broader native journeys remain unverified beyond the bounded acceptance below; they are not a restarted overhaul campaign. Theme Studio persistence remains OFF.

[PRODUCT.md](../PRODUCT.md) owns shared interaction requirements. See [installed state](PROJECT_STATE.md) and [workflow verification](WORK_PROGRAM.md#issue-29-verification) for actual coverage. Historical galleries are retained as evidence.

### Field error ownership

The shared Field port binds server error summary links to the canonical controls in that form, exposes aria-invalid and aria-describedby, opens containing disclosures and focuses the actual Combobox input when applicable. It does not add validation policy. Actual rejected expense POSTs in EN/AR certify error associations without financial inserts. Picker action labels come from escaped Studio locale keys, with a corruption regression; no Arabic literals are duplicated in JavaScript.

### Finance Dialog port

Payment, refund and allocation-payment forms now use native modal dialogs with source-associated labels and descriptions. Native modality owns inert background/focus containment; the prior observer/automatic-label shim is removed. Each dialog owns its opener; Escape in a nested action notice retains its parent. Short settlement forms use a640px maximum panel and canonical field-height tokens; long mobile content scrolls naturally. Existing FormData, CSRF, payment/refund/provider endpoints and calculations remain unchanged. Actual successful5ILS payment/refund forms were verified on the owned invoice after conversion;24 read-only EN/AR viewport cases include provider labels and focus, not provider payout persistence.

Provider persistence addendum: on the same authentic-schema owned fixture, a new100ILS invoice with explicit10ILS fixed guest allocation and2ILS payout produced one provider-payment row and8ILS outstanding, without creating a patient receipt. Viewer, foreign-clinic and missing-CSRF direct POSTs were denied with ledger unchanged. This supersedes the earlier read-only-only provider limit for this particular new allocation, not every payout scenario. [Scoped receipt](ui-evidence/product-ux/provider-workflow.json).

### Review5697042630 interaction contract (current)

Finance tasks have explicit idle/pending/confirmed/rejected/unconfirmed/denied behavior. Untouched forms close normally; dirty forms use Keep Editing/Discard with safe focus restoration and canonical resets. Native browser leave protection covers dirty, pending and unconfirmed tasks. Pending controls cannot generate a second request. A timeout/transport/HTTP/parse ambiguity keeps submit locked and focuses an explicit read-only recorded-history link; reconnect never retries money. This is UI protection, not fabricated server idempotency. Only a recognized application rejection restores editing. Canonical FormData is captured before disabling controls. Existing payment/refund/provider writers remain unchanged.

Payment/refund context uses tenant-scoped patient/transaction identifiers, canonical paid/outstanding facts and the same refund-capacity authority in nonlocking display mode. An unreconciled legacy capacity is unavailable, not zero or inferred cash. Save handlers retain their existing locks and revalidation. A bounded body scrolls beneath header and above the persistent action footer; same-currency FX fields remain posted and readonly, merely undisplayed. The external task module owns lifecycle while existing finance handlers own all money rules.

Single-patient Combobox uses one selected-value surface with Clear, genuine server-returned IDs, visible selected option, wrapped long result labels, logical RTL anchoring and visual-viewport bounds. Nine action backgrounds use the on-action token. All five palette pairs and the tested finance button exceeded 4.5:1. [Exact scope and before/after gallery](ui-evidence/product-ux/review-5697042630.json). This is not full theme or product acceptance.

### Financial tasks across workspaces

The financial task assets and styles now have one owner, used by record Dialogs, staff profile payments and payout/payable Sheets. Existing role updates remain separate. Staff allocation tables use a logical-end pinned row menu within fixed-height rows; min-content sizing cannot force the table container beyond its workspace. Canonical row facts populate provider/transaction/patient/share/paid/due context; no client compensation math is added. Payable headings identify vendor transactions and use existing category translations. Context metrics and sticky actions remain readable on narrow screens.

Shared tasks use the current server-refreshed CSRF meta token and existing runtime. Successful form values are captured before locking editing and adjacent mutation buttons. A pending or unconfirmed task cannot transition to another financial action. A dirty partial draft must be discarded explicitly before the existing Mark Fully Paid confirmation. Confirmed drawer payments navigate to their exact record with a return link; ordinary record/staff saves reload without creating duplicate history entries. Confirmed pages restored from browser cache refresh read-only. No server idempotency or cross-tab exactly-once guarantee is claimed. [Family receipt](ui-evidence/product-ux/financial-task-family.json).

### Reception create recovery

Registration and booking retain the same canonical forms and endpoints. Successful controls are captured before pending fields freeze. Recognized validation restores the original disabled states and entered values. Unconfirmed or denied results cannot be reset through Escape, discard or full-page fallback; the focused registry/schedule link provides explicit read-only recovery, retaining the appointment date. Unknown results keep browser leave protection. This is page lifecycle protection, not a new server idempotency guarantee. Actual lost-response patient and booking commits each produced exactly one owned record; original583 rows remain unchanged. [Scoped receipt](ui-evidence/product-ux/reception-task-recovery.json).

### Semantic role migration

`--muted` is exclusively the shadcn-aligned surface role. Reading text uses `--muted-foreground`; legacy text aliases must not shadow either role.41 older text declarations across shell/care/directory/forms/stock/records now consume the foreground. Generic form paragraphs have low specificity so explicit error/warning/information roles remain authoritative.85 focused token checks cover32 aliases and52 stylesheet consumers; actual110 rendered samples across8workspaces/five browser-injected palettes passed4.5:1. This is not whole-product or physicalAT certification. [Matched before/after evidence](ui-evidence/product-ux/semantic-consumer-correction.json).

Supplier-statement addendum: payment and existing Mark Fully Paid confirmations use the shared financial-task owner. Both carry verified vendor/transaction/amount/paid/due context, bounded body/actions, dirty protection and locked unknown outcomes. Finance/history links preserve the supplier return context. Current clinic-local date replaces the former server-date display default; no accounting calculations change. Stock usage/quantity/cost preview remains byte-identical. [Actual SQL and blocked full-payment transport scope](ui-evidence/product-ux/supplier-task-recovery.json).

### Review5700597599 follow-through

History handoff exempts only the current task's pinned same-origin exact finance record during a trusted user navigation. It never unlocks or reclassifies an uncertain mutation; unrelated dirty/pending tasks remain protected. Payable reading hierarchy belongs to studio-money.css for every view-authorized role; financial task mutation assets remain edit-scoped. Native secondary details preserve all supporting facts/help and keyboard access. Actual supplier full settlement is repeat-safe in the tested stale-session scenario, but partial-payment duplicate intent is not server-identifiable. [Current acceptance and required separate backend scope](ui-evidence/product-ux/README.md). Do not advertise whole-program approval or server idempotency.

## Core Journey Contracts

These are design and acceptance contracts governing user flows across the native application. Each action must pass canonical route permissions/features and preserve canonical entity IDs and return context. Disabled or missing capabilities remain explicitly explained and unavailable.

| Journey / Entry | Required Facts / Next Permitted Action | Success / Cancel / Failure Authority |
|---|---|---|
| Intake: search or patient/create | Explicit identity/duplicate check; retain unassessed warning; register then choose book or open profile | Existing patient controller validation; real return target; no inferred clinical negative. |
| Reception: dayboard/calendar | Actual appointment/provider/stage; patient peek then supported arrival/handoff | Existing transitions/conflicts; preserve selected day/filter; no invented availability. |
| Clinical: patient/visit/examination | Real patient alerts/encounter/chart; draft then explicit review/sign | Existing examination governance; signed notes immutable; failure retains input and truthful durable state. |
| Plan: clinical finding/contracts | Suggestions distinct from persisted priced items; explicit edits/removals | Existing draft revision/locking; signed evidence preserved; no auto-charges. |
| Checkout: appointment review | Canonical clinical work/charge/invoice/currency facts | Existing gated checkout/settlement only; never automate money or acknowledgments. |
| Finance: ledger/detail/payout | Source invoice/payment/money trail; allowed record/refund/payout | Existing server calculations; retain list filters/record context; no false 0 balance. |
| Inventory: item/movement/reorder | Authoritative quantity/batch/expiry; permitted explicit movement | Existing stock services; reason/audit; no fake supplier payable integration. |
| Team: users/providers/settings | Canonical membership/provider identity/hours | Existing RBAC/doctor contracts; do not activate dynamic scheduling. |
| Platform: gateway/clinic inspector | Genuine global role; explicit enter/impersonate/exit | Existing CSRF POST/session/audit; unoverrideable banner; clinic-switch differs from exiting impersonation. |
| Exceptions | Denied/stale/empty/session expired/missing record facts | Honest reason and existing retry/safe exit; no forged success or placeholder actions. |
