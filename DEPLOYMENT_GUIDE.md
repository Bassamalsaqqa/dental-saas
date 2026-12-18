# Controlled Denta+ releases

Use the [current runbook](docs/OPERATIONS_RUNBOOK.md) and [installed source and recovery record](docs/PROJECT_STATE.md). [M2-C](docs/M2C_RELEASE_PROCEDURE.md) records historical correction-ledger constraints.

Development uses `main`. Release only an approved commit and tree. Never pull or reconfigure the Hostinger checkout.

Do not use generic FTP/archive overwrites, Git resets, blanket migrations, or automatic database restores. Preserve deployed configuration, both `.htaccess` files, all writable storage, uploads, signing journals, and customer records. Review exact candidate and migration differences against installed production SHA/tree. Optional features retain their current default-OFF activation state.

A production release needs exact-source integration authority, native staging compatibility, a fresh recoverable checkpoint and essential authenticated postflight. Activated credit history requires correction-aware fix-forward or approved finance containment; old code must not resume financial writes while ignoring it. Keep additive ledger tables and all customer evidence intact during any source recovery.
