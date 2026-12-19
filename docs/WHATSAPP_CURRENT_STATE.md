# WhatsApp Current State

Last reviewed December 19, 2026 against the local Revision C candidate.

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

```bash
php spark whatsapp:ops-check
php spark whatsapp:queue-product-flows
php spark notifications:dispatch --channel whatsapp
```

These are operational commands for an approved environment only. Queueing precedes dispatch. Never use a real queue as a setup test.

Clinic defaults are 20 calls per rolling hour, 50 per rolling 24 hours, 1,000 per rolling 30 days and three per patient per clinic per rolling 24 hours. Each provider POST counts, including failures, retries and sender fallback. Local refusals consume no call. A reservation survives uncertain transport. The monthly subscription allowance is separate. Call storage and verified history are prerequisites. The [provider-call definition](../app/Database/StagedMigrations/2026-12-18-000001_WhatsAppProviderCalls.php) is outside automatic discovery. Its SQL has been exercised only on synthetic storage during this work.

## Staff storage candidate

The [link](../app/Database/StagedMigrations/2026-12-18-000002_WhatsAppStaffLinks.php) and [command](../app/Database/StagedMigrations/2026-12-18-000003_WhatsAppStaffCommands.php) definitions are outside automatic migration discovery. The [isolated assistant](../app/Services/WhatsAppStaffAssistant.php) uses both through [the staff store](../app/Services/WhatsAppStaffStore.php). Production has no staff wiring. The [offline check](../tests/standalone/WhatsAppStaffSchema.php) records statements without connecting to a database.

The [socket-only SQL test](../tests/standalone/WhatsAppStaffSql.sh) creates an empty synthetic database with the staged staff and provider-call definitions and a minimal policy fixture. Independent sessions verify persisted links, replay refusal, revocation, suppression and rollback of partial handoffs. Two PHP workers waited on the same command row. One claimed it. After that worker exited, a replacement took over at simulated lease expiry and the previous token was rejected. With two prior patient admissions, two competing processes reserved exactly one remaining slot. A retry was refused while another patient and clinic remained eligible. The journal, directory and session are synthetic. A command can complete only when the local adapter confirms the correct user, clinic, digest, quota and queued notification. Null and invalid receipts roll back adapter writes within the same transaction.

The [session adapter](../app/Services/WhatsAppStaffSession.php) rechecks IonAuth and selected membership. The isolated workspace run exercises it after login. It does not prove phone possession, staff consent or the provenance of a webhook. The isolated command worker used the actual notification queue and plan ledger. A competing worker taking the last allowance prevented a second charge. Interrupted, blocked and expired handoffs rolled back. A replacement claim queued one reply after interruption. Identity evidence and the clock were synthetic. The driver still rejects user recipients. Never substitute an external address.

Before integration, verify these rules with real application adapters.

- Resolve one clinic and one authorized actor. Use a stable keyed sender digest. Lock the clinic and sender binding for changes. Advance its revision on a new challenge, revocation, reassignment or withdrawal. Consume a valid unexpired challenge once. Enrollment must refuse suppressed senders, including after account reassignment. Preserve the independent patient withdrawal record.
- Bind a command to a signed text journal row, the original provider message ID digest, the current actor and the exact link revision. Reject missing or ambiguous IDs. Recheck the target day in clinic time and cancel stale work. Never save a second copy of the message body.
- Reconcile the notification and quota charge if enqueue is interrupted. A returned notification ID can refer to a blocked record. Completion means a confirmed handoff to the queue. Delivery needs its own evidence. The current driver rejects user recipients. Never route staff replies as patient or external sends.

## Staff assistant pilot checklist

Run the [text scenarios](../tests/standalone/WhatsAppStaffText.php) and [signed webhook scenarios](../tests/standalone/WhatsAppWebhookJournal.php) with PHP CLI. They exercise help and app links for today's schedule, tomorrow's openings and today's cash summary in English and Arabic. They use synthetic sessions and contacts. No link grants access. No clinical or financial details are sent to chat.

Before requesting pilot approval, verify each item on an authorized isolated target.

- [ ] Confirm provider terms, sender ownership, opt-in evidence, withdrawal handling, retention and approved recipients. Unresolved ownership must prevent routing.
- [ ] Prove authenticated enrollment, atomic single-use possession checks, explicit clinic selection, disconnect, revocation and reassignment. Verify each command and app handoff against current membership, plan, enablement and exact permissions.
- [ ] Rehearse patient and staff overlap, changed numbers, replay and STOP in both languages. Verify suppression and deduplication across restarts. The SQL test covers reconnects, simultaneous claims and worker exit. Verify full service restart separately.
- [ ] Demonstrate durable queue recovery with bounded retries, timeout, visible failures, private audit, pause and quota controls. Test competing workers and interrupted processing without duplicate replies.
- [ ] Measure acknowledgement, cron delay, processing, delivery and end-to-end p50 and p95 separately, plus cost per task. Have bilingual operators verify the shortcuts, refusal messages and recovery.
- [ ] Obtain separate Owner approval before any real send or activation. Voice, external AI processing and booking writes remain outside this candidate.

## Remaining Work

- Production monitoring and alerting.
- Controlled pilot evidence and failure review.
- Broader workflow coverage only through reviewed template-first contracts.

Prior provider research and phase evidence remain available through Git history.
