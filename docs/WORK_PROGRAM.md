# Current improvement work

## December 1 campaign — verified December 3, 2026

Owner scope: incremental clinic workflow simplification, accounting/clinical/security preservation, publication, deployment and preservation-checked cleanup. Full rewrite deferred; native CI4/PHP/Tailwind3/Studio/EN/AR/RTL retained. No GitHub CI. Codex supervised specialized Huda Codex and AGY work, independently inspected actual source, hashes, tests and live release state.

## Released

- Published and installed application source `447f00ce9eae31732b25496ab74b3d20df607323`, tree `b49c9d99a07fce69e7228fc6178b7c8ca4a8c974`, at `https://denta.palsync.net`. Source cutover verified162 paths and14 served assets. Maintenance OFF, verification gate revoked; authenticated dashboard200. Six authenticated routes passed EN/LTR and AR/RTL. Historical live main/origin tracking remains unchanged.
- Three explicitly approved migrations completed in order: provider scheduling, treatment rooms, nullable kiosk audit actor. NativePHP8.3.37/MariaDB11.8.9 final70 tables/82 migrations; exact final schema `06272e746325e8c2a91e4ee1334598d2890feb0426ae3c43d24894064251df04`. Original79 history rows/settings/clinical/financial/visit evidence preserved. Supervisor independently queried actual live metadata. No guessed visit assignments or blanket migrate.
- After DDL, old-source recovery is unsafe. Retain maintenance and fix forward on compatible code; preserve all journals/additive data. Historical recovery ref447f00ce→fbfffc44 is retained evidence, not approval to restore the old source against this schema.

## Implemented and accepted scope

- Patient registration checks insert/audit/transaction begin/commit/rollback and uncertain outcome; encounter destinations independently check patient permission; stale slot responses cannot replace current CSRF state.
- Tenant-safe prescription joins/writes and role deletion/assignment boundaries; useful staff role/status editing and serializable validation. Shared staff identity stays read-only under existing authority.
- Clinic-only doctor IDs and independent room IDs; clinic hours and doctor OR room conflicts under clinic-first locks; historical/retired resource preservation; room lifecycle and activation use impact proof/audit/retained exceptions. Room snapshots reach Today/lists/calendar/detail/print/patient history without added per-row lookups.
- Contract concurrency/replay/fault handling and nullable kiosk actor attribution. Explicit kiosk metadata yields localized Patient kiosk in audit API/CSV; unrelated NULL/staff events retain their existing meaning.
- Latest Issue29 comment7372129966 addressed in447f00ce: explicit nonsecret redirect input allowlists for staff/login/onboarding, safe localized validation, recovery proof exclusion from navigation session history; generic localized422 unavailable resource distinct from200 valid empty slots; room-aware conflicts; doctor name search through existing Studio combobox. No new dependencies or framework edits.
- Fresh joined authority reads reduce repeated permission SQL without caching or delayed revocation. Five same-fixture route baselines showed40.7–45.2% fewer queries and12.3–18.3% lower median latency. Small synthetic/FPM/TCP limitations remain; not a production capacity claim.
- Dev dependency advisories repaired through compatible sucrase update; package.json and pinned Tailwind bytes preserved. npm audit/GitHub alerts zero at last accepted check.

## Acceptance and limits

Final corrected-source canonical npm:303 PHP tests/3001 assertions plus all3 JS suites passed. Supervisor separately passed15 focused PHP tests/290 assertions, new16-name EN/AR doctor picker and slot transport checks; matched18 source and10 evidence hashes. Nineteen real registered HTTP checks used synthetic MariaDB and file sessions, confirming password/reset-token sentinels absent from old input, response and application/session logs while nonsecret fields/roles remained. NativePHP8.3 exact-blob and private helper checks passed.

Earlier accepted evidence includes patient room projection3/79 (2→10 visits kept query counts386→386 and room queries9→9), API patients25/111/foundation19/66, salary/provider8/116, remaining clinical/inventory/signing9/134, concurrent contract5/126, captured-schema kiosk/Hours5/112, kiosk audit read-side1/53 and security authority8/47 plus5/49. Detailed exact scope remains in private receipts, not inferred full-app certification.

Actual live activity-log route redirected this operator to dashboard; rendering is NOT VERIFIED. New picker keyboard/focus/mobile evidence uses simulated DOM, not a production browser/device. Historical responsive checks do not certify new code. Physical devices, screen readers and native zoom remain unverified. No customer fixtures or production business-form tests were created.

## Guarded activation outcome

| Clinic | Eligible doctors | Rooms | Future visits | Outcome |
| --- | ---: | ---: | ---: | --- |
|19|0|0|0|Legacy; genuine EN/AR preview rejected missing doctors.|
|21|0|0|0|Legacy; no doctors and operator lacks membership.|
|26|3|0|2|Legacy; operator lacks membership; both future visits lack doctor/room IDs.|

No rooms or activation proofs/audits were created. All70 table fingerprints and420 appointments matched before/after. Clinic19 normal booking/Hours/finance/dashboard worked EN/AR; valid legacy availability31 slots and localized missing-resource422 verified. No eligibility widening, fake staff, self-granted membership or guessed visit mapping. Remaining activation requires an authorized clinic operator and real readiness/visit resolution through existing workflows. Existing Owner approval remains conditional; no repeat migration/deployment approval is needed.

## Recovery and cleanup

Fresh checkpoint `denta-checkpoint-20261203T072659Z` independently verified AEAD and exact89 durable files/12 directories; actual socket-only restore matched68 schemas,79 history rows and10,084 SQL tuples by table counts. Baseline backup was captured before DDL; DB/files streams are sequential. Encrypted archive and separate key remain private. Raw verified customer restore/extracted members retired after proof preservation, freeing267,739,136 allocated bytes.

Other verified retirement: two obsolete Hostinger stage copies69,124,096 allocated bytes; local superseded synthetic data321,417,216 plus778,199,040 allocated bytes, with compressed preservation retained. Active fixtures, logs, signed evidence, owner assets, containment/quarantine and unique recovery material remain protected. Hardlinked448/6dd checkpoints retained because unlinking one saves no blocks. Historical main485a1982 and four non-ancestor archive tags preserve unique work. Final GitHub check: two branches, no open PRs; Issue29 remains open for review/readiness follow-up. No newer review finding after7372129966 at final check.

## Private evidence map

Operator receipts are0600 outside Git; never commit credentials/dumps/customer records. Main locations: `.denta-release-447f00ce/source-execution/source-cutover-handback.json`; `ddl-execution/resume-explicit-load/final-ddl-receipt.json`; `.denta-activation-447f00ce.hboEi7hK/activation-receipt.json`; `.reception-acceptance-receipts/issue29-credentials-booking-20261203/`; `.denta-local-synthetic-preservation-20261203/supervisor_retirement_receipt_20261203.json`; `.denta-restore-verify-1802b8bd-attempt3/cleanup_receipt_20261203.json`; `.denta-offhost-preservation-20261202/`.

## Remaining work

Conditional clinic activation is blocked by the real prerequisites above. No further application code repair is established by the latest review. Preserve evidence, finish documentation-only publication and clean Git state; do not repeat completed suites or weaken readiness/security to force activation. Future new findings require bounded fixes and exact-source acceptance.
