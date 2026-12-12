# Studio frontend ownership and component contracts

This catalog governs existing CI4 presentation. It is not a second UI framework, a new application API or a claim that every legacy inline script is gone. Production-derived release, tenant/RBAC authority and signed/native evidence remain protected. All optional features stay OFF. Components render escaped scalar data or use the established trusted server partial contract; do not introduce arbitrary raw-HTML slots, downloaded HTML/script execution or dynamic evaluation.

## Foundations and four header jobs

`public/assets/css/studio-theme.css` owns brand/neutral/semantic colors and now names type, Arabic font, line-height/weight, spacing, radius, elevation, focus, motion, layer and grid-density roles. New components consume these roles. Existing route skins adopt them incrementally; scattered historical spacing values are not falsely described as fully consolidated. Warm forest/sage remains the accepted direction. The later development-only Theme Studio adds versioned safe theme configuration behind `StudioThemes.enabled=false`; see `STUDIO_UX_THEME_PROGRAM.md`. Existing domain permissions are reused, with scope-specific administration checks; no new production grants.

| Header job | Existing owner / input | Deliberate treatment and non-use |
|---|---|---|
| Brand/entry | `layouts/studio_access.php`; existing locale and auth form | Forest introduction, original subdued contour, compact language control; never safety/security claims |
| Operational command | Dashboard `page-title-row`, appointment heading; selected date/actions from server | Date/context and one dominant permitted action; contextual secondary navigation; motif only the existing dashboard heading |
| Patient identity | `patient/show.php`; canonical patient, alerts and header DTO | Clear identity/critical context without decorative pattern; no invented healthy/assessed state |
| Reading/form/money record | `record-heading`, finance record and existing form headings | Quiet reading surface and real record identity; no visual texture behind money, notes or signed evidence |

## Governed primitives and compositions

Straightforward buttons/labels render semantic HTML directly. Reuse behavior contracts rather than wrapping every `div` in a PHP function. All labels are real EN/AR language keys; logical layout supports RTL while phone/password/money text keeps its appropriate direction.

