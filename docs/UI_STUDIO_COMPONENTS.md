# Studio components

Use [Product](../PRODUCT.md) for workflows and acceptance, [Design](../DESIGN.md) for presentation and the [work register](WORK_PROGRAM.md) for gaps. Studio implements shadcn patterns in native CI4 views, CSS and JavaScript. Keep pinned Tailwind, server rendering, escaped values, trusted partials and safe DOM APIs. Keep [theme activation](../app/Config/StudioThemes.php) separate from styling. Exclude print, signed evidence and diagnostic chart paint from screen overrides.

## Navigation and focus

[Clinic](../app/Views/layouts/studio.php) and [Control Plane](../app/Views/layouts/studio_control_plane.php) share a [toolbar](../app/Views/layouts/partials/studio_toolbar.php). The clinic shows up to four permitted links, prioritizing Today, Visits, Patients and Money. [PlatformNavigation](../app/Libraries/PlatformNavigation.php) supplies platform links and search destinations. More groups the rest and marks an active section. Keep clinic identity, global mode and impersonation explicit. Preserve separate CSRF actions for switching clinics, leaving the platform and ending impersonation.

- [Shell CSS](../public/assets/css/studio.css) places the same links in a 232px sidebar from 1280px, on the right in Arabic. The compact preference stores one boolean on this browser. From 801px, collapsed and medium layouts move the shortcuts into the labelled menu when there are secondary groups. Without native popover support or JavaScript, the initial shortcut list remains in place. At ≤800px, only routes marked `.with-dock` can pin navigation to the bottom of the viewport. This requires popover support, at least 18rem width and 34rem height. Without scripting keep navigation in flow.
- [Form CSS](../public/assets/css/studio-forms.css) makes direct `form > .task-actions` sticky at ≥34em screen height and ≥18rem form width. New intake stays in flow in registration containers ≤29rem.
- [studio.js](../public/assets/js/studio.js) measures dock and impersonation banner clearance and scrolls covered clinic fields above sticky actions. Test wrapped Arabic labels, safe areas, keyboard, zoom and short screens. Preserve the skip link and visible focus. `StudioReturnFocus` must respect a newer focus choice.

## Shared controls

Find these files under [views](../app/Views/), [scripts](../public/assets/js/) and [styles](../public/assets/css/). Use paired EN/AR keys for visible and accessible names.

| Owner | Contract |
| --- | --- |
| `studio-controls.css`, `studio-controls.js` | Native date, time and file inputs, checkboxes for multiple choices, switches for preferences. Use labelled popovers for secondary actions. Support Escape, keyboard movement and RTL anchoring. |
| `studio_password_controls.php`, `studio-access.js` | Mask initially and on submit. Keep paste, autocomplete and selection. Change the localized Show/Hide name without `aria-pressed`. |
| `studio-forms.js`, `.form-field` | Preserve names, defaults, required state and submitter. `studio-controls.js` associates escaped errors with fields using `aria-invalid` and `aria-describedby`. Reveal hidden errors and focus the visible input. Disclosures retain values. Never reinterpret unchecked historical medical answers. |
| `studio-patient-picker.js` | Browse and search authorized options in one keyboard listbox. Submit the original select. Distinguish matches by code and confirmed ID. Typing cannot commit a new identity. Escape closes the picker first and restores a preserved selection. Clinic search uses session `/api/search/patients`. |
| `studio-grid.js`, `studio-loading.js` | `StudioGrid.refresh(root)` prepares affected tables without fetching. Respect explicit widths and expose clipped values. Call the cleanup returned by `StudioLoading.begin`. Initial skeletons wait 300ms. Abort or version stale reads, label previous results during refresh and clear protected rows on denial. |
| `studio-dialogs.js`, `studio-native-create.js`, `app-drawer.js` | Use named dialogs for short tasks, drawers for contextual edits and full pages for complex work. Mount only server-selected templates. Keep native form routes, focus containment, explicit discard and opener return. Name the subject and consequence in `StudioDialogs` prompts. Cancel sends nothing. |

[Workflow navigation](../app/Views/components/studio_workflow_navigation.php) filters money, partner and report links. Reuse the [clinical registry](../app/Views/components/studio_clinical_registry.php), [platform directory](../app/Views/components/studio_platform_directory.php) and [record action dialog](../app/Views/components/record_action_dialog.php) with their own permissions, list context and recovery paths.

## Handoffs and recovery

- **Reception.** `studio-create-dialog.js` keeps save and save-and-book distinct. Start intake with phone, allow a shared number and retain the confirmed patient and selected date after booking failure. Use the same booking fields for missing setup. Preserve existing visits.
- **Today.** `studio-today-transitions.js` moves the selected row’s actions into the visit pane or a sheet at ≤62rem. Selection never changes status. Keep appointment ID, revision, expected stage and server-resolved encounter action together. On conflict review the actual person and stage. Restore row focus on dismissal. FullCalendar 5.11.3 starts in `listDay` below 680px of calendar width.
- **Patient.** `studio-patient-sections.js` updates same-patient return targets. `history_runtime.php` owns tabs and filters. Preserve manual activation, direction-aware arrows, Home/End, ledger pages and deep links. Keep clinical drafts and signatures distinct. In `studio-contract-builder.js`, chart findings remain suggestions until explicit, revision-checked edits.
- **Writes.** Use `studio_csrf_runtime.php` for token refresh and `studio_context.php` for rendered context. The context marker detects changes, never selects a clinic. Capture successful fields before locking. Restore values and disabled states on recognized rejection. On denied or uncertain creation, record or money results, block resubmission and offer a safe review path. Keep replay identity. Focus recovery without unlocking pending work. A browser lock alone cannot prevent cross-tab duplicates.
- **Money.** `studio-finance-task.js` coordinates payments, refunds and payouts. Show the actual account, invoice, currency, due, method, received amount and remainder where applicable. Preserve historical rates, receipt-time balances and server calculations. `receipts_today.php` separates clinic-day cash from all receipts and links to source rows. Keep report scope before totals and verify print and export.
