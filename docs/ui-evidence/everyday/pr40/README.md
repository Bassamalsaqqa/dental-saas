# Daily clinic workflows in English and Arabic

These are 64 Chromium captures of eight authenticated synthetic tasks on the PR base `a6635a7b` and review candidate `03ef202b`. The later assistant and staff changes are outside these views. Open either image at full size. The patient, reference numbers, account and clinic are synthetic. Different identifiers are expected.

## How to read the evidence

The routed tests created independent fixtures on a loopback MariaDB 12.3.4 server and used PHP 8.4.29. Chromium rendered raw response bodies with local assets. Directory rows and payment context came from matching fixture endpoints. Other network requests were denied. Opening payment and correction, mobile navigation and keyboard focus were exercised in the browser. The booking image uses the appointment form reached from the patient. The staff image shows the primary role and additional duties. The platform image shows a healthy administrator. Each capture passed the document language and direction checks with zero horizontal document overflow and no uncaught page errors. Eight desktop captures exceeded a 1.6 second harness timeout on the busy host and passed with a 20 second timeout. This measures layout and selected interactions. It cannot certify load speed, screen readers, all permissions, physical devices or unaided use.

## Routed workflow timings

[Raw request samples](requests.csv) include five runs per language and revision for each workflow. The order was AB, BA, AB, BA, AB. Each sample used a fresh fixture. Durations are wall time in the CI4 feature harness, including routing, database work and response creation. They exclude network, browser paint and human time. Results retain the 10,476 ms base booking outlier and 647 ms candidate patient outlier. A separate exploratory run with competing browser work showed slower candidate medians on booking and payment. These small, variable samples do not establish an overall performance gain.

| Workflow and timed steps | Base median ms | Candidate median ms |
|---|---:|---:|
| Invoice → issue and submit 120 payment → reopen → verify 380 due | 139.5 | 139.7 |
| Patient registry → patient file → finances tab | 148.1 | 147.7 |
| One-day filtered financial report through rendered response | 66.3 | 64.9 |
| Patient file → booking form → available time → save → verify exactly one visit without an encounter | 200.9 | 185.5 |

## Collect a payment

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Collect a payment en 390 before](before-en-payment-390.png)](before-en-payment-390.png) | [![Collect a payment en 390 after](after-en-payment-390.png)](after-en-payment-390.png) |
| EN · 1366 | [![Collect a payment en 1366 before](before-en-payment-1366.png)](before-en-payment-1366.png) | [![Collect a payment en 1366 after](after-en-payment-1366.png)](after-en-payment-1366.png) |
| AR · 390 | [![Collect a payment ar 390 before](before-ar-payment-390.png)](before-ar-payment-390.png) | [![Collect a payment ar 390 after](after-ar-payment-390.png)](after-ar-payment-390.png) |
| AR · 1366 | [![Collect a payment ar 1366 before](before-ar-payment-1366.png)](before-ar-payment-1366.png) | [![Collect a payment ar 1366 after](after-ar-payment-1366.png)](after-ar-payment-1366.png) |

## Correct a selected payment

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Correct a selected payment en 390 before](before-en-correction-390.png)](before-en-correction-390.png) | [![Correct a selected payment en 390 after](after-en-correction-390.png)](after-en-correction-390.png) |
| EN · 1366 | [![Correct a selected payment en 1366 before](before-en-correction-1366.png)](before-en-correction-1366.png) | [![Correct a selected payment en 1366 after](after-en-correction-1366.png)](after-en-correction-1366.png) |
| AR · 390 | [![Correct a selected payment ar 390 before](before-ar-correction-390.png)](before-ar-correction-390.png) | [![Correct a selected payment ar 390 after](after-ar-correction-390.png)](after-ar-correction-390.png) |
| AR · 1366 | [![Correct a selected payment ar 1366 before](before-ar-correction-1366.png)](before-ar-correction-1366.png) | [![Correct a selected payment ar 1366 after](after-ar-correction-1366.png)](after-ar-correction-1366.png) |

## Navigate the patient registry

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Navigate the patient registry en 390 before](before-en-sidebar-390.png)](before-en-sidebar-390.png) | [![Navigate the patient registry en 390 after](after-en-sidebar-390.png)](after-en-sidebar-390.png) |
| EN · 1366 | [![Navigate the patient registry en 1366 before](before-en-sidebar-1366.png)](before-en-sidebar-1366.png) | [![Navigate the patient registry en 1366 after](after-en-sidebar-1366.png)](after-en-sidebar-1366.png) |
| AR · 390 | [![Navigate the patient registry ar 390 before](before-ar-sidebar-390.png)](before-ar-sidebar-390.png) | [![Navigate the patient registry ar 390 after](after-ar-sidebar-390.png)](after-ar-sidebar-390.png) |
| AR · 1366 | [![Navigate the patient registry ar 1366 before](before-ar-sidebar-1366.png)](before-ar-sidebar-1366.png) | [![Navigate the patient registry ar 1366 after](after-ar-sidebar-1366.png)](after-ar-sidebar-1366.png) |

