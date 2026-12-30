# J58 · Time to use Studio

**The clinic result appeared earlier. Booking took longer to show patient choices.**

[Navigation samples](performance-samples.csv) · [Medians, p95 and paired differences](performance-pairs.csv) · [Shared CSS and JavaScript](performance-shell.csv) · [Request measurements](performance-endpoints.csv)

Of 1,140 navigation attempts, 0 failed. The balanced set contains 800 navigations across five workflows, two cache states and two revisions. Each task has 40 matched pairs per cache state. The other 340 navigations remain in the file with their CPU, memory and I/O observations. The offline verifier checks all 200 timing and resource comparisons and reconciles 2,072 request rows with task totals.

## What changed in the same trial

Values show the median paired change in milliseconds, except for queries. A negative time means the Studio task was faster.

| Task | Cache | Load | Usable | Visible result | Settled | Task queries |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Clinic | Cold | -50.4 | -13.1 | -29.9 | -28.4 | 0.0 |
| Clinic | Warm | -3.1 | -1.9 | -19.6 | -19.0 | 0.0 |
| Today | Cold | -41.4 | -15.8 | -14.8 | +29.1 | 0.0 |
| Today | Warm | +9.1 | -0.5 | -0.7 | -0.6 | 0.0 |
| Patient | Cold | -22.4 | -0.2 | +7.5 | +16.4 | -39.0 |
| Patient | Warm | +0.9 | +0.1 | +0.3 | +0.1 | -39.0 |
| Booking | Cold | -38.9 | +14.2 | +42.8 | +42.0 | +6.0 |
| Booking | Warm | +0.6 | +0.6 | +24.6 | +25.2 | +6.0 |
| Invoice | Cold | -0.7 | +2.2 | +15.1 | +78.7 | 0.0 |
| Invoice | Warm | +4.0 | +0.5 | -0.3 | +3.7 | 0.0 |

## What affects the result