| Family / owner | Input API and example | Semantics, keyboard and locale | Responsive / async / deliberate non-use |
|---|---|---|---|
| Button / IconButton | Existing `.button`, `.icon-button`; real href or type=button/submit, localized accessible name | Native link vs button, visible focus, >=44px where feasible; disabled operations explain why | Preserve submitter name/value; no fake quick action or permission inferred from CSS |
| Password | `components/studio_password_controls.php`, `studio-access.js`; existing native password input and field label | Hidden initially/on submit, preserved name/id/autocomplete/paste/selection; per-field changing accessible name, no mixed aria-pressed | One-line Show/Hide caption; wrapper owns rounding independent of LTR password text; no native MFA/consent-field substitution |
| Field / input / notes | Existing `.form-field`, `.studio-form`; native label, name, required, errors, autocomplete/inputmode | Server validation/CSRF authoritative; long notes stay textarea; radio/checkbox meaning preserved | Proportionate field grid; complex workflows remain full pages; no new medical default |
| Select / combobox | Use native controls for short fixed choices and authorized browse-and-search controls for record lists | Native arrow/keyboard restored in seven affected skins; Select2 keeps its own enhanced affordance | No blanket custom dropdown, date/file replacement or extra lookup request |
| Disclosure | Registration `#optionalEnabled` button controls `#optionalSection` | type=button, stable control ID, aria-expanded, Enter/Space; no submitted name | Data/field values remain intact while collapsed; **not** a persisted preference or medical Yes/No |
| Checkbox / switch | Existing actual selection/preferences | Retain native successful fields, labels and existing clinical semantics | Clinical alert historical 0/unassessed remains a separate policy decision; no migration here |
| Tabs / section groups | `studio-patient-sections.js`, existing `.tab-button`/tabpanel IDs | Care and History/billing are stable labelled group buttons; actual tabs retain aria-controls/selected and manual keyboard activation; arrows/Home/End stay within visible tabs | Deep links select correct group, no history removed; ordinary route links use navigation, not role=tab |
| ActionMenu | `studio-controls.js`, actual button/popover `.workspace-action-menu` | Native button/popover, labelled actions; once-only binding; focus returns to visible trigger after drawer close | Secondary patient actions only; no auto checkout or new privileged action |
| Surface / summary / alert | Semantic role tokens plus canonical DTO values | Status/warning colors only where facts justify them; unknown/denied differ from zero | No four-KPI template, invented income/readiness or pattern behind clinical/finance data |
| DataTable / MobileRecord | `studio-grid.js`, patient/chart/stock directories; existing bounded page response | Fixed deliberate desktop tracks, focusable labelled 2D scroll, full-value reader where needed; native record links/actions | Patient identity records on narrow screens; true spatial grids remain grids. No universal tablet card conversion |
| Grid lifecycle | `StudioGrid.refresh(root=document)`, `.metrics`, `.dispose()` | Idempotent visible-table preparation, observers queue only affected tables; dispose disconnects/stops pending work; no data request | Eight-table fixture proves scoped updates; metrics are development evidence, not analytics |
| Filter / pagination | Existing clinic/finance/clinical producers | Native form/search controls, stable input while request runs, version/abort protection, page identity from same server response | Preserve stale context with a label, clear records on denied access; no full-page simulated SPA |
| Drawer | Existing `app-drawer.js`, explicitly rendered drawer body/fields | Focus trap, Escape, visible opener return, queued-open cancellation; authorized existing forms only | Contextual short operations; long forms retain deep-link full page. Never fetch arbitrary HTML and re-execute scripts |
| Decision / reason / error | `StudioDialogs.confirm(message, {title,subject,confirmLabel,destructive})`, `.reason(...)`, `.notice(...)` | Native dialog, safe textContent, Cancel/Escape no request, specific subject/outcome; financial bodies/CSRF unchanged | Short consequential decision; no invented refund/approval policy or synthetic success |
| Loading / empty / denied / retry | `StudioLoading.begin(region,{initial,columns,rows}) -> finish()`; existing producers own request | Inert aria-hidden static shapes after 300ms, aria-busy/status, no delay of resolved data; bounded read timeout | Only actual asynchronous content; no SSR/navigation skeleton or fake percentage; previous results explicitly stale |
| Pending / validation / toast | Shared native submit feedback, existing server/async success handlers | Only valid non-cancelled native submit enters pending; successful fields remain enabled; duplicate prevention; confirmed server result owns success | Do not show success before persistence or replace financial mutation feedback with skeletons |
| PatientLookup | Existing session `/api/search/patients` and governed appointment lookup | Safe DOM and numeric IDs, same tenant/session/permission boundary, query cancellation | No Bearer credential reuse or parallel patient truth |
| AppointmentRecord / Inspector | `components/workflows/appointment_record.php`: `$visit`, `$stageLabels`, `$returnContext`; existing calendar inspector | Escaped actual identity/time/status/resource, canonical link/context; no inferred transition | Same server appointments feed lanes and phone agenda; FullCalendar grid retained when workspace is wide enough |
| Calendar | `appointment/partials/calendar_runtime.php`; existing working-hours/events/permissions | Existing event mapping/details/date booking; list event renders a real anchor required by FullCalendar v5; modifier/keyboard behavior preserved | Available calendar width <680px defaults listDay; same provider/availability feature gates; no second scheduler |
| Clinical chart frame | Existing native chart and patient clinical presentation partial | Original native SVG, paint, algorithms, snapshot fields and clinical runtime remain unchanged | Responsive surrounding frame only; known history-preview mismatch is not silently fixed |
| FinanceDecision / finance modal | `studio-finance-controls.js`, `finance/partials/modal_*`; exact existing handlers and fields | Validated numeric payment ID, enumerated open/close bindings, explicit reason/record; no inline eval/HTML API | Existing permission guards stay outside partials; no recalculation or new settlement authority |
| Contract builder | `studio-contract-builder.js`; four inert safely encoded existing JSON values | Original builder algorithm byte-preserved after data extraction; explicit allowlisted button bindings | Existing draft workflow only; signed/print/storage evidence untouched; item-sync defect still blocks certification of draft item preservation |

