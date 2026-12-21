# WhatsApp and notifications

[Installed PR 32](PROJECT_STATE.md) includes settings and isolated staff code. **Live staff access stays disabled.** No new send, provider test, migration or activation authority. Use the [clinic-scoped runbook](OPERATIONS_RUNBOOK.md#whatsapp) only for approved operations. Omitting clinic when queueing can affect every clinic. Approve the entire eligible backlog before dispatch, including older pending messages.

## Delivery

[Workflows](../app/Services/WhatsAppWorkflowService.php) enqueue templates through `NotificationService` for booking creation/material change, due reminders, completed-examination follow-up, no-shows and invoice reminders. Only [DispatchService](../app/Services/DispatchService.php) manages email/WhatsApp delivery locks, attempts, retries and ledger. Keep signed Meta events at `/webhooks/whatsapp` outside public v1.

Require plan entitlement, platform gate, validated tenant configuration, allowed policy and quota, no pause or withdrawal. Rolling clinic defaults are 20 calls/hour, 50/24 hours, 1,000/30 days and three per patient/24 hours. Each provider POST counts including failures, retries and sender fallback. Local refusals consume none. Retain reservations on uncertain transport. Monthly subscription allowance is separate. Require verified history and [provider-call storage](../app/Database/StagedMigrations/2026-12-18-000001_WhatsAppProviderCalls.php). Staged SQL has synthetic evidence only.

[Withdrawals](../app/Models/WhatsAppOptoutModel.php) follow the patient within the clinic across number and identifier changes. Check destination withdrawals independently. Only renewed explicit consent for the new identity could supersede a withdrawal. No renewal mechanism is approved. Resolve ambiguous ownership privately from historical evidence. Current sender settings cannot establish past ownership.

<a id="candidate-since-29d91adc"></a>

## Local candidate on `c11a95fe`

- **Patient contact.** `patients:edit` permits [number changes](../app/Services/PatientWhatsAppContact.php). Normalize to `+` and 8–15 digits. Lock patient and contact even at first registration and compare the reviewed revision. Set resolution pending and clear verification time and last error. A different normalized destination clears BSUID, parent BSUID and username, including on previously numberless contacts. Recheck withdrawals. Reopen the record after stale or uncertain saves.
- **Clinic settings.** `settings:view` reads status. `settings:edit` checks setup locally or saves preferences in `whatsapp_tenant_policies.trigger_toggles_json`. Check clinic and revision. Allow only available new opt-ins. Show unavailable saved choices as inactive and allow explicit clearing. Pause on save affects available types, leaving queued notifications intact. Retained choices may take effect later. Offer support contact or copyable request when blocked or uncertain. A setup check proves no delivery.
- **Control Plane.** Keep [policy](../app/Services/WhatsAppPolicyEditor.php), provider setup and emergency pause separate. Preserve locked and unknown choices. [Test send](../app/Controllers/ControlPlane/WhatsApp.php) requires separate approval and single-use actor/session review of clinic, recipient and payload. Store only the review fingerprint with actor. Reconcile uncertain outcomes against notification and attempt before retry. Provider acceptance alone cannot prove delivery.

## Isolated evidence

[Links](../app/Database/StagedMigrations/2026-12-18-000002_WhatsAppStaffLinks.php), [commands](../app/Database/StagedMigrations/2026-12-18-000003_WhatsAppStaffCommands.php) and provider calls stay outside automatic discovery. [Offline schema check](../tests/standalone/WhatsAppStaffSchema.php) records SQL without connecting. The [assistant](../app/Services/WhatsAppStaffAssistant.php) uses the [staff store](../app/Services/WhatsAppStaffStore.php) only in isolation. Ordinary delivery rejects user recipients.

[Socket-only SQL](../tests/standalone/WhatsAppStaffSql.sh) used empty synthetic storage, policy, journal, directory and session. Independent workers proved persisted linking, replay refusal, revocation, suppression, one command claimant, takeover after exit and lease expiry, stale token rejection and one remaining slot after two patient calls. Retry was refused while other patients and clinics stayed eligible. Require adapter confirmation of user, clinic, digest, quota and queued notification. Null or invalid receipts roll back partial handoffs. A fresh process verified suppression, completed/cancelled jobs and quota after clean MariaDB restart.

[Isolated dispatch](../tests/regression/administrator/OfflineDispatchSql.php) used temporary tables and synthetic approvals for [IonAuth clinic selection](../app/Services/WhatsAppStaffSession.php), single-use linking, signed intake, queued replies and signed synthetic receipts. Shared ownership, patient overlap, withdrawals, expired leases and lost grants block delivery. Failed commands roll back for signed retry. Later identity and withdrawal events still apply.

Recheck access and clinic day each attempt. Cancel on day change. Today’s count requires `appointments:view` and includes completed, cancelled and missed visits. Tomorrow’s form also needs `appointments:create` and only checks availability. Gross receipts include all methods. “Cash today” and “كاش اليوم” mean physical cash. Both require `finance:reports` and entitlement. Withhold uncertain units. Preserve intent through the signed journal. Never store totals in commands or notifications.

## Before a pilot

Use [English and Palestinian Arabic cases](../tests/standalone/WhatsAppStaffText.php), [signed fixtures](../tests/standalone/WhatsAppWebhookJournal.php) and [isolated runner](DEVELOPER_ONBOARDING.md) with `--dispatch` only on approved synthetic targets. [Results](WORK_PROGRAM.md#communications-and-administration) exclude cron, external transport and outage redelivery.

1. Verify provider terms, sender ownership, approved recipients, consent, withdrawal and retention. Block unresolved ownership. Connect authorized directory and consent sources. Repeat possession, clinic choice, disconnect, revocation, reassignment, handoff, patient overlap, changed numbers, replay and STOP.
2. Prove durable recovery under contention, interruption and outage without duplicate replies. Verify bounded retries, timeout, visible failures, private audit, pause, quota, monitoring and alerts.
3. Measure acknowledgement, cron delay, processing, delivery and end-to-end p50/p95 separately and cost per task. Have bilingual operators review shortcuts, refusals, failures and recovery.
4. Obtain separate Owner approval for real sends or activation. Exclude voice, external AI and booking writes. Expand only through reviewed templates. Prior research and phase evidence remain in Git history.
