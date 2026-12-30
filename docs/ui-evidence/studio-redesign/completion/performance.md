# J58 · Time to use Studio

**The clinic task got faster. Booking took longer to show patient choices.** All five median cold loads completed sooner, but four tasks took longer to reach a fully settled screen. A faster load event alone would give the wrong picture.

[Navigation samples](performance-samples.csv) · [Medians, p95 and paired differences](performance-pairs.csv) · [Shared CSS and JavaScript](performance-shell.csv) · [Request measurements](performance-endpoints.csv)

All 1,152 navigations completed the requested action. The balanced set contains 800 navigations across five workflows, two cache states and two revisions. Each task has 40 matched pairs per cache state. The other 352 navigations remain in the file with their CPU, memory and I/O observations. All 200 metric rows were independently recomputed from the trial rows.

## What changed in the same trial

Values show the median paired change in milliseconds, except for queries. A negative time means the Studio task was faster.

| Task | Cache | Load | Usable | Visible result | Settled | Task queries |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Clinic | Cold | -49.2 | -8.5 | -24.2 | -24.1 | 0.0 |
| Clinic | Warm | -5.2 | -13.3 | -30.9 | -30.6 | 0.0 |
| Today | Cold | -35.8 | -14.3 | -10.0 | +30.6 | 0.0 |
| Today | Warm | +8.8 | -1.4 | -1.3 | -1.3 | 0.0 |
| Patient | Cold | -18.4 | +4.2 | +8.2 | +17.3 | -39.0 |
| Patient | Warm | -4.0 | -0.6 | -0.1 | -0.3 | -39.0 |
| Booking | Cold | -37.1 | +10.3 | +38.9 | +40.0 | +6.0 |
| Booking | Warm | +2.8 | +5.7 | +29.0 | +27.8 | +6.0 |
| Invoice | Cold | -5.8 | -3.5 | +15.8 | +36.8 | 0.0 |
| Invoice | Warm | +2.5 | +1.2 | +2.9 | -0.1 | 0.0 |

## Why the results differ