## Source ownership and extraction limits

- Patient: nine `workspace_*.php` panels plus named field/history/clinical-presentation runtimes. Scope-preserving includes intentionally retain the original local DTO/permission variables. `patient/show.php`: 3891 to1257 lines. Two clinical/history scripts remain server-parameterized and unchanged; this is an incremental decomposition, **not fully externalized clinical logic**.
- Finance: payment/refund/provider-modal partials, field widgets and record runtime; explicit action bindings in a scoped asset. `finance/show.php`:2059 to990 lines. Money mutation functions/field payloads are retained; the record runtime is still PHP-parameterized.
- Agreements: original chart paint CSS separated from the existing builder layout asset, unchanged algorithm moved to an external file and four values carried as inert JSON. `contracts/create.php`:1560 to386 lines. No signed document, clinical charge or accounting behavior change.
- Calendar: existing server configuration stays in `calendar.php` (586 to133 lines), calendar behavior is isolated in `calendar_runtime.php`. It remains a PHP-parameterized runtime; no alternate framework or bundler. Optional scheduling stays OFF.
- Shared: duplicate byte-identical patient/finance CSRF presenter consolidated into one `studio_csrf_runtime.php`. Native intake initializer is a guarded external module. Main-file line reduction means separation of ownership, not deletion of functionality or a smaller total repository.
- Source parity checks expand the includes and compare all original successful name attributes: patient24, finance30, contract17; calendar0. Original native clinical/history scripts and contract builder algorithm remain exact. Enumerated inline handlers removed: finance19, contract10, calendar1, patient navigation13. Seven patient inline handlers remain around preserved clinical/evidence-related behavior; do not claim zero legacy source or expand into clinical fixes to improve a count.

## State ownership

`not requested -> initial loading -> populated | empty | denied | error`; `populated -> refreshing (labelled stale) -> refreshed | transient error with previous records | denied-cleared`. Forms keep existing validating/submitting/server-result contracts. Abort/version guards apply only to reads; do not cancel a financial mutation and infer that the server rolled it back. Shared helper makes shapes; producer owns records, tokens, errors and retry. A permissions change clears links/records before presenting denied feedback.

## Separate clinical-intake decision, not implemented

Recommend explicit Unassessed / No / Yes for each clinical question only after the clinical Owner approves wording, clinician workflow and historical interpretation. Existing unchecked/hidden0 data cannot safely be relabelled retrospectively as assessed No or unknown without evidence. A future proposal must define provenance, which fields require answers, audit/versioning and how old entries display; preserve original records and never mass-backfill meaning. This PR changes only optional-section disclosure semantics, not any medical value, validation or stored default.

## Third-party ownership

The patient registry uses native server pagination in studio-directory.js. Calendar retains FullCalendar5.11.3 and locales. No dependency version/install changed. CDN availability, absent local fallback and lack of integrity attributes remain explicit operational/security follow-ups; graceful frontend error handling is not proof of offline operation or complete supply-chain certification. Do not conflate current upstream versions with an authorized upgrade. No Mobbin/Figma service was connected or represented as used; browser screenshots, installed frontend skills and publicly available primary design guidance were used.

## Acceptance evidence and remaining gates

