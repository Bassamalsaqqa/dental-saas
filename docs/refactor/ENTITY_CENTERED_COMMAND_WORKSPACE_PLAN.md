# Patient actions

[Contextual drawers](../DECISIONS.md#2026-05-06---entity-workspaces-use-contextual-quick-create-drawers) use [existing patient forms](../../app/Views/patient/partials/context_quick_drawers.php). Keep identity visible, lock the patient, preserve return context and offer full pages for complex work. Follow [Studio](../UI_STUDIO_COMPONENTS.md) for layout, contrast, translations, escaped output and shared controls.

Submit examination, booking and treatment to `examination/store`, `appointment/store` and `treatment/store`. Payment and charge use `finance/store`. Enabled documents use `patient/{id}/attachments/upload`. Preserve web sessions, CSRF, tenant, permission, subscription, validation, activity and redirects. Leave calculations, payouts, suppliers, COGS and reconciliation in their modules. No new client API or parallel workflow.

## Regression checks

- Verify each permitted submission, denial, retry and full-page fallback. Open by button, move focus inside, close by button, Escape or backdrop and restore trigger focus.
- Mirror the whole identity badge in Arabic, isolate phone and number LTR, reuse patient tone with neutral fallback and avoid duplicate helper text.
- Verify EN/AR picker menus stack above drawer content. Reserve logical inline space for clear and arrow controls, including ILS and Arabic placeholders. Preserve these checks for legacy Select2 without adding it to Studio.
