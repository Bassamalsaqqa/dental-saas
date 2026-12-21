# React client boundary

[Onboarding](../DEVELOPER_ONBOARDING.md#architecture-boundaries) identifies the inspected source as `Bassamalsaqqa/Dentacare-Shell`. Verify remote, revision and support before import. Installed provenance remains unverified. Limit Lovable changes to UI source. Keep optional `frontend/` ignored, untracked and outside submodule or subtree management. This repository owns CI4, contracts and generated `public/app/`. Never hand-edit bundles.

Keep React mock-only pending approval. Use a shared [session App API](APP_API_ROUTE_INVENTORY.md) client. Reject alternate backends, Supabase, direct database or component requests, browser-stored tokens, Bearer and `X-Clinic-Id`. Keep authorization, clinical decisions, calculations and dispatch server-side. Exclude backend, rewrite, generated output and dependency changes from UI imports.

Before an authorized import, check Git state, npm and `package-lock.json` (no Bun lock), Vite 5.4.x, React SWC plugin and lovable-tagger. Lint, type-check and build in isolation. Keep Vite base `/app/`. Building with `outDir: ../public/app` and `emptyOutDir: true` clears tracked assets. Verify BrowserRouter basename `/app` with relative internal links and scan for forbidden clients, tokens and hardcoded prefixes.

Proposed order requires separate review per contract. Start with auth, bootstrap and clinic switching, review a proposed `GET /app-api/v1/patients/{id}/workspace` read model, then patient basics. Leave clinical writes, finance, files, roles and Control Plane until later. Retain server print, export and specialist workflows through parity.
