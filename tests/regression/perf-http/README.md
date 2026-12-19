# PERF-01 HTTP tranche

## Signed-in workspace

[December 19 sample](workspace-100.csv) covers 20 HTML routes in English and Arabic on the local candidate based on `29d91adc`. The synthetic clinic has 100 patients, 100 suppliers, 24 visits for one patient and no populated bills or inventory. Follow the [isolated runner prerequisites](../../../docs/DEVELOPER_ONBOARDING.md) and run from the checkout root with the private `MARIADB_BASE` set.

```sh
DENTA_WORKSPACE_TIMING=1 python3 -B tests/regression/administrator/run.py --workspace
```

Each row summarizes 30 samples. Each pair uses the first (`cold`) and second (`warm`) GET on a fresh PHP process. The database, OS caches and authenticated session persist. Wall time includes loopback connection and body transfer. TTFB ends at the first response byte. PHP CPU uses Linux schedstat and includes instrumentation. Dashboard also checks staff context. Worker startup, subsequent data requests, browser paint and operator time are excluded. Compare only like fixtures and modes. Discard output if the page checks, snapshot or shutdown fail.

Linux x86-64, PHP 8.4.29 CLI server, MariaDB 11.8.6. The application and framework source digest was `388e0326e2e728a30896ddbfe31fab6590bed06dfc0130b16d503a821617c937` from `git ls-files --cached --others --exclude-standard -z -- app system | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum`.

## Earlier HTTP measurements

Measured application at `09f7476dd63f9e96c2855653ddfb4e537f7f7a42` on shared Linux x86-64 (i7-4700MQ, PHP 8.4.29, CLI server, OPcache off). Use the same stopped private December profile and disposable MariaDB distribution as provider-live. No browser, Node, asset requests, proxies, static cache, fake session or finance writes. The collector requires Linux procfs, ss, PHP and Python 3.11 or later. Run from this directory with MARIADB_BASE set to the private distribution's usr directory. Use a clean candidate and a new private output directory outside the checkout each time.

```sh
python3 -B -m unittest test_collect
python3 -B collect.py /private/new-output-directory
python3 -B collect.py /private/new-output-directory --summary
```

The committed baseline is historical. Its manifests predate teardown gating, paired counts, runtime provenance and run-bound file hashes. Its foreign probe allowed redirects and 403 responses. Preserve those bytes. The current summary command rejects legacy directories.

Collection and `--summary` validate the same 16 cells and two manifests. Each carries a run ID and filename. Each cell requires exactly 30 successful HTTP 200 samples with valid metrics. Partial cells and exception traces are diagnostics only. A manifest follows successful teardown and a cancellation check. Only the atomic `complete.json` record binds both profiles and the SHA-256 inventory. Regenerate the derived summary through validation before comparison. The hashes detect accidental substitution and do not authenticate a writer. No automatic retry. A retained scratch warning requires independent inspection. The visible-thread cutoff is a conservative local heuristic after observed fork refusals. It cannot guarantee future capacity.

Before boot, both sides of the stopped data copy must match the aggregate donor digest, including a second source read. Every PHP worker receives the verified launch PID as PERF_PID and PROVIDER_DB_PID for the separate router and shared copy checks. Both profiles must agree on candidate commit/tree, harness digest, platform, Python, PHP, database version and digests of column metadata, ordered indexes and migration rows. These checks exclude mutable index statistics and do not prove production parity.

## Workload and checks

Each fresh copy has a new operator with view grants for patients, appointments, inventory and finance, one active membership and a real form login. A second clinic has one foreign patient and one supplier sorting before every local partner. Login must redirect directly to the same-origin dashboard. The foreign patient must return 404 without Location or foreign markers, followed by a successful local patient read in the same session. Verified manifests contain SHA-256 of ID-ordered JSON rows for each listed table, main then foreign, compared before login and after sampling. These are within-run checks including generated IDs and any automatic timestamps. Authentication, audit and session writes are outside those hashes.

* Main clinic has 100 or 10,000 active synthetic patients and equally many active suppliers inserted in reverse name order. Zero guest providers because creating their payout history would require finance writes. No bills, activity or balances. The POST checks both counts, draw, every ordered name, type, status, activity and zero balance on the first hundred and probes the last page. GET checks the directory shell only.
* One focus patient has 24 or 305 completed consultations, one per day backwards from 2026-01-01 at 09:00. Others have none. GET checks identity and the exact ordered timeline notes. An excluded probe walks all older pages using returned cursors and compares each slice to the generated sequence. This isolates appointment history. Mixed clinical, financial and file history, ties, search, alternate permissions and guest aggregation remain unmeasured.

## Reading the numbers

Each uncompressed loopback request uses a new TCP connection. Cold starts a fresh PHP process before timing, reusing the authenticated private file session and running database. Warm continues on the last worker after one discarded same-route prime. No OS or database cache flush. Route order is patient default, timeline, providers shell, then directory POST with length 100. Login, probes, priming and process startup are excluded.

Summary arrays give median, nearest-rank p95 (29th of 30) and maximum over successful samples. Time units are milliseconds. Client wall covers request through body read. TTFB uses a one-byte socket peek. Bytes count body only. Guard includes router bootstrap and copy verification through DBQuery hook registration. App runs from there to the PHP shutdown callback. Query time sums reported CI DBQuery durations, errors count events reporting errors. Neither covers guard queries or direct driver calls. Peak allocated PHP bytes include bootstrap. Shared host scheduling and file caches can affect results. No browser, compressed transfer, mobile, field or production inference.

## F17 mixed-v1

Use `python3 -B collect.py --mixed-v1 NEW_DIRECTORY` then the same command with the existing directory and trailing `--summary`. Only complete.json authorizes reporting. Use identical harness bytes and donor for subsequent candidates. Run `python3 -B -m unittest test_collect test_mixed` offline first.

This separate synthetic workload adds one pending ILS 100 expense per supplier and one pending ILS 100 patient invoice per clinical identity with an unpaid fixed 20 share and 80 clinic share. Each size has N suppliers alternating with one staff doctor and N−1 guest snapshots. The excluded clinic has a supplier and guest with equivalent documents. A single earlier ILS setting proves each clinic's booking unit. No payments. Private lookup keys stay in scratch.

Only the first 100 rows of POST /providers/data are timed, using the cold and warm definitions above. Untimed checks include first and last pages, type scopes, search, limits and the current negative offset behavior (−1 returns the final row). Login, foreign patient denial, same-session recovery and the providers shell precede sampling. No restricted-role or browser coverage.

## F16 history-v1

Run the offline tests including test_history. Use the same supervisor and summary instructions with --history-v1. The size prefix is now the focus history length. Each clinic profile holds 2,000 local patients and suppliers, the same four grants, and one control record of each kind for both a local neighbor and a foreign patient. No financial documents. The focus has 6/8/6/4 or 101/103/101/20 examinations, appointments, treatments and prescriptions. Four per source per day backwards from 2026-01-01. The Python oracle sorts by descending day, ascending source rank and appointment seconds, then descending generated ID. Keys remain private.

Time default and timeline GET separately. Check all four rendered sections on every measured response. Untimed walks follow actual older and latest URLs, including timeline search for the single match at one-based position 205 in the large profile, empty batches and invalid inputs. HTTP does not exercise JS activation. Same timing and teardown definitions as above.
