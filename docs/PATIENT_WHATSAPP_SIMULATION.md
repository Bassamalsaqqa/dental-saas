# Patient WhatsApp rehearsal

In a synthetic CI4 testing environment, open Settings → Communications → WhatsApp with clinic settings edit access. The exercise uses a fictional appointment, number and account. An editor can connect the demo clinic, choose an appointment message and language, review the masked recipient and example, and record a simulated written permission. Try delivery, rescheduling, pausing and withdrawing in separate runs. The session holds one exercise per clinic and operator. Starting over creates a fresh fictional scenario. It cannot renew an actual withdrawal.

The simulator uses the existing appointment revision, clinic time and template component rules. Only the isolated command-line fixture exercises the driver and quota service with doubles. The Studio exercise uses an immediate synthetic receipt. Neither path writes a real notification or calls a provider. Simulated manager authority, platform readiness, approved assets, contact verification, staffing and budget inputs are fixture facts. They establish no permission for real traffic.

For local evidence run `php tests/standalone/PatientWhatsAppSimulation.php`, `php tests/standalone/WhatsAppWebhookJournal.php`, and `php tests/standalone/WhatsAppTestDispatch.php`. The sandboxed [Studio checks](../tests/regression/WhatsAppClinicSettings.cjs) use fixture HTML, synthetic session data and intercepted requests. They do not exercise a signed-in HTTP server or database.

The separate testing-only patient chart records appointment permission in the synthetic activity log and withdrawal in the existing suppression table. The chart test in `tests/unit/PatientWorkflowRoutingHttpTest.php` uses the guarded SQL runner. The simulator checks a verified, unshared number at enqueue and dispatch when given this chart adapter. A changed destination, stale form or prior withdrawal blocks reuse. This exercise grants no production authority.

## Operational limits

- The patient queue and client are closed. Saved preferences and local template checks cannot start delivery. Do not enable the client constant as an activation procedure. The simulator is separate from the installed queue.
- The candidate queue command requires one explicit clinic. Older installed versions can select all clinics on omission. Follow the [operations runbook](OPERATIONS_RUNBOOK.md#whatsapp) and review every pending and stale job before any separately authorized operation. A reviewed platform test pins its sender. Review old unpinned tests again.
- A timeout or an affirmative response without an ID leaves the outcome uncertain. Retain the reservation, inspect the notification, attempt, provider evidence and callback history, and reconcile before considering any new send. A pause cannot recall an accepted message.
- A shared or uncertain sender cannot route a withdrawal. Hold affected traffic, use the restricted event reference to investigate historical ownership, and verify suppression before recovery. Do not infer ownership from a later configuration. Escalate care questions and disputes to the clinic. Messages never change attendance.

## External channel decision

**No real patient disclosure approved.** The simulated appointment template carries only clinic name, date and time with reception and withdrawal instructions. Routing requires a verified destination. Exclude patient names, clinical details, identifiers and financial fields. Ordinary new webhook records omit chat text and unrelated contacts. Keep identity evidence and withdrawal markers restricted. The isolated staff fixture retains its signed command text for revalidation. No historical rows are changed.

Before a pilot, record a responsible person, clinic escalation contact, legal basis, processor and transfer terms, locations, retention and deletion rules, rights handling, incident response and review date. These remain undecided. Verify account-scoped authorization, sender and template status, staffed reply handling, shared and guardian contact review, durable permission and suppression history, concurrency, quota history, cost ceilings, backlog reconciliation and recovery on an isolated installation. Keep financial and other non-appointment purposes off.