See [current portable gallery, reconciliation and test matrix](ui-evidence/modular/README.md). Physical screen-reader, real touch hardware/password-manager extension, native browser zoom and successful new clinical/finance persistence were not certified. Local role/tenant/CSRF source authority and previously completed backend evidence were preserved, not relabelled as new tests. PR remains Draft; Owner whole-frontend visual acceptance and independent exact-current-head review are separate gates. No production access, migrations, source integration or deployment.

## Current workflow continuity slice

Patient Care/History tabs own presentation state, while the native patient runtime still owns clinical/filter facts. `studio-patient-sections.js` synchronizes only explicit same-patient return targets, designated quick forms and existing row navigation. Cross-origin targets and unrelated return destinations are retained unchanged. It does not rewrite clinical or money values.

Examination optional narrative fields now use a native disclosure button, not a persisted on/off switch. Hidden content remains in the form and entered values survive collapse. Medical assessment storage and positive-alert policy remain unchanged. Visit links distinguish opening an existing examination (`view`) from creating one (`create`), without granting either permission.

Inventory usage-history remains clinic-wide: the existing producer does not consume an item-ID filter. Its item-detail link is labeled honestly and preserves a local return to the item. Item-filtered history is a separately scoped backend follow-up, not simulated by frontend filtering. [Focused evidence](ui-evidence/product-ux/workflow-continuity.json).

## Shared compact scale and contextual creation

`studio-scale.css` owns the safe screen-only default. Route styles consume `--studio-font-*` roles with original pixel fallbacks; `StudioThemeCatalog` produces the same declaration map and enumerated Compact/Comfortable variants. Larger text expands row height, and mobile native inputs retain16px minimum to avoid focus zoom. No body transform or browser zoom is used. Print documents and diagnostic chart rendering remain excluded. Platform reads only platform layout declarations and never tenant colors. Theme feature remains defaultOFF until separately reviewed schema/activation.

`studio-create-dialog.js` owns patient-registry and booking task lifecycle: explicit trigger-kind matching, native validation, CSRF-aware existing JSON endpoints, dirty-discard/keep, actual record-ID success, unconfirmed-transport handling without automatic retries, focus restoration and full-page fallback. Availability starts on opening. DataTable refresh keeps patient list context; dayboard offers an explicit schedule refresh and calendar refetches its established source. Complex initial-stock creation and clinical/signing workflows retain full pages. [Focused current evidence](ui-evidence/product-ux/compact-rollout.json).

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