- **Booking.** Patient choices appeared 42.8 ms later cold and 24.6 ms later warm. A [fresh permission check](https://github.com/Bassamalsaqqa/dental-saas/blob/907ed931ace142d57e19bcd4d07967825bdf9cf4/public/assets/js/studio.js#L282-L300) after the response protects against changed clinic or role access. I retained it deliberately. The extra request uses six queries and took a median 12.6 ms of server time cold and 10.3 ms warm. The browser also spent 12.4 ms longer on cold style calculations. These observations do not isolate the cost of each change.
- **Today and Patient.** The first usable Today control appeared 15.8 ms sooner cold. Scheduling local fonts after first paint lets staff start earlier. The final font arrived after the Today result in 38 of 40 cold trials. The settled screen took 29.1 ms longer. Deferring work until a patient drawer opens removed 39 queries. The patient result still appeared 7.5 ms later cold. The warm difference was 0.3 ms.
- **Invoice.** The enabled amount with the correct balance and both server checks appeared 15.1 ms later cold. Settled time increased by 78.7 ms, including a 65.1 ms paired increase after the result was visible. The warm result was 0.3 ms earlier. Query counts were unchanged and the last font had arrived before the result in both arms. No single cause for this cold tail was established. The result concerns opening the payment form, not posting money.
- **Clinic.** The six-task overview returned the correct result 29.9 ms earlier cold and 19.6 ms earlier warm. Local timings cannot predict performance on a real phone.
- **Sampling.** Host pressure caused 31 pauses and one exit between trials. Resume verified the input digests. There were no browser interruptions. The two extra font faces account for 108,048 more cold bytes on Booking. The approved local typography and permission checks remain in place.

## When time changed

FCP is first contentful paint. The first three time columns split each navigation at the trusted click and the first visible result. The other columns measure activities that may overlap. Each entry is a median of paired differences in milliseconds. Medians cannot be added to recover the total. The last column counts trials where the final font finished after the result appeared, out of 40 for each build.

| Task | To click | Click to result | Result to settled | FCP | Last font | Style | Layout | Fonts later than result, main / Studio |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Clinic · cold | -12.8 | -17.6 | 0.0 | -16.0 | +6.2 | +8.0 | -20.8 | 0 / 0 |
| Today · cold | -14.5 | +0.6 | +42.3 | +8.0 | +51.8 | -2.1 | -0.7 | 0 / 38 |
| Patient · cold | +3.8 | +2.7 | +10.4 | -4.0 | +20.1 | +2.6 | +6.2 | 0 / 0 |
| Booking · cold | +12.2 | +29.1 | +0.1 | +12.0 | +51.2 | +12.4 | +0.4 | 0 / 0 |
| Invoice · cold | +4.4 | +12.0 | +65.1 | -4.0 | +3.8 | +8.3 | +9.2 | 0 / 0 |
| Clinic · warm | -2.4 | -16.8 | +0.2 | -8.0 | +5.8 | +5.3 | -3.6 | 0 / 0 |
| Today · warm | -0.5 | -0.1 | 0.0 | 0.0 | +26.9 | +13.2 | +9.8 | 0 / 0 |
| Patient · warm | +0.5 | -0.1 | -0.1 | 0.0 | +13.0 | +4.7 | +1.1 | 0 / 0 |
| Booking · warm | +2.9 | +29.1 | +0.1 | +2.0 | +10.5 | +10.7 | +1.5 | 0 / 0 |
| Invoice · warm | +0.7 | -1.8 | +1.9 | +8.0 | +15.2 | +10.6 | +1.6 | 0 / 0 |

- **Shared files.** The final login shell has 22,980 CSS and JS bytes against its 23,000-byte limit. Studio has 135,938 against 136,000. Both include the dynamically loaded font stylesheet. The grid script waits until a table is present. The measured clinic, invoice and patient loads avoided the create-dialog script. Only Today and booking requested it among these five tasks. The font files are included in transfer totals, separate from the shell limits.

## Main and Studio values

Each cell reads main / Studio. Times are in milliseconds. The transfer and execution rows show medians. Query totals include the page and the requests needed to complete the task.

### Cold cache

| Task | Load p50 | p95 | Usable p50 | p95 | Result p50 | p95 | Settled p50 | p95 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 167.2 / 145.0 | 181.3 / 157.9 | 178.7 / 178.8 | 193.2 / 191.3 | 198.3 / 207.4 | 217.3 / 219.1 | 233.6 / 253.8 | 255.6 / 266.3 |
| Booking | 173.6 / 138.6 | 189.9 / 154.5 | 155.8 / 167.9 | 183.2 / 185.2 | 204.6 / 245.8 | 231.4 / 271.5 | 237.1 / 280.9 | 264.4 / 304.2 |
| Today | 249.1 / 211.3 | 271.3 / 274.8 | 271.9 / 254.2 | 298.4 / 313.8 | 290.0 / 275.3 | 314.7 / 333.7 | 316.7 / 339.1 | 340.5 / 395.9 |
| Clinic | 169.6 / 116.7 | 185.8 / 135.9 | 188.7 / 173.2 | 209.5 / 205.0 | 221.8 / 189.8 | 243.1 / 216.1 | 254.7 / 222.3 | 276.1 / 253.7 |
| Invoice | 156.1 / 154.2 | 189.9 / 185.1 | 194.2 / 196.2 | 230.6 / 233.7 | 319.4 / 332.9 | 361.6 / 400.0 | 428.4 / 515.0 | 517.0 / 612.7 |

| Task | Bytes | Requests | JavaScript ms | PHP ms | SQL ms | Document queries | Task queries | Long tasks |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 629,757 / 656,672 | 28 / 28 | 24.8 / 23.7 | 75.9 / 48.8 | 31.3 / 18.6 | 54 / 53 | 92 / 53 | 0.0 / 0.0 |
| Booking | 591,892 / 712,823 | 29 / 31 | 24.6 / 30.1 | 80.5 / 94.8 | 29.7 / 32.6 | 28 / 28 | 74 / 80 | 0.0 / 0.0 |
| Today | 815,693 / 861,254 | 27 / 27 | 25.1 / 28.6 | 58.7 / 59.5 | 24.0 / 24.9 | 50 / 50 | 50 / 50 | 1.0 / 1.0 |
| Clinic | 479,391 / 602,382 | 23 / 24 | 10.9 / 12.6 | 34.5 / 36.9 | 14.9 / 15.6 | 45 / 45 | 45 / 45 | 0.0 / 0.0 |
| Invoice | 669,174 / 712,795 | 26 / 27 | 21.5 / 22.8 | 83.2 / 89.9 | 37.9 / 39.8 | 58 / 58 | 90 / 90 | 0.0 / 0.0 |

### Warm cache

| Task | Load p50 | p95 | Usable p50 | p95 | Result p50 | p95 | Settled p50 | p95 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 96.8 / 97.5 | 110.7 / 111.3 | 128.0 / 130.4 | 147.1 / 144.7 | 144.8 / 148.0 | 164.0 / 161.4 | 178.0 / 180.3 | 197.3 / 194.6 |
| Booking | 78.1 / 78.3 | 89.5 / 87.7 | 115.9 / 113.1 | 126.3 / 128.7 | 153.8 / 176.8 | 169.6 / 192.2 | 185.8 / 209.9 | 202.8 / 225.2 |
| Today | 129.1 / 139.8 | 142.5 / 160.5 | 192.9 / 191.9 | 206.6 / 227.2 | 209.8 / 208.7 | 224.9 / 244.1 | 243.1 / 241.8 | 256.7 / 276.8 |
| Clinic | 83.2 / 80.0 | 99.6 / 98.4 | 124.2 / 112.9 | 145.1 / 130.1 | 157.7 / 129.7 | 183.0 / 146.8 | 190.7 / 162.8 | 212.0 / 180.0 |
| Invoice | 102.6 / 106.3 | 113.8 / 142.8 | 144.5 / 148.1 | 158.6 / 190.7 | 256.2 / 259.6 | 285.3 / 312.8 | 411.8 / 412.1 | 461.1 / 477.5 |

| Task | Bytes | Requests | JavaScript ms | PHP ms | SQL ms | Document queries | Task queries | Long tasks |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Patient | 124,687 / 109,999 | 2 / 1 | 12.3 / 12.1 | 77.0 / 49.3 | 31.5 / 19.6 | 54 / 53 | 92 / 53 | 0.0 / 0.0 |
| Booking | 80,376 / 82,980 | 3 / 4 | 9.0 / 10.9 | 77.3 / 91.7 | 27.9 / 31.8 | 28 / 28 | 74 / 80 | 0.0 / 0.0 |
| Today | 194,159 / 197,178 | 1 / 1 | 10.0 / 12.5 | 60.8 / 59.5 | 25.7 / 23.7 | 50 / 50 | 50 / 50 | 0.0 / 0.0 |
| Clinic | 59,851 / 66,106 | 1 / 1 | 4.9 / 7.3 | 35.8 / 36.9 | 15.6 / 15.4 | 45 / 45 | 45 / 45 | 0.0 / 0.0 |
| Invoice | 93,126 / 96,009 | 2 / 2 | 9.4 / 10.9 | 84.6 / 85.0 | 37.8 / 37.9 | 58 / 58 | 90 / 90 | 0.0 / 0.0 |

## Benchmarks and reproducibility

All five comparisons use [main at `63f44263`](https://github.com/Bassamalsaqqa/dental-saas/commit/63f4426330532c7e72818625579e2002ca94e2ec) and [the release runtime at `907ed931`](https://github.com/Bassamalsaqqa/dental-saas/commit/907ed931ace142d57e19bcd4d07967825bdf9cf4). All later PR commits change evidence or tests only. The candidate column identifies the measured application. The [Earlier mixed-build series](https://github.com/Bassamalsaqqa/dental-saas/blob/567a98a78252d9b23edfc9a89eb6eda45061b2c1/docs/ui-evidence/studio-redesign/completion/performance.md) used two earlier versions. Its measurements remain separate.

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
