# Studio completion record · draft PR 50

The [58 journeys](../journeys.csv) are the acceptance register. [Open the illustrated comparison](gallery.md) or [inspect the capture manifest](images.csv). The draft spans the native CodeIgniter application, its existing views, shared Studio assets and tests. The public API and the session interfaces remain distinct.

## What the evidence establishes

- The calendar and expanded booking preserve the edited date and room. The supplied test changed from four of eight to eight of eight. On the isolated fixture the December 31 booking persisted once, at 09:00 for 37 minutes in Room 8. Two simultaneous 10:30 visits in different rooms were also read back from the calendar. The matching weekly images show those same visits.
- Search Back restores Arabic, Persian and mixed input, the selected file and page without writing search terms into browser history. The shared-number test distinguishes file AT-016. The signed-in chooser cleared on clinic or access changes, including when opened in another tab. An interrupted request no longer leaves a previous empty-result message.
- Waiting for confirmation and saving a payment are distinct states. The response-loss test read the committed payment over another connection before withholding the success response. Against 8,600.00 ILS due, 75.00 cash left 8,525.00 due and raised cash from 10,740.00 to 10,815.00. On replay there was one receipt and one cash movement. Approval, rejection, concurrent users, rollback and recovery are recorded separately in the register.
- An SMTP exception or unresolved earlier attempt holds retry even when a newer attempt has a definite failure. The dispatcher retires a stale unresolved claim and reconciles a recorded receipt before considering any new send. One original message under contention produced one linked retry, one charge and one local sink call. New attempts never went to a live provider.
- The supported platform billing workflow reconciled 100.10 USD less 40.05 USD to 60.05 USD across the invoice, list and overview. The historical refunded receipt and the paid row without evidence stayed unavailable for collection. There is no platform invoice dispute status or receipt reversal operation in this contract. No test or control was invented for those two actions.
- Chart testing covered all 32 stored keys, both languages, two versions and four print artifacts. Keep the original mapping pending clinician confirmation of arch orientation. Source keys are separate from FDI identifiers. Signed evidence and historical observations must remain unchanged.
- Numeric tests, browser tests and permission checks provide different evidence. Counts below overlap. Individual fixture cases should not be added together as independent journeys.

## Reproduction boundaries

Use a private disposable target with the project isolation checks, a marked synthetic database, test-only actors, isolated writable storage, and no production environment files. Verify the live database identity, owner marker, process, listener and scope before any mutation. The production-shaped and capable profiles are different. The latter includes a cold synthetic copy with clinical versions and subscription grace. The messaging checks use local doubles and a private mail sink. This work grants no operational authority.

The local browser runs used sandboxed Chromium with synthetic actors. Additional engine runs use intercepted fixture responses. They have no real messaging, payment or device authority. The earlier screenshots and the current screenshots came from different points in development. Each comparison states its record, interaction or viewport differences. Screenshot dimensions and hashes are in the manifest.

| Check | Evidence |
| --- | --- |
| Route contract | [Configured and observed handlers](bootstraps.csv) for 615 regular, 618 testing and 621 synthetic method/path pairs. Includes the PR 48 expense-correction route. |
| Source inventory | [344 views](../surfaces.csv) and [browser scripts](../scripts.csv) include direct edits, controller ownership, partial references and separately observed includes. Framework error surfaces, legacy compatibility shims and templates without a verified call site are retained and identified. A source reference alone gives no runtime credit. |
| PHP | Inspected package profile passed 403 cases and 6,048 assertions. Additional API, patient registration and kiosk coverage passed 74 cases and 951 assertions. Both previously skipped clinical cases ran on the compatible profile. |
| JavaScript | `node tests/js/run.cjs` passed 218 tests. The two database-dependent mobile runners passed six cases each under their separate checked profile. |
| Messaging | Latest signed-in and service checks passed 11 cases and 410 assertions. The Arabic channel filter matched the translated name on all 41 WhatsApp rows. The earlier check for a hard-coded English channel label was replaced with exact Arabic assertions on both rows and selected option. |
| Offline contracts | The Studio, clinic and report set passed 11 checks. The inventory, treatment and clinician set passed 11 more. Print/export resolution checked 22 route patterns, 50 supported verbs and 16 expected nonmatches. The API refund error suite passed six checks including 404 and 500 envelopes. |
| Health checks | `bash scripts/ci/saas_guardrails.sh`, PHP syntax checks and `git diff --check`. No new allowlist exceptions or regenerated Tailwind bundle. |

The package profile goes through `scripts/safe_test_runner.php --check-only` before the selected PHPUnit files. Browser runner examples include `node tests/regression/StudioSearchOffline.cjs` and `node tests/regression/StudioClinicOffline.cjs`. Use a sandbox-capable browser and existing Playwright installation. The appointment calendar fixture also needs the matching local FullCalendar dependency. Private harnesses and their credentials stay outside the repository.

## Remaining human checks

1. A receptionist should register two people sharing a phone, change a booking day and room, enter 37 minutes and recover a conflict. Record whether they could finish without coaching.
2. A cashier should identify the preview, handle lost confirmation, check the matching receipt and describe when a second payment would be appropriate.
3. A dentist should confirm all tooth labels and sides against the chart worksheet and the signed print copy. Check the historical narrative and addendum with representative clinical language.
4. On physical iOS and Android phones, repeat Arabic and English entry with the keyboard raised, zoom or large text, orientation changes, native date and choice controls, and screen reader navigation. Verify safe areas, bottom navigation, focused input and final actions. Include older users and document unaided task completion, errors and recovery.

These are separate from isolated engineering evidence. Keep PR 50 in draft. No merge, deployment, customer operation or feature activation was performed.
