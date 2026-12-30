# Booking, clinical identity and corrections

[Product requirements](../../PRODUCT.md) govern the December 13 candidate. [Project state](../PROJECT_STATE.md) describes the installed version. [Work program](../WORK_PROGRAM.md) records readiness and remaining evidence. Earlier mode and pilot plans are historical.

## Clinic hours, doctors and rooms

- A clinic sets working days, hours and default duration. Each active named room adds one room to capacity. Only authorized clinic staff can change resources. A booking permission or platform impersonation does not grant settings authority.
- The directory requires active clinic, membership and eligible role in scope. Recognize the doctor and senior doctor roles, a doctor flag or an existing explicit clinical qualification. Medical staff alone do not qualify. Authentication and pay have independent rules.
- Keep existing person IDs. New doctors without access have no username, email, password or auth group. They count toward membership quota. Sessions and Bearer tokens still require active login. Leaving the clinic removes the person from new selections. Never repurpose or delete historical links.
- The public compatibility value is `clinic_only`. Historical flags, manual columns, availability and overrides have no scheduling effect. Preserve the installed schema and original snapshots. Keep the existing web and API contracts and reject unsupported writes.

## Booking and transition

New visits require patient, date, local time, duration, qualified doctor and active room. Require an explicit doctor and room choice even for a sole option. Distinguish duplicate names by stable ID. Keep choices already made on the calendar. With missing resources, direct the manager to setup. Keep existing appointments accessible. Never manufacture assignments from names or past capacity.

Advice and the transactional writer use the same effective schedule. Lock the clinic before changing reservations, recheck actor and tenant authority, and validate the target in the clinic timezone. Reject invalid dates, ambiguous or nonexistent local times, intervals crossing midnight, unavailable resources and overlapping uses of either resource. Adjacent intervals are valid. A visit with incomplete assignments reserves one simultaneous place and any known resource. Capacity cannot exceed either available doctors or active rooms.

A notes-only change preserves exact snapshots, missing assignments, inactive resources and linked evidence. Allow ordinary creation for elapsed, ongoing or upcoming intervals. Record actual audit time. Do not auto-complete, charge or notify for stale visits. If reading after a confirmed commit fails, return the verified tenant row. For uncertain writes, prevent repeat submission and reconcile on the submitted date.

## Current appointment correction policy

Authorized appointment editors can correct supported visits across elapsed, ongoing and upcoming intervals through the existing schedule writer. The selected resources, working hours, overlap checks and date/time validation apply to the target interval. An authenticated edit proof is still required to exclude the appointment from its own slot advice. Accepted or scheduled treatment work requires an upcoming target. Existing visit lifecycle and encounter evidence rules continue to apply. A schedule correction records the previous and saved schedule in the appointment activity metadata with the actual actor and update time. Schedule configuration impact reports retain their upcoming-only resolution scope. Correcting a linked, completed, signed or paid visit writes an append-only scheduling revision with a required reason. The revision records clinic, visit, prior revision, actor, request terms, local times, timezone and UTC interval, and the effective resource with room and legacy chair evidence. The original appointment and clinical and financial evidence stay in place. An exact retry resolves the recorded revision. A stale prior revision or changed terms conflicts.

Calendar, dayboard, next-visit, appointment API, scheduling exports, resource checks, Schedule Impact and reminder claims use the effective schedule. Original encounter histories retain the original schedule. A corrected completed visit remains completed and releases its future working slot. Queued confirmations and reminders recheck the schedule revision under the existing claim lock.

## Settings and evidence

Routine changes with no impact can save directly. Preview changes to clinic hours or room retirement that affect future bookings. Apply under the clinic lock, recheck permissions and dependencies, and require the current actor-bound proof and one explicit reason per retained visit. Reject stale, foreign, replayed or extra dispositions. Preserve appointment rows. Store byte-bounded audit parts with a compact pointer in one transaction. Missing or incompatible parts cannot establish trusted evidence. Review retained exceptions against the current appointment tuple.

The authenticated edit exclusion is limited to the authorized clinic, actor and appointment for 15 minutes. Revalidate eligibility at use. Never trust a bare exclusion ID. Keep calendar, web and API behavior aligned. An appointment with an examination, prescription, performed procedure or charge cannot be overwritten as an unlinked visit.

Clinical creation verifies clinic and patient, locks the original booking and amendment head, then checks both displayed provider and revision. Record the selected treating person and name separately from creator, signer, booking and payee. A change of compensation cannot alter clinical attribution. Leave unattributed historical rows unknown. Payroll association requires an explicit scoped employee choice. Preserve distinct salary and split-payment evidence.

## Release boundary

Follow the [operations runbook](../OPERATIONS_RUNBOOK.md). Validate exact parent types, keys, indexes, foreign keys and installed migration history before DDL. Rehearse first application, reentry, partial-schema refusal and record preservation. Do not infer ownership from compatible or empty objects. The additive migrations refuse destructive rollback. Use the verified recovery procedure and preserve original audit and customer records.