## Open the patient account

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Open the patient account en 390 before](before-en-patient-390.png)](before-en-patient-390.png) | [![Open the patient account en 390 after](after-en-patient-390.png)](after-en-patient-390.png) |
| EN · 1366 | [![Open the patient account en 1366 before](before-en-patient-1366.png)](before-en-patient-1366.png) | [![Open the patient account en 1366 after](after-en-patient-1366.png)](after-en-patient-1366.png) |
| AR · 390 | [![Open the patient account ar 390 before](before-ar-patient-390.png)](before-ar-patient-390.png) | [![Open the patient account ar 390 after](after-ar-patient-390.png)](after-ar-patient-390.png) |
| AR · 1366 | [![Open the patient account ar 1366 before](before-ar-patient-1366.png)](before-ar-patient-1366.png) | [![Open the patient account ar 1366 after](after-ar-patient-1366.png)](after-ar-patient-1366.png) |

## Book from the patient file

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Book from the patient file en 390 before](before-en-booking-390.png)](before-en-booking-390.png) | [![Book from the patient file en 390 after](after-en-booking-390.png)](after-en-booking-390.png) |
| EN · 1366 | [![Book from the patient file en 1366 before](before-en-booking-1366.png)](before-en-booking-1366.png) | [![Book from the patient file en 1366 after](after-en-booking-1366.png)](after-en-booking-1366.png) |
| AR · 390 | [![Book from the patient file ar 390 before](before-ar-booking-390.png)](before-ar-booking-390.png) | [![Book from the patient file ar 390 after](after-ar-booking-390.png)](after-ar-booking-390.png) |
| AR · 1366 | [![Book from the patient file ar 1366 before](before-ar-booking-1366.png)](before-ar-booking-1366.png) | [![Book from the patient file ar 1366 after](after-ar-booking-1366.png)](after-ar-booking-1366.png) |

## Assign staff duties

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Assign staff duties en 390 before](before-en-staff-390.png)](before-en-staff-390.png) | [![Assign staff duties en 390 after](after-en-staff-390.png)](after-en-staff-390.png) |
| EN · 1366 | [![Assign staff duties en 1366 before](before-en-staff-1366.png)](before-en-staff-1366.png) | [![Assign staff duties en 1366 after](after-en-staff-1366.png)](after-en-staff-1366.png) |
| AR · 390 | [![Assign staff duties ar 390 before](before-ar-staff-390.png)](before-ar-staff-390.png) | [![Assign staff duties ar 390 after](after-ar-staff-390.png)](after-ar-staff-390.png) |
| AR · 1366 | [![Assign staff duties ar 1366 before](before-ar-staff-1366.png)](before-ar-staff-1366.png) | [![Assign staff duties ar 1366 after](after-ar-staff-1366.png)](after-ar-staff-1366.png) |

## Read the financial report

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Read the financial report en 390 before](before-en-report-390.png)](before-en-report-390.png) | [![Read the financial report en 390 after](after-en-report-390.png)](after-en-report-390.png) |
| EN · 1366 | [![Read the financial report en 1366 before](before-en-report-1366.png)](before-en-report-1366.png) | [![Read the financial report en 1366 after](after-en-report-1366.png)](after-en-report-1366.png) |
| AR · 390 | [![Read the financial report ar 390 before](before-ar-report-390.png)](before-ar-report-390.png) | [![Read the financial report ar 390 after](after-ar-report-390.png)](after-ar-report-390.png) |
| AR · 1366 | [![Read the financial report ar 1366 before](before-ar-report-1366.png)](before-ar-report-1366.png) | [![Read the financial report ar 1366 after](after-ar-report-1366.png)](after-ar-report-1366.png) |

## Review the clinic administrator

| Language and width | Base | Candidate |
|---|---|---|
| EN · 390 | [![Review the clinic administrator en 390 before](before-en-platform-390.png)](before-en-platform-390.png) | [![Review the clinic administrator en 390 after](after-en-platform-390.png)](after-en-platform-390.png) |
| EN · 1366 | [![Review the clinic administrator en 1366 before](before-en-platform-1366.png)](before-en-platform-1366.png) | [![Review the clinic administrator en 1366 after](after-en-platform-1366.png)](after-en-platform-1366.png) |
| AR · 390 | [![Review the clinic administrator ar 390 before](before-ar-platform-390.png)](before-ar-platform-390.png) | [![Review the clinic administrator ar 390 after](after-ar-platform-390.png)](after-ar-platform-390.png) |
| AR · 1366 | [![Review the clinic administrator ar 1366 before](before-ar-platform-1366.png)](before-ar-platform-1366.png) | [![Review the clinic administrator ar 1366 after](after-ar-platform-1366.png)](after-ar-platform-1366.png) |
