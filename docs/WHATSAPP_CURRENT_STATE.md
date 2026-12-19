# WhatsApp Current State

Installed source on December 19, 2026 is `5b69670e`. Local changes below have not shipped.

Activation remains gated. Clinic settings describe local configuration and observed message outcomes. A successful settings check does not prove delivery. The staff assistant runs only in isolated tests.

## Contract

- Product workflows enqueue templates through `NotificationService`; they never call Meta directly.
- `DispatchService` owns email/WhatsApp delivery, locking, retries, attempts, and ledger state.
- Signed Meta webhooks live at `/webhooks/whatsapp`, outside `/api/v1/*`.
- Every dispatch requires plan entitlement, platform gate, tenant configuration, validation, policy/quota allowance, and no opt-out/pause.
- Tenant trigger toggles live in `whatsapp_tenant_policies.trigger_toggles_json`.
- A patient-linked withdrawal stays in force within that clinic across number and identifier changes. Only explicit renewed consent for the new identity can supersede it. No renewal mechanism is approved. Review unresolved withdrawals privately using historical ownership evidence. Current sender configuration alone cannot establish past ownership.

## Wired Workflows

- Appointment confirmation on create/update.
- Due appointment reminders.
- Completed-examination follow-up.
- Appointment no-show recovery.
- Invoice payment reminders.

## Operations

Use the [clinic-scoped runbook](OPERATIONS_RUNBOOK.md#whatsapp) for approved checks, queueing and dispatch. Omitting the clinic when queueing can affect all clinics.

Clinic defaults are 20 calls per rolling hour, 50 per rolling 24 hours, 1,000 per rolling 30 days and three per patient per clinic per rolling 24 hours. Each provider POST counts, including failures, retries and sender fallback. Local refusals consume no call. A reservation survives uncertain transport. The monthly subscription allowance is separate. Call storage and verified history are prerequisites. The [provider-call definition](../app/Database/StagedMigrations/2026-12-18-000001_WhatsAppProviderCalls.php) is outside automatic discovery. Its SQL has been exercised only on synthetic storage during this work.

## Staff storage candidate

The [link](../app/Database/StagedMigrations/2026-12-18-000002_WhatsAppStaffLinks.php) and [command](../app/Database/StagedMigrations/2026-12-18-000003_WhatsAppStaffCommands.php) definitions are outside automatic migration discovery. The [isolated assistant](../app/Services/WhatsAppStaffAssistant.php) uses both through [the staff store](../app/Services/WhatsAppStaffStore.php). Production has no staff wiring. The [offline check](../tests/standalone/WhatsAppStaffSchema.php) records statements without connecting to a database.

The [socket-only SQL test](../tests/standalone/WhatsAppStaffSql.sh) creates an empty synthetic database with the staged staff and provider-call definitions and a minimal policy fixture. Independent sessions verify persisted links, replay refusal, revocation, suppression and rollback of partial handoffs. Two PHP workers waited on the same command row. One claimed it. After that worker exited, a replacement took over at simulated lease expiry and the previous token was rejected. With two prior patient admissions, two competing processes reserved exactly one remaining slot. A retry was refused while another patient and clinic remained eligible. The journal, directory and session are synthetic. A command can complete only when the local adapter confirms the correct user, clinic, digest, quota and queued notification. Null and invalid receipts roll back adapter writes within the same transaction.

## Candidate since 29d91adc

When setup prevents sending, the clinic sees a status and a way to contact support or copy a request. When sending cannot be confirmed, the request asks support to check it. Unavailable message types show saved choices without green switches. Managers can clear a saved choice explicitly. Pause applies to available types on save. It does not cancel queued notifications. Other saved choices can take effect when available.

The [isolated test](../tests/regression/administrator/OfflineDispatchSql.php) exercises authenticated clinic selection through [IonAuth and membership](../app/Services/WhatsAppStaffSession.php), single-use linking, signed intake, queued replies and signed synthetic receipts. It uses temporary staff tables and a synthetic approval directory. Shared ownership, patient overlap, affected withdrawals, expired leases and lost permissions prevent delivery. A failed command rolls back for signed retry. Later identity updates and patient withdrawals are still processed. The ordinary driver refuses user recipients.

On each attempt, the isolated recorder rechecks authority and the clinic day. Today’s appointment count includes completed, cancelled and missed bookings. Gross receipts include all payment methods. “Cash today” and “كاش اليوم” select physical cash receipts only. Both require the reporting grant and entitlement. Unconfirmed units withhold the amount, and a clinic-day change cancels recording. The original signed request distinguishes these two questions at retry. Neither commands nor notifications store the totals. Tomorrow’s link opens the dated form to check availability without booking.

## Staff assistant pilot checklist

Use the [text](../tests/standalone/WhatsAppStaffText.php) and [signed webhook](../tests/standalone/WhatsAppWebhookJournal.php) fixtures for English and Palestinian Arabic. Use the [isolated runner](DEVELOPER_ONBOARDING.md) with `--dispatch` for local delivery checks and [timings](WORK_PROGRAM.md#candidate-since-29d91adc). These results exclude cron and external transport.

Before requesting pilot approval, verify each item on an authorized isolated target.

- [ ] Confirm provider terms, sender ownership, opt-in evidence, withdrawal handling, retention and approved recipients. Unresolved ownership must prevent routing.
- [ ] Connect the approved staff directory and consent source. Recheck possession, explicit clinic choice, disconnect, revocation, reassignment and authorized handoff against them.
- [ ] Repeat patient overlap, changed numbers, replay and STOP with the approved directory. The [private SQL test](../tests/standalone/WhatsAppStaffSql.sh) covers simultaneous claims and worker exit. After a clean MariaDB restart, a new process verified suppression, completed and cancelled jobs and retained quota evidence. Provider redelivery during an outage remains unverified.
- [ ] Demonstrate durable queue recovery with bounded retries, timeout, visible failures, private audit, pause and quota controls. Test competing workers and interrupted processing without duplicate replies.
- [ ] Measure acknowledgement, cron delay, processing, delivery and end-to-end p50 and p95 separately, plus cost per task. Have bilingual operators verify the shortcuts, refusal messages and recovery.
- [ ] Obtain separate Owner approval before any real send or activation. Voice, external AI processing and booking writes remain outside this candidate.

## Remaining Work

- Production monitoring and alerting.
- Controlled pilot evidence and failure review.
- Broader workflow coverage only through reviewed template-first contracts.

Prior provider research and phase evidence remain available through Git history.
