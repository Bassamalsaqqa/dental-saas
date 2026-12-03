# Project State

Verified December 3, 2026. Current work and acceptance gates: [WORK_PROGRAM](WORK_PROGRAM.md). Contracts: [START_HERE](START_HERE.md).

## Installed production

- Canonical origin: `https://denta.palsync.net`.
- Installed source: `447f00ce9eae31732b25496ab74b3d20df607323`; tree `b49c9d99a07fce69e7228fc6178b7c8ca4a8c974`. Source cutover verified all162 paths and14 served assets. Six authenticated routes passed in EN/LTR and AR/RTL. Maintenance is OFF and the gate revoked.
- Hostinger path: `/home/u556956644/domains/palsync.net/public_html/denta`. Live checkout remains historical `main` tracking `origin/main`; never pull, rename or reconfigure it. Deployment ref is `release/production-20261017`. Repository HEAD may later advance for documentation without changing installed runtime authority.
- PHP8.3.37 / MariaDB11.8.9:70 InnoDB tables,82 migration records. The three Owner-approved migrations ran in order: provider scheduling, treatment rooms, nullable kiosk audit actor. Original79 history rows, scheduling settings and existing clinical/financial/visit data were preserved. Actor user_id is nullable; the captured production actor column has no users FK.
- Guarded activation evaluation completed for clinics19/21/26: all remain legacy/off. Clinics19/21 have no eligible bookable doctors; the operator lacks membership in21/26. Clinic26 has3 eligible doctors but no rooms and2 future visits without doctor/room IDs. No rooms, activation proofs or guessed visit assignments were created. All70 table fingerprints, including420 visits, were unchanged. Enabling blocked clinics requires an authorized clinic operator and real readiness/visit resolution through existing workflows.
- Source-only recovery to the former baseline is unsafe after DDL. Retain maintenance and fix forward on compatible source on failure. Historical recovery ref `refs/recovery/447f00ce` points to `fbfffc446b415a2d687f4b51ce1288b346b8be98`, parent447f00ce, restoring old tree49b45c80; it is preserved evidence, not permission to roll back the current schema.
- Fresh off-host AEAD checkpoint `denta-checkpoint-20261203T072659Z` was actually restored socket-only:68 schemas,79 history rows and10,084 rows matched per-table SQL tuple counts. All89 durable files and12 directories matched. DB/files streams are sequential, not an application-wide atomic snapshot. Encrypted archive and separate key remain private; verified plaintext restore was retired after proof preservation.

## Accepted changes and limits

Published source includes checked patient transaction uncertainty, tenant-safe prescription/role boundaries, staff role/status editing, doctor OR room conflicts, independent room snapshots throughout appointment workflows, impact-proof activation/retirement, nullable kiosk attribution and concurrent signing repair, serializable validation and explicit non-secret redirect input allowlists. Staff shared identity remains read-only under the existing security boundary. Doctor search reuses the Studio combobox; unavailable resource422 differs from valid empty availability200.

Final corrected-source canonical regression:303 PHP tests/3001 assertions and three JS suites passed. New doctor picker and focused booking checks passed;19 real routed synthetic checks used file-backed sessions and verified secret sentinels absent from old input/logs. Native PHP8.3 exact-blob and private-runner checks passed. Activity-log route redirected the production operator to dashboard; do not claim live audit-page rendering. New picker behavior has simulated-DOM evidence, not native browser/device certification. Historical responsive checks do not certify new code.

Fresh authority joins preserve immediate revocation without caching. Five reproduced synthetic route baselines showed40.7–45.2% fewer queries and12.3–18.3% lower median latency; this excludes TCP/TLS/FPM and is not a live capacity claim. Dev dependency repair preserves pinned Tailwind; npm audit and GitHub alerts were zero at the last verified check.

## Preservation and housekeeping

- Local3306 business MySQL remains OFF. Only proven owned synthetic3307 targets may be tested; unrelated3342 must not be connected to or controlled. Preserve active acceptance fixtures and logs.
- December cleanup retired two preserved Hostinger stage copies:69,124,096 allocated bytes. Local superseded synthetic data retirement freed321,417,216 plus778,199,040 allocated bytes; their compressed preservation remains private. Verified plaintext restore retirement freed267,739,136 allocated bytes, retaining proofs and encrypted backup.
- Preserve historical main commit485a1982 and four non-ancestor archive tags. Recovery bundles/checkpoints, keys, containment/quarantine and active backup scripts are not clutter. Retained aliases may share hardlinks and save no blocks if unlinked.
- Detailed receipts, recovery material and customer evidence stay outside Git/public paths. Current source, DDL and cleanup receipts are under private `.denta-release-447f00ce`, `.denta-targeted-scheduling-447f00ce`, `.reception-acceptance-receipts` and preservation directories.

## Authority

Owner approved deployment, exactly the three migrations and conditional clinic19/21/26 activation with doctor/room readiness and visit-impact checks. Unresolved clinics remain legacy. No guessed visit mapping, identity-policy widening, destructive down/restore, signed evidence rewrite or financial history rewrite is authorized. Preserve tenant/RBAC/Control Plane separation and entitlements. Full rewrite and GitHub Actions remain out of scope. Historical chronology is available in Git history.
