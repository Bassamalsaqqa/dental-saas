# Current improvement work

## December 1 execution roadmap — current checkpoint 2026-12-02

Owner authorizes completing functional repairs, acceptance, publication, controlled deployment and preservation-checked GitHub, branch, local and Hostinger cleanup. Use supported Codex/AGY delegation with one application writer and read-only parallel review. Do not repeat completed design/review cycles. Full rewrite remains deferred; use native CI4/PHP, Tailwind3 and Studio, EN/AR and RTL.

**Source:** branch `release/production-20261017`, HEAD `7fc5055376e1153e006e7eba815c11803f355a67`. Reviewed local source candidate72 paths; immutable `release_source_candidate_20261202.json` covers71-path final SOURCE PASS, and `final_compact_candidate_20261202.json` adds only scoped compact CSS. Supervisor full checks and final runtime/browser closeout PASS; publication is now authorized within Owner roadmap. No deployment/migration/activation yet.

**Production:** last read-only SSH fingerprint remains `3cb232b2ad2b5bdb9d4f28f4b4dff592818f49b8`, tree `49b45c80923d8bff9c897caaf133ab09aef69a6c`, expected `.htaccess` overlay only. Production remains on historical `main`; never pull/reconfigure it. PROJECT_STATE and OPERATIONS_RUNBOOK govern exact release/recovery. Existing helper pins an older transition and is not ready for this candidate. No new production migration/activation authorized or executed.

## Implementation and accepted evidence

| Work | Current result | Remaining gate |
|---|---|---|
| Issue29 / P1 | Latest fetched comment7337579911. Checked patient audit/commit/rollback and uncertain-outcome handling; independent destination permission for multi-exam links; stale-slot CSRF generation guard. P1 published baseline7fc50553, follow-up accepted locally. | Preserve scoped evidence through final candidate; do not claim published equals deployed. |
| Prescription isolation | Controller/model active-clinic patient checks, update/delete tenant callbacks and clinic-matched joins. Supervisor real MariaDB session/CSRF65 assertions PASS across both aliases, valid/foreign writes, malformed-link concealment, missing clinic and foreign model mutations. | No production data repair/backfill; historical evidence preserved. |
| Role isolation | Scoped permission reads and Control Plane authority; tenant users/counts from clinic_users; deletion refuses every membership/legacy reference including inactive rows under clinic→role locks. | Real assignment/delete contention and inactive-reference preservation passed combined QA; retain exact-source evidence. |
| Staff | Serializable EN/AR errors, retained role, actor/target separation, readable shared identity and existing role/status actions; ignored creation status removed, active-creation semantics retained. | Real session persistence, quota recovery and last-admin denials passed. Desktop Department collapse fixed by supervisor; desktop/320px recheck passed initial corrections; two newly observed compact clipping issues fixed with scoped CSS, final targeted recheck PASS in EN/AR320 with full readable controls. |
| Doctor / rooms | Stable eligible doctor IDs, clinic-only hours, independent room IDs, doctor OR room conflicts under canonical locks; notes-only inactive/retired assignments and provenance preserved. Room create/rename/reactivate and impact-proof retirement with retained exceptions/audit implemented. | Real independent conflicts, parallel writes, retirement and notes-only browser journeys passed combined QA. Activation stays blocked; exact production schema/recovery plan pending. |
| Settings / migration tools | One mode authority, old flag fallback only when unset; conflicting values fail closed. Additive room migration source pinned. Historical85 pins preserved with separate room pin; historical baseline77/all-source86. | Synthetic physical83tables/86migrations and room indexes verified. Never blanket migrate production or infer production schema parity. |
| Invalid saves / activity | Profile/Role/Finance error arrays, password failures retain no input, toast/transfer consumers repaired; supervisor4/25 PASS. ActivityLog SSR clinic argument corrected with named binding. | Routed/session EN/AR invalid-save closeout3tests/205assertions PASS, zero business writes; real HTTP Profile/password session nonretention PASS; final source review PASS. No accounting/permission changes. |
| UI / locale | Existing Stitch booking/staff/rooms references reused within Studio. Supervisor localized unavailable-room display by code without changing stored audit/proof reasons. | Bounded EN/AR desktop/320px recheck running. Native zoom, physical devices/keyboards and screen readers remain unverified. |

Private evidence lives under `~/.reception-acceptance-receipts/` with0600 permissions; not for Git:

- `qa_p1_followup_rollback_corrected_20261202.json`: scoped P1 SQL/browser and301/2847 + JS144/120.
- `runtime-response-corrected-20261202/supervisor-receipt.json`: prescription real routed65 and owned-service teardown.
- `qa_combined_gates_20261202.json`: frozen60-source combined runtime/browser evidence; supervisor verified45 artifact hashes before bounded recheck. Later log appends are separate evidence: final reviewer matched original MariaDB log first6673 bytes, remaining44 hashes exact. Do not overwrite old receipts.
- `combined_ui_corrected_20261202.json`, `validation_redirect_20261202.json`, `release_source_candidate_20261202.json`: successive immutable source scopes. Supervisor display fix7/83; final source reviewer71/71 plus validation4/25, impact3/23, lifecycle10/194 and manifest verification PASS.
- Last complete supervisor npm PASS303/2998 plus dashboard JS, booking184 and transport EN/AR legacy/advanced/clinic-only. Final serial rerun after workers finished PASS303/2998 plus JS184/transport; new focused54/742 PASS; guardrails/diff PASS. Earlier27 subprocess fork errors remain historical host-failure evidence, superseded by this serial run.
- `release_cleanup_inventory_20261202.json`: read-only production/GitHub/disk inventory. New exact release/schema packet being prepared privately.

