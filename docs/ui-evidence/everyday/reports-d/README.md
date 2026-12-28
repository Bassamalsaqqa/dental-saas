# Reporting evidence at a6635a7b

[Installed state](../../../PROJECT_STATE.md) records a9f99281 and 88 migration records. [Work register](../../../WORK_PROGRAM.md) distinguishes the 11 historical deferrals from later source changes. Neither supplies the complete installed class list. No target was accessed. An off switch does not establish table absence. The following source inventory cannot authorize DDL or name the exact missing set.

## Report reconciliation

A report viewer with financial reporting rights can open today's patient receipts and drawer from Reports with one link when also authorized to view Finance. The normal period and legacy finance URLs remain available. Statements retain full history. Gross incoming entries count positive direct and settlement entries, including supplier returns and reversed expenses. This is different from the corrected incoming side in financial analysis. A positive supplier void belongs to gross detail even though it corrects an outgoing payment. The old detail filter lost that row. The new reader checks the signed value of each selected key.

The synthetic case in `tests/standalone/ReportDayReconciliation.php` uses ILS 100 cash and 200 card from patients, a 40 supplier return by bank and a 20 cash refund. Daily patient gross and net are 300 and 280. Incoming across methods is 340. Cash received and cash movement are 100 and 80. Net movement across all methods is 320. The real count script in `tests/js/FinanceDayCount.cjs` withholds expected cash until opening is verified. With 50 opening and 130 counted it shows 130 expected and 0 difference. These tests exercise projections and controls with synthetic inputs independently. They do not exercise SQL retrieval or a saved count.

## Follow-up on unused report reads

Run `php -n tests/standalone/ReportReadParity.php` from the checkout root. The synthetic controller fixture counts monthly and age aggregate requests and explicit count calls. Compared with the first integrated D controller, the overview, appointment and treatment screens each skipped one monthly aggregate. The patient screen skipped the date-of-birth aggregate and one registration count. Its grouped registration total includes null gender. The examination screen still loads its visible monthly series. The overview CSV skips monthly registration data. Chart clients keep all series and age groups.

A paired check using the same fixtures and templates with each controller produced identical HTML and chart JSON for all five report types in English and Arabic, January 15 through March 3, 2026. These are mock read counts. SQL execution and wall-clock improvement remain unverified.

## Matched render measurement before the follow-up

Run `python3 -B docs/ui-evidence/everyday/reports-d/measure.py` at checkout root. PHP 8.4.29 with -n, 30 alternating pairs, fifth warm repeat per process and locale. Same mocked appointments controller dependencies and 300 synthetic choices. Only the report controller and content template vary. Size is uncompressed fragment bytes. Times are elapsed PHP fixture rendering in milliseconds using nearest-rank p95. No failed samples.

| Locale | Bytes before → after | Median before → after | p95 before → after |
| --- | --- | --- | --- |
| EN | 40,624 → 15,351 | 2.170 → 1.580 | 3.372 → 2.434 |
| AR | 41,868 → 16,608 | 2.091 → 1.591 | 3.366 → 2.794 |

The fixture observed one fewer directory preload and one fewer detail count in each case. The authorized remote picker requests five choices on opening. The reports-only local picker retains its bounded set. The overview reuses the grouped examination count and two activity detail counts. Snapshot setup and transaction completion add database work. No net SQL, browser or hosting speed claim follows. No shipped JS, CSS or dependencies were added or retired.

The pinned perf-http donor lacks its data directory. Matched HTTP, SQL, memory, session contention, concurrent operators, mobile and print trials and full storage recovery remain unverified. Subsequent integrated checks ran ReportPagingTest and BookingCurrencyReviewTest on fresh and expanded synthetic storage. Both passed 12 tests with 1,889 assertions, including interrupted export and snapshot concurrency. Recheck against a verified synthetic donor and approved runtime. No index or early session unlock is justified by these results.

## Storage identities and prerequisites

