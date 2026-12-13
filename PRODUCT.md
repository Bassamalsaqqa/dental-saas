# Denta+

Arabic/English multi-tenant dental clinic operations on CodeIgniter 4, PHP, MySQL/MariaDB and native Studio views. Reception manages patients and visits; clinicians use charts, examinations, treatment, prescriptions and clinical evidence; finance and inventory staff use existing ledgers and stock workflows. Clinic owners and Control Plane operators have distinct authority. Kiosk check-in has its own privacy scope.

The app is deployed and working. This campaign improves correctness, discoverability, workflows, responsiveness and developer experience; it does not restart a frontend rebuild or invent payroll/accounting policy. [WORK_PROGRAM](docs/WORK_PROGRAM.md) is the current task register; [PROJECT_STATE](docs/PROJECT_STATE.md) identifies the installed release. [DESIGN](DESIGN.md) and the shared Studio components guide presentation.

Question every task flow and default against actual user needs and canonical source. An older nontechnical operator should find the task, understand what will happen, finish it and find its history. Preserve supported capabilities, tenant/RBAC enforcement, calculations, signed records and payment history. Source services and settings own facts and mutations. Missing rules require an explicit decision, not fabricated defaults.

Existing layouts and historical acceptance describe their source/time. They do not compel new work to preserve confusing navigation or composition. Deployment, migrations and feature activation retain their separate authorization gates; see [AGENTS](AGENTS.md).

## Permanent workflow contract

This is the single product specification. Preserve these decisions across modules and record an explicit owner decision here before changing them. Component documentation explains implementation. Security, clinical, financial and release contracts continue to govern their domains.

- Let people start from the patient, schedule, bill or stock record they are working on. Show frequent permitted actions directly, secondary actions under a labelled control. Preserve filters, selected date, focus and return destination. Keep one navigation level and avoid reloading the current section or discarding edits.
- Keep ordinary tab changes in place and preserve keyboard focus. Allow intentional deep links to move to their target. Keep all permitted sections directly reachable.
- Set up clinic hours once. Let managers add a doctor with an eligible role, return to Hours, add a room and see what remains before changing booking policy. Doctors follow them unless an override is needed. Keep staff, rooms and hours within reach. Save routine changes directly. Show conflicts and require a clear choice when visits are affected. Preserve existing appointments, evidence and clinician attribution. Never silently assign resources or change a clinic’s booking policy.
- Distinguish actions with filled semantic colors against their actual surroundings. Avoid permanent button outlines and inset strokes. Preserve visible keyboard focus and input boundaries. Verify text, icons, hover, pressed and disabled states on rendered pages.
- Use familiar icons and meaningful accessible names. Pair ambiguous actions with text. Support keyboard, touch, dark and light surfaces, RTL and LTR. Keep errors distinguishable. Keep dates and statuses compact and let names and descriptions wrap.
- Start paged lists at 100 records. Bound server reads, preserve sorting and offer previous and next. Browse authorized choices before typing and search in either language. Retain selections through validation. Show distinct loading, empty and retry states.
- Start account statements with all recorded history. Dates are optional. Screen, print and export use the same account, currency, scope and totals across pages. Distinguish an obligation from a payment and recorded funds from profit. Never infer employee identity from a name.
- Use short actionable English and natural Palestinian Arabic, including فلترة for filtering. Explain what the user can do next. Keep technical implementation terms out of ordinary tasks.

### Acceptance

Use the inspected canonical tests and isolated SQL preflight. On populated synthetic data, exercise receptionist, clinician, administrator and restricted roles in English and Arabic at phone, tablet and desktop widths. Browse, search, select, save, reopen and check persisted values and denials. Reconcile statements against dated source rows and print/export. Run the [rendered checks](tests/regression/StudioWorkflowBrowser.js) on each relevant loopback page after loading and [interaction checks](tests/regression/StudioInteractionBrowser.js) on supported workflows. Check scrolling, direct actions and stale account controls after switching. Investigate every returned failure and record coverage gaps in [WORK_PROGRAM](docs/WORK_PROGRAM.md).