| Official pattern | Owned implementation / decision | Required acceptance (status is scoped, not universal) |
|---|---|---|
| Sidebar / Inset / Trigger | Studio tenant/platform shell; one permission-filtered visible list, internal scroll and responsive sheet | Current global authority/impersonation always conspicuous; family-wide breakpoint pass pending |
| Breadcrumb | Existing page/context/return presenter; actual parent record identity | Real contextual links only; no guessed hierarchy or duplicate navigation |
| Card / Separator | Shared reading/section surfaces and semantic roles | Purposeful hierarchy/spacing; no mandatory KPI template, no decoration in clinical evidence |
| Button / Button Group | Native `.button`, icon-button and grouped actions | Real href/type; named icon; visible focus; disabled and mutation-pending states |
| Input / Input Group / Field | Existing canonical fields and integrated password/date/time/file groups | Real labels/help/errors; no changed names/defaults/required business rules |
| Form feedback / Alert | Existing error summaries, field errors and server result | Actual validation/result, accessible association; no fabricated success |
| Native Select | Finite type/status/currency options remain native | Correct keyboard, required/disabled, RTL and submitted values |
| Combobox / Command | Shared session patient picker + current command search | New owned combobox removes stacked search/select; keyboard listbox, stale-read cancellation, canonical submitted select; not a React component claim |
| Date Picker / Calendar | Existing date group/native picker and FullCalendar | Native ISO submission, Western numeric chronology, locale/RTL-safe spacing, actual availability authority |
| Table / Data Table | StudioGrid and established bounded server producer | Fixed suitable tracks/rows with value disclosure, real filtering/page identity, accessible mobile/2D-scroll choice |
| Badge | Existing explicit clinical/finance status | Canonical status plus text; never infer assessed health or payment from color |
| Tabs | Existing actual patient/panel tab groups | Correct selected panel, manual keyboard activation, deep links; route links remain navigation |
| Popover / Dropdown Menu | Native button + popover, shared controls runtime | Anchored placement, Escape/outside dismissal, keyboard focus return; never hide critical warnings here |
| Alert Dialog | StudioDialogs destructive/reason/short confirmation | Specific subject/consequence; real cancel/no mutation; no invented accounting policy |
| Dialog | Fixed authorized short-create forms and native lifecycle | Success/pending/error/discard; footer reachable; full-page fallback and unchanged CSRF/action/fields |
| Sheet / Drawer | Record-context drawers; mobile short-task bottom sheets | Parent context/focus, logical inline-end, no arbitrary HTML fetching/execution |
| Skeleton | StudioLoading read lifecycle only | Content-shaped, delayed only for genuinely pending reads, no fake mutation progress |
| Toast equivalent | Existing attributable status feedback; durable success owned by server | No unsolicited auto-dismissal of essential errors or clinical warnings |
| Empty | Existing task-specific empty/denied/error/retry presenters | Distinguish zero, unknown, denied and failed transport; real retry action |
| Tooltip | Nonessential accessible hint/title only | No patient identity, diagnosis or irreversible warning available only on hover |
| Scroll Area | Existing bounded sidebar/grid/panel native scroll | No nested unusable long-form viewport; keyboard and zoom reflow |
| Switch / Checkbox / Radio | Existing native preference/selection/choice controls | Correct successful values and semantics; no medical Unassessed/No/Yes policy change |
| Accordion / Collapsible | Existing optional narrative/settings disclosure | Expanded state/focus; hidden inputs retain entered values; no persisted Boolean masquerade |
| Avatar | Existing authenticated account identity menu | Genuine user/global scope, full accessible name, no privilege inference |
| Charts | Existing source-backed finance/operational producers only | No demo values or inferred medical/billing facts; text/table equivalent where appropriate |

### Overlay and lookup rules

Short single-intent actions use Dialog. Bounded record-context editing uses Sheet/Drawer when it benefits from the visible parent. Signing, structured clinical work, reconciliation, role matrices and provisioning retain a full page when complexity warrants it. Converting every create link into a popup is not the goal. Retain canonical deep links and return context.

The new patient Combobox preserves the original select name/id/options as the successful server field. Query text is not submitted as a patient ID; editing the query clears the old selection and makes required validation explicit. Only a server-returned positive integer ID can become a selectable result. Each query cancels/supersedes earlier reads; stale results cannot repopulate a newer query. The popup lives in the native dialog top layer, preserves browser focus, Escape closes lookup before parent, and external session/permission loss clears protected choices. Existing optional Select2 remains supported rather than silently installed/replaced. Its actual plugin acceptance is distinct from the owned port acceptance.

### Whole-product acceptance state

P0 migration/source correction, component port, route-family implementation and end-to-end operational acceptance are independent commit/evidence streams. Do not relabel inventory rows COMPLETE because a shell CSS rule applies. The full conversion/overhaul remains deferred by the Owner. Historical conversion coverage does not certify new changes. Physical AT, native 200/400% zoom, full contrast/CSP/print and broader native journeys remain unverified beyond the bounded acceptance below; they are not a restarted overhaul campaign. Theme Studio persistence remains OFF.