The first table covers the source candidates since the historical [M2-C inventory](../../../M2C_RELEASE_PROCEDURE.md), plus the two out-of-discovery directories. Paths are relative to app/Database. The default directory is Migrations. CI4 MigrationRunner::getObjectUid combines version and class. Keep both 030000 identities distinct. An authorized future comparison must match namespace, group, version and class, then check actual columns, indexes and constraints. Do not use a version-only join or infer deployment from counts.

| Source identity | Disposition and evidence to close |
| --- | --- |
| 2026-09-26-000001_AddDynamicDoctorScheduling | Retain booking identities. Verify qualified doctor links and old appointments. ClinicSchedulingSettings returns clinic_only for supported clients. Do not revive legacy modes. |
| 2026-10-21-190000_CreateInvoiceCorrectionLedger | Complete before activating corrections. Prove seven tables, permission, replay, historical positions and forward recovery. |
| 2026-10-22-150000_ScopePatientEmailUniqueness | Hold for registration. Check clinic ownership and duplicates before replacing the global index. Retain valid cross-clinic matches. |
| 2026-10-22-160000_CreateAttachmentVariants | Hold for file viewers. Verify private derivation, failures and orphan reconciliation without replacing originals. |
| 2026-10-22-170000_CreateFinanceCheckoutRequests | Complete checkout replay before activation. Verify concurrent retries and rollback with cashier grants. Preserve used keys. |
| 2026-10-22-180000_CreateAppointmentContactNotes | Hold for reception. Verify append-only history, author and tenant scope before enabling notes. |
| 2026-10-22-190000_AddClinicalChargeAppointmentIndex | Hold for clinical charge queries until comparable plans justify online DDL. |
| 2026-10-28-120000_CreateStudioThemeHistory | Hold for appearance settings until history, permissions and fallback pass. |
| 2026-10-29-120000_WidenTreatmentTypeStorage | Retain. Runbook records deployment. Never narrow historical values. |
| 2026-10-29-180000_CreateFinanceSettlementRequests | Retain cashier operation evidence. Check exact schema, locked revision and completed replay before any writer change. |
| 2026-12-02-000001_AddClinicSchedulingRooms | Retain named rooms. Compare bookings and historic labels before retiring compatibility. |
| 2026-12-02-233000_AllowNonStaffContractActivityActor | Hold pending activity actor metadata and signer audit checks. Never attribute a kiosk action to staff. |
| 2026-12-13-000001_OptionalDoctorLogin | Retain doctor identity independent of login. Verify memberships and booking access. |
| 2026-12-13-000002_ClinicalDoctorAttribution | Retain clinical attribution. Verify original signers and unknown historical doctors. |
| 2026-12-13-000003_LinkDoctorEmployees | Retain explicit payee links. Check salary and share reconciliation independently. |
| 2026-12-20-000001_ScopeRoleNamesToClinic | Register records pending. Check cross-clinic duplicates and rollback conflicts before approval. |
| 2026-12-22-000001_LinkStandaloneReceipts | Retain. Installed batch 66. Pause new writes if needed and preserve link-aware readers. |
| 2026-12-26-230000_AddSubscriptionGrace | Hold for operators. Check existing plans gain zero days and nonzero history survives recovery. |
| 2026-12-27-010000_CreateFinancePeriods | Hold for finance managers. Prove close, reopen and concurrent posting under the clinic lock. |
| 2026-12-27-020000_AddProviderEarningBasis | Hold for clinician agreements until each basis and historical terms reconcile. |
| 2026-12-27-030000_KeepInvoiceLinePrice | Hold for billing. Verify null preserves old charges and changed prices persist exactly. |
| 2026-12-27-030000_RecordProviderDifferences | Hold for finance. Reconcile repayments, offsets and partial column installation. |
| 2026-12-27-040000_AddScopedFinancePermissions | Hold for managers. Verify new permission identities without granting existing roles. |
| 2026-12-27-050000_KeepClinicalVersions | Hold for clinicians. Verify previous content, actor, tenant and signed history after restart. |
| 2026-12-27-060000_KeepTreatmentEarningTerms | Hold for clinicians. Compare completion terms by treatment without inferring old agreements. |
| 2026-12-27-070000_AddClinicMembershipRoles | Hold for membership administrators. Verify secondary grants, conflict handling, revocation and old-reader behavior. Preserve nonempty assignments. |
| StagedMigrations/2026-12-09-190000_CreateClinicEmployeePayees | Retain staged identity. Salary switch recorded on. Verify catalog and employee links before retiring compatibility. |
| StagedMigrations/2026-12-09-190001_CreateAppointmentScheduleAmendments | Retain staged identity. Amendment switch recorded on. Preserve original schedules and replay evidence. |
| StagedMigrations/2026-12-18-000001_WhatsAppProviderCalls | Hold for quota accounting. Verify call admissions and window boundaries before enabling transport. |
| StagedMigrations/2026-12-18-000002_WhatsAppStaffLinks | Hold for staff authorization. Check identity, revocation and clinic selection. |
| StagedMigrations/2026-12-18-000003_WhatsAppStaffCommands | Hold for staff operations. Verify replay, expiry and audit against current authority. |
| Proposals/OptionalPatientDetails | Complete nullable registration after definitions and no-phone clients pass. Preserve existing intake fallback. |
| Proposals/WalkInArrival | Complete after verifying queue columns, conflicts and recovery. Preserve existing bookings. |

