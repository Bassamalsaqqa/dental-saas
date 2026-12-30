# DENTA+ Studio review

The [December 30 completion record](completion/README.md) and [journey register](journeys.csv) supersede aggregate counts in the earlier reports. The [gallery](completion/gallery.md) contains 46 synthetic images with 17 pairs. Each note describes whether the data, action or viewport changed. The [browser ledger](completion/browser-runs.csv) records failures and repeats by engine.


**[Open the follow-up gallery, findings and retest results](follow-up/README.md)** · [Current acceptance register](journeys.csv)

## Original comparison through 6b382afd

These screenshots show the native CodeIgniter application after sign-in with synthetic data. Open an image to inspect the full resolution. The previous design is from `63f44263`, which includes PR #48.

## Desktop

**Clinic details in Arabic** at 1528 × 732. The operator can switch between six named sections. The two support actions have different permissions and consequences. The unavailable billing message reflects a limitation in this test installation.

![Arabic platform clinic details](new-clinic-ar-1528.png)

**Today in English** at 1440 × 988. Reception sees the next appointment and can open the patient, edit the visit or inspect its details.

![English reception workspace](new-today-en-1440.png)

## Phone comparisons

| Screen | Previous | Studio |
| --- | --- | --- |
| Clinic details | ![Previous Arabic clinic](base-clinic-ar-390.png) | ![Arabic clinic overview](new-clinic-ar-390.png) |
| Today | ![Previous English Today](base-today-en-390.png) | ![English Today](new-today-en-390.png) |
| Book a visit | ![Previous Arabic booking](base-book-ar-390.png) | ![Arabic booking](new-book-ar-390.png) |
| Patient | ![Previous English patient](base-patient-en-390.png) | ![English patient](new-patient-en-390.png) |
| Receive payment | ![Previous Arabic payment](base-payment-ar-390.png) | ![Arabic payment with preview](new-payment-ar-390.png) |

## Review scope

- The [route comparison](routes.csv) checks the supplied route list with PR #48 against the registered handlers. The [view inventory](surfaces.csv) distinguishes direct edits from shared styling and includes partials.
- The [layout checks](layouts.csv) cover 206 captures in 33 states, including 186 paired with the previous version. Each state has English and Arabic captures at 390 and 1440 pixels. Nine have additional 320, 768, 1100 and 1366 pixel checks. The five additional clinic panels have no direct baseline.
- The [acceptance checklist](journeys.csv) separates evidence from outstanding work. A rendered page or a matching route cannot verify an entire business workflow.
- The [performance samples summarized by route](timings.csv) use two warmups and 15 signed-in Arabic navigations per version in Chromium at 1440 × 920. PHP timing starts after the initial local socket checks and includes subsequent verification. The nearest-rank p95 of 15 observations is the maximum. Interception disabled caching and blocked external fonts on the baseline. Studio loads its fonts locally. Query counts stayed level on these five main requests. Median page load increased by 20–38 ms. Production speed remains unverified.

## Workflow checks

A receptionist submitted a 45-minute consultation once. After restarting the isolated database, a fresh session displayed the matching date, time, doctor and room in English and Arabic. A manager posted ILS 75 cash against ILS 8,600. The preview, reopened balance and stored balance agreed at ILS 8,525. The payment screenshot shows a subsequent preview for the remaining amount. No second payment was sent.

The appointment route tests cover replay, concurrent changes, access denial, checkout and rollback. The compact patient tests cover the paginated ledger, focus on return, and preserving active edits. The CSV regression checks the original controller snapshots and PR #48's effective payment method and account. It does not change the controller.

## Outstanding evidence

The WhatsApp overview returned HTTP 500 on both versions because this synthetic installation lacks the notification attempts table. Platform invoice data was unavailable. The signed-in calendar role redirected. A separate synthetic role exercised both calendar aliases in the route suite. Two mobile browser runners require a dedicated TCP fixture. Their PHP rendering tests passed on isolated sockets.

Full visual parity, all roles, every recovery and error state, simultaneous financial settlement and correction, signed clinical records, end-to-end printing and exports, physical devices, assistive technology and staff observation remain open. No live installation was used.