- **Booking.** The initial request still performed 28 queries. To prevent an in-flight result displaying patient data after access changes, the client [checks access again](https://github.com/Bassamalsaqqa/dental-saas/blob/907ed931ace142d57e19bcd4d07967825bdf9cf4/public/assets/js/studio.js#L282-L300) before it renders the choices. That adds a request and six queries. All-task PHP time rose by about 14–15 ms. Browser style work rose by about 10–13 ms. The additional Arabic medium and Latin bold font transfers total 108,048 bytes on a cold load. These costs can overlap. The permission check remains in place.
- **Today and Patient.** Showing useful controls before loading every face shortens the cold load event. On Today the correct list appeared 10 ms earlier, but the last font completed about 58 ms later. On Patient, deferring work until the relevant drawer opens avoided 39 queries on this task. The first cold result still took 8 ms longer. Inputs can be available while type or geometry is still changing.
- **Invoice.** The cold result took about 16 ms longer and the paired settled time increased by 37 ms. Style work increased by about 9 ms with the same number of queries. The warm paired settled change was under a millisecond. The cold tail remains material to users. No data here establishes a single cause for the variance.
- **Clinic.** The six-task overview produced a faster result and settled earlier under both cache conditions. These local results do not establish a production speedup.
- **Shared files.** The final login shell has 22,980 CSS and JS bytes against its 23,000-byte limit. Studio has 135,938 against 136,000. Both include the dynamically loaded font stylesheet. The grid script waits until a table is present. The measured clinic, invoice and patient loads avoided the create-dialog script. Only Today and booking requested it among these five tasks. The font files are included in transfer totals, separate from the shell limits.

## Scope of the runtime check

The main series measures the builds identified below. The final intake correction changed shared booking assets. It did not change the billing, clinical or clinic controllers. Additional signed-in runs verified the native time field, permission retirement and the dialog after cancellation at [`907ed931`](https://github.com/Bassamalsaqqa/dental-saas/commit/907ed931ace142d57e19bcd4d07967825bdf9cf4). Timings are attributed to the actual builds tested.

## Main and Studio values

Each cell reads main / Studio. Times are in milliseconds. The transfer and execution rows show medians. Query totals include the page and the requests needed to complete the task.

### Cold cache

| Task | Load p50 | p95 | Usable p50 | p95 | Result p50 | p95 | Settled p50 | p95 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 168.1 / 149.6 | 192.2 / 162.7 | 178.3 / 182.2 | 196.4 / 201.7 | 198.2 / 209.0 | 218.0 / 227.5 | 235.6 / 253.8 | 262.1 / 274.2 |
| Booking | 174.4 / 136.2 | 200.1 / 165.3 | 156.2 / 166.8 | 184.3 / 209.9 | 205.9 / 245.8 | 230.7 / 290.3 | 238.1 / 276.1 | 263.5 / 323.4 |
| Today | 251.1 / 216.2 | 274.1 / 235.1 | 272.9 / 259.8 | 304.3 / 286.9 | 289.7 / 279.2 | 323.8 / 310.4 | 319.1 / 345.1 | 342.7 / 383.6 |
| Clinic | 167.4 / 116.5 | 180.1 / 131.3 | 189.2 / 179.9 | 201.3 / 195.6 | 222.1 / 196.7 | 234.9 / 212.5 | 255.1 / 230.0 | 267.9 / 249.1 |
| Invoice | 156.3 / 150.5 | 166.4 / 162.8 | 196.5 / 193.5 | 216.3 / 217.1 | 316.2 / 334.9 | 357.0 / 360.9 | 417.0 / 496.8 | 520.4 / 592.5 |

| Task | Bytes | Requests | JavaScript ms | PHP ms | SQL ms | Document queries | Task queries | Long tasks |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 629,757 / 656,112 | 28 / 28 | 26.2 / 25.4 | 77.7 / 50.3 | 31.3 / 19.3 | 54 / 53 | 92 / 53 | 0.0 / 0.0 |
| Booking | 591,892 / 710,094 | 29 / 31 | 24.7 / 28.8 | 82.8 / 97.8 | 29.8 / 33.1 | 28 / 28 | 74 / 80 | 0.0 / 0.0 |
| Today | 815,693 / 857,944 | 27 / 27 | 24.8 / 29.0 | 59.4 / 60.0 | 24.8 / 24.8 | 50 / 50 | 50 / 50 | 1.0 / 1.0 |
| Clinic | 479,391 / 602,382 | 23 / 24 | 11.0 / 13.2 | 33.4 / 32.8 | 13.5 / 12.6 | 45 / 45 | 45 / 45 | 0.0 / 0.0 |
| Invoice | 669,174 / 712,795 | 26 / 27 | 22.5 / 23.4 | 82.1 / 87.2 | 35.9 / 38.6 | 58 / 58 | 90 / 90 | 0.0 / 0.0 |

### Warm cache

| Task | Load p50 | p95 | Usable p50 | p95 | Result p50 | p95 | Settled p50 | p95 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 101.5 / 99.8 | 115.4 / 112.7 | 133.2 / 133.7 | 146.4 / 142.9 | 150.2 / 150.3 | 163.1 / 160.9 | 183.0 / 183.6 | 196.3 / 192.9 |
| Booking | 75.9 / 79.5 | 85.3 / 95.5 | 111.8 / 113.2 | 124.1 / 143.9 | 152.7 / 177.6 | 169.6 / 210.6 | 185.7 / 210.7 | 202.7 / 243.7 |
| Today | 130.1 / 137.8 | 149.7 / 156.6 | 193.5 / 192.6 | 212.2 / 208.7 | 210.4 / 209.2 | 229.1 / 225.6 | 243.5 / 242.4 | 262.2 / 258.9 |
| Clinic | 82.2 / 76.8 | 93.6 / 90.7 | 126.0 / 111.8 | 145.4 / 127.9 | 159.4 / 128.4 | 179.0 / 143.9 | 192.6 / 161.7 | 212.0 / 177.1 |
| Invoice | 100.2 / 103.3 | 109.9 / 113.3 | 141.0 / 143.2 | 187.9 / 156.0 | 254.9 / 254.9 | 299.8 / 275.3 | 406.9 / 401.2 | 454.2 / 442.1 |

| Task | Bytes | Requests | JavaScript ms | PHP ms | SQL ms | Document queries | Task queries | Long tasks |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 124,687 / 109,999 | 2 / 1 | 13.0 / 12.2 | 80.6 / 50.3 | 33.0 / 19.8 | 54 / 53 | 92 / 53 | 0.0 / 0.0 |
| Booking | 80,376 / 82,571 | 3 / 4 | 8.7 / 11.1 | 76.0 / 94.0 | 27.9 / 31.4 | 28 / 28 | 74 / 80 | 0.0 / 0.0 |
| Today | 194,159 / 196,188 | 1 / 1 | 10.0 / 12.5 | 61.1 / 61.5 | 26.1 / 25.5 | 50 / 50 | 50 / 50 | 0.0 / 0.0 |
| Clinic | 59,851 / 66,106 | 1 / 1 | 5.2 / 7.6 | 33.8 / 34.1 | 13.0 / 13.0 | 45 / 45 | 45 / 45 | 0.0 / 0.0 |
| Invoice | 93,126 / 96,009 | 2 / 2 | 9.3 / 10.8 | 82.7 / 82.1 | 36.6 / 35.7 | 58 / 58 | 90 / 90 | 0.0 / 0.0 |


## Benchmarks and reproducibility

The comparison uses [main at `63f44263`](https://github.com/Bassamalsaqqa/dental-saas/commit/63f4426330532c7e72818625579e2002ca94e2ec). Patient, clinic and invoice use [`ad1fa941`](https://github.com/Bassamalsaqqa/dental-saas/commit/ad1fa9414da2c5d3a58be7ffe97ac05cbb8671fa). Today and booking use [`48144b07`](https://github.com/Bassamalsaqqa/dental-saas/commit/48144b07206446028367203541a4d8168344739f) after changes to the intake dialog. The sample file includes the candidate SHA for every navigation. The earlier [sequential timings](../follow-up/README.md) cover different versions and browser settings. They do not enter this series.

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