## Operational switches

Recorded state comes from PROJECT_STATE. Other deployment values are unknown. A release gate can be retired only after every supported storage shape has crossed its prerequisites and the recovery window has closed. Retain history readers throughout.

| Owner and key | Classification and next dependency |
| --- | --- |
| ClinicOperations.linkedScheduleAmendments | On. Retain the write gate while old scheduling schemas remain supported. |
| ClinicOperations.employeeSalaryPayees | On. Retain until all salary writers require explicit compatible payees. |
| ClinicOperations.manualAppointmentContacts | Off. Hold for the contact ledger and audit trial. |
| FinanceCheckout.enabled | Off. Complete combined checkout under create and edit grants with replay. |
| FinanceCheckout.receiptLinksEnabled | On. Retain emergency write pause independently of reads. |
| InvoiceCorrections.enabled | Off. Complete correction ledger and old-reader recovery first. |
| MediaDerivatives.enabled | Unknown, source default off. Hold for variant storage and private file verification. |
| StudioThemes.enabled | Persistence off. Hold for theme history and access checks. |
| Clinic settings finance_auto_post_inventory_cogs | Retain the clinic choice. Verify stock usage cost posts once and stays separate from cash expenses. |
| Clinic settings kiosk_enabled | Retain subject to plan, PIN and clinic identity. Preserve patient choice and consent. |
| FinancePeriod close and reopen | Retain authorized clinic decisions when storage exists. Verify concurrent posting and explicit reopen grants. |
| Channel enabled_by_superadmin | Retain platform control independently of configured_by_clinic and validation. Outbound WhatsApp recorded off. |
| WhatsAppPolicyEditor suspended | Retain emergency pause and reason. Verify pending work before resuming. |
| WhatsAppTriggerCatalog appointment_reminder | Retain clinic and platform controls. Recheck due time and permission. |
| WhatsAppTriggerCatalog appointment_confirmation | Retain. Verify appointment changes and deduplication. |
| WhatsAppTriggerCatalog follow_up | Retain. Verify completed examination and consent. |
| WhatsAppTriggerCatalog no_show_follow_up | Retain. Recheck attendance before dispatch. |
| WhatsAppTriggerCatalog payment_reminder | Retain. Recheck unpaid balance and purpose permission. |

Plan entitlements remain distinct from release switches. PlatformPlanEditor::FEATURES enumerates appointments, finance, inventory, reports, finance_reports.enabled, exports.enabled, attachments.enabled, contracts.enabled, contracts.signature.enabled, kiosk.enabled, notifications.email.enabled, notifications.whatsapp.enabled, email_templates, audit_exports, chairside_notes and claims_hub. Retain existing plan values and verify consumers and permission checks individually before removing any choice. No unused path was proven safe to delete.