## Next bounded execution

1. Final compact and invalid-save QA completed,72/72 unchanged, owned runtime/tab stopped. Receipt `qa_final_compact_closeout_20261202.json`; supervisor inspected actual3/205 routed log. Freeze72 source paths for publication;3306 business stays OFF,3342 untouched.
2. Commit/push exact reviewed source and ledger/state reconciliation; record SHA/tree privately and refresh deployment package from actual commit. Do not repeat accepted source/runtime checks without new changes.
3. Finish whole-app functional disposition: clinic-day clinical/files, collection/invoice/expense/salary/provider/lab/treasury/history, inventory/contracts/kiosk/reports, tenant/Control Plane/public API denial and recovery. Existing historical receipts are scoped evidence, not new whole-app certification. Measure representative synthetic query counts/latency before performance claims.
4. Prepare exact candidate/recovery SHA package, PHP8.3 checks, fresh recoverable off-host backup/restore evidence, protected fingerprints, targeted pending migration inventory, maintenance and authenticated postflight. Owner authorizes eventual publication/deploy; exact production migrations, activation and destructive actions retain separate target/approval gates. No GitHub Actions, generic migrate/rollback, reset or force-push.
5. Publish/install only accepted exact source, verify installed SHA/tree/assets and tenant workflows, then ownership/reference/preservation-checked cleanup and concise documentation reconciliation. No deletion of customer/storage, unique history, evidence, fixtures, licenses or recovery/Owner assets.

## Owner clarification — keep booking simple

Owner clarified that each clinic uses its own active doctor-role members; no Owner-supplied staff list or extra eligibility policy is required. Existing ProviderDirectoryService already recognizes canonical doctor/senior_doctor roles regardless of is_doctor flag; zero live is_doctor flags alone is not a blocker. Rooms may be named after their doctor or any practical clinic label. Do not require advance naming decisions, new qualification workflows or per-doctor scheduling setup. Clinic hours govern booking. Preserve separate stable doctor/room identity internally and existing doctor payment identity; do not invent financial mappings or reinterpret historical labels. Complete the existing tested flow and required operational release safeguards, without adding new setup layers.

## Binding implementation constraints

- Fail closed for auth, tenant/membership, RBAC and entitlement. Control Plane requires global_mode; Bearer API uses ApiRuntimeContext/X-Clinic-Id, first-party sessions retain CSRF. Never widen shared identity/password authority. Preserve all signed clinical/financial records, locking/audit/replay/currency guarantees.
- ClinicSchedulingSettings::mode is the sole authority; advanced overrides stay stored. Preserve explicit is_bookable=false and canonical clinician eligibility; no new role grants or invented rooms_max. No doctor/room mapping or backfill by name. Required new clinic-only resources; preselect only one eligible choice.
- Advice GET is read-only; canonical writes revalidate under clinic-first locks and reject doctor OR room conflicts. Proofs/digests/retention bind mode and room. Locked notes-only updates keep original doctor/room/snapshots/creator/signature. Downgrade guards preserve history.
- AddClinicSchedulingRooms source SHA256 `8f956b8fd73cc2bae28f18d78cbeb3ee321c90b7021aeba62a2330e4f778dd7e`; rehearsal authorization applies only task-owned synthetic targets, never production. Prior failed harness attempts (prefix/key/DOM response accessor) are preserved privately and are not established app defects.
- Do not add DOM sinks or rebuild pinned public/assets/css/tailwind.css. ui-ux-design is sole UI router; use accepted Studio components and concise words. Stitch references remain design evidence, not blanket runtime or Owner approval.

## Remaining disposition and cleanup

- All original campaign domains remain in scope: finance discovery/payments/salaries/provider shares/vendor bills/treasury; doctor booking; clinic-day/clinical/files; dialogs, accessibility, EN/AR responsive; DX, security/performance; GitHub/local/Hostinger/docs cleanup. Prior deployed improvements and preservation outcomes are summarized in PROJECT_STATE and domain contracts linked by START_HERE.
- Report PDF/Excel/CSV generation and storeExport methods exist; old generic missing-method inference was not reproduced. Public API Patient and Examination inherited update/delete paths are JSON501 no-write stubs, not generic CRUD; assess supported contract before changing semantics. Activity_log permission is absent from default config: preserve existing custom grants/denials rather than invent a mapping.
- Supervisor local cleanup completed: exactly two owned disposable synthetic datadirs retired after marker/owner/no-symlink/shutdown/open-file checks,321417216 allocated bytes removed; original scripts/logs/schema/acceptance evidence retained. Private `supervisor_synthetic_cleanup_20261202.json`. No independent QA datadir or protected recovery touched.
- Release inventory: two GitHub branches,0 open PRs; preserve main unique485a1982 and four non-ancestor archive tags. Two encrypted checkpoints are byte-identical (~38.4MB each) but key/reference/recovery verification precedes retirement. Seven Hostinger stage dirs (~542MiB) contain recovery/gate state: bounded manifests/off-host preservation before cleanup. Installed/immediate recovery, other apps, quarantine and customer storage are outside deletion scope.
- Historical accounting currencies/free-text salary-payee limitations, English-only signed/legal print, unresolved clinical assessed-negative provenance and patient workspace performance remain explicit domain limitations. Do not invent units, rewrite evidence or claim access-limited checks passed.

## History and evidence preservation

Tracked prior chronology remains in Git history. The complete pre-slim current register (including uncommitted continuation checkpoints) is preserved privately as `work_program_before_slim_20261202.md`; SHA256 recorded in adjacent receipt. Original Owner briefs/zip/design assets and private QA receipts remain intact. This file is the sole current task register; do not create a competing master plan.
