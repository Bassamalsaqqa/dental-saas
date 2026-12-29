# J58 · Interactive workflow performance

The matched measurement series is in progress. The earlier runs remain separate. Full results and raw sample checks are required before integration.

## Benchmarks and reproducibility

The two builds compared here are [main at `63f44263`](https://github.com/Bassamalsaqqa/dental-saas/commit/63f4426330532c7e72818625579e2002ca94e2ec) and [Studio at `d8ad8d84`](https://github.com/Bassamalsaqqa/dental-saas/commit/d8ad8d843bd8d5a53399805fb24e4afef5562c5f). The earlier [sequential timings](../follow-up/README.md) cover different versions and browser settings. They do not enter this series.

The signed-in profiles use synthetic data. Each comparison uses the same browser build, CPU settings, viewport of 1440 × 920 px, Arabic application, UTC clock, reduced motion and record assignments. The harness supplies both revisions with the same local font families and equally sized font CSS. It preserves each build's own font requests. The server and browser run locally. No external fonts or live service calls are required.

| Task | User | Result checked after one click |
| --- | --- | --- |
| Patient | Receptionist | The selected timeline appears in the URL and on screen with 20 entries. |
| Booking | Receptionist | The patient chooser displays five authorized results. |
| Today | Receptionist | A 20-visit day shows the upcoming list and its selected tab. |
| Clinic | Platform operator | The access section is visible, selected and linked to the correct fragment. |
| Invoice | Practice manager | The payment amount is enabled at 8,525 with both server checks complete. This measurement submits no payment. |

### Timing definitions

- Load is the end of the browser load event. Usable is the first observed frame after DOM readiness and first contentful paint at which the target is enabled and passes hit testing. The browser sends a trusted click.
- Result is the first correct response on screen. Settled requires two more frames with the result, the entire document and the fonts ready. A separate observation captures the patient drawer's delayed requests. Instrumented traces are kept out of the sample pool.
- After warmup, each round uses a fresh context for each build, visits both builds cold and repeats both warm. The order reverses each round. Static assets have the same private caching policy. Cold visits have no cache hits. The warm run checks that the expected static assets are cached.
- Quiet rounds require background CPU at or below 25%, CPU pressure at or below 15%, full memory pressure at or below 2% and full I/O pressure at or below 10%. Select the first 20 complete qualifying rounds in each order for each task. Keep the remaining attempts and failures visible. No timing threshold selects individual observations.
- Each p50 is a median. The p95 is the nearest rank. For 40 pairs this is the 38th ordered value in each arm. The paired change is the median of the 40 within-round differences, which can differ from subtracting the two medians. Values above zero mean Studio took longer. Intervals use binomial order statistics.

This measures one local browser and does not estimate network latency, real device speed or a production service level. The [field protocol](field-review.md) covers device and participant observations.