Current release vs verification status: live production (`38f8f12c71bff36498d41037c425d83d8a9c50d4`, tree `78a28b34ea3de9a9b1f43ef9b4e35eeac40ab39a`, 70 tables / 82 migrations, maintenance OFF) installs both the December 6 `d2004111` browser/checkout fixes (EN/AR `1280`/`768`/`390` doctor-picker cancellation/replacement, contextual booking `>=44px` targets, checkout invoice charge-line selection/type switching/visit return) and the December 7 retrospective appointment entry & fail-closed reconciliation (`38f8f12c`: four EN/AR `1280x800` / `390x844` browser viewports and retrospective `120.00` ILS clinical-to-payment journey in preserved Luong receipts, plus live authenticated EN/AR `GET` acceptance including `/appointment/create?date=2025-01-15` after reopen). Evaluated clinics `19`/`21`/`26` remain `legacy`/off on genuine clinic-readiness blockers; separate Dody read-only review remains pending, and physical touch, screen readers, native zoom, and native PDF binary rendering remain unverified. See [PROJECT_STATE.md](PROJECT_STATE.md) and [WORK_PROGRAM.md](WORK_PROGRAM.md).

### Field error ownership

The shared Field port binds server error summary links to the canonical controls in that form, exposes aria-invalid and aria-describedby, opens containing disclosures and focuses the actual Combobox input when applicable. It does not add validation policy. Actual rejected expense POSTs in EN/AR certify error associations without financial inserts. Picker action labels come from escaped Studio locale keys, with a corruption regression; no Arabic literals are duplicated in JavaScript.

### Finance Dialog port

Payment, refund and allocation-payment forms now use native modal dialogs with source-associated labels and descriptions. Native modality owns inert background/focus containment; the prior observer/automatic-label shim is removed. Each dialog owns its opener; Escape in a nested action notice retains its parent. Short settlement forms use a640px maximum panel and canonical field-height tokens; long mobile content scrolls naturally. Existing FormData, CSRF, payment/refund/provider endpoints and calculations remain unchanged. Actual successful5ILS payment/refund forms were verified on the owned invoice after conversion;24 read-only EN/AR viewport cases include provider labels and focus, not provider payout persistence.

Provider persistence addendum: on the same authentic-schema owned fixture, a new100ILS invoice with explicit10ILS fixed guest allocation and2ILS payout produced one provider-payment row and8ILS outstanding, without creating a patient receipt. Viewer, foreign-clinic and missing-CSRF direct POSTs were denied with ledger unchanged. This supersedes the earlier read-only-only provider limit for this particular new allocation, not every payout scenario. [Scoped receipt](ui-evidence/product-ux/provider-workflow.json).

### Review5697042630 interaction contract (current)

Finance tasks have explicit idle/pending/confirmed/rejected/unconfirmed/denied behavior. Untouched forms close normally; dirty forms use Keep Editing/Discard with safe focus restoration and canonical resets. Native browser leave protection covers dirty, pending and unconfirmed tasks. Pending controls cannot generate a second request. A timeout/transport/HTTP/parse ambiguity keeps submit locked and focuses an explicit read-only recorded-history link; reconnect never retries money. This is UI protection, not fabricated server idempotency. Only a recognized application rejection restores editing. Canonical FormData is captured before disabling controls. Existing payment/refund/provider writers remain unchanged.

Payment/refund context uses tenant-scoped patient/transaction identifiers, canonical paid/outstanding facts and the same refund-capacity authority in nonlocking display mode. An unreconciled legacy capacity is unavailable, not zero or inferred cash. Save handlers retain their existing locks and revalidation. A bounded body scrolls beneath header and above the persistent action footer; same-currency FX fields remain posted and readonly, merely undisplayed. The external task module owns lifecycle while existing finance handlers own all money rules.

Single-patient Combobox uses one selected-value surface with Clear, genuine server-returned IDs, visible selected option, wrapped long result labels, logical RTL anchoring and visual-viewport bounds. Optional existing Select2 uses its native clear affordance. Nine action-background consumers now use on-action rather than on-frame; all five palette pairs and the actual finance button consumer exceeded4.5:1. [Exact scope and before/after gallery](ui-evidence/product-ux/review-5697042630.json). This is not full theme or product acceptance.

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
