# PERF-01 HTTP tranche

Measured application at `09f7476dd63f9e96c2855653ddfb4e537f7f7a42` on shared Linux x86-64 (i7-4700MQ, PHP 8.4.29, CLI server, OPcache off). Use the same stopped private December profile and disposable MariaDB distribution as provider-live. No browser, Node, asset requests, proxies, static cache, fake session or finance writes. The collector requires Linux procfs, ss, PHP and Python 3. Run from this directory with MARIADB_BASE set to the private distribution's usr directory. Use a new output directory each time.

```sh
python3 -B -m unittest test_collect
python3 -B collect.py /private/new-output-directory
python3 -B collect.py /private/new-output-directory --summary
```

The summary command only reads numeric cells and writes summary.json. Require both verified manifests and all 16 cells with 30 successes each before comparing. A failed sample stops the run and counts as a failure in its partial cell. Setup and verification errors also stop collection. No automatic retry. A retained scratch warning requires independent inspection. The visible-thread cutoff is a conservative local heuristic after observed fork refusals. It cannot guarantee future capacity.

## Workload and checks

Each fresh copy has a new operator with view grants for patients, appointments, inventory and finance, one active membership and a real form login. A second clinic has one foreign patient and one supplier sorting before every local partner. The collector checks concealment and absence of foreign markers. Verified manifests contain SHA-256 of ID-ordered JSON rows for each listed table, main then foreign, compared before login and after sampling. These are within-run checks including generated IDs and any automatic timestamps. Authentication, audit and session writes are outside those hashes.

* Main clinic has 100 or 10,000 active synthetic patients and equally many active suppliers inserted in reverse name order. Zero guest providers because creating their payout history would require finance writes. No bills, activity or balances. The POST checks both counts, draw, every ordered name, type, status, activity and zero balance on the first hundred and probes the last page. GET checks the directory shell only.
* One focus patient has 24 or 305 completed consultations, one per day backwards from 2026-01-01 at 09:00. Others have none. GET checks identity and the exact ordered timeline notes. An excluded probe walks all older pages using returned cursors and compares each slice to the generated sequence. This isolates appointment history. Mixed clinical, financial and file history, ties, search, alternate permissions and guest aggregation remain unmeasured.

## Reading the numbers

Each uncompressed loopback request uses a new TCP connection. Cold starts a fresh PHP process before timing, reusing the authenticated private file session and running database. Warm continues on the last worker after one discarded same-route prime. No OS or database cache flush. Route order is patient default, timeline, providers shell, then directory POST with length 100. Login, probes, priming and process startup are excluded.

Summary arrays give median, nearest-rank p95 (29th of 30) and maximum over successful samples. Time units are milliseconds. Client wall covers request through body read. TTFB uses a one-byte socket peek. Bytes count body only. Guard includes router bootstrap and copy verification through DBQuery hook registration. App runs from there to the PHP shutdown callback. Query time sums reported CI DBQuery durations, errors count events reporting errors. Neither covers guard queries or direct driver calls. Peak allocated PHP bytes include bootstrap. Shared host scheduling and file caches can affect results. No browser, compressed transfer, mobile, field or production inference.
