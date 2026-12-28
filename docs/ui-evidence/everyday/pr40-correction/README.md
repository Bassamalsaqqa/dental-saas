# Receiving an invoice payment

These eight pairs compare 2ea182a7 with d2ba9dc6. Later parser edits do not change these views. The earlier [32 pairs](../pr40/README.md) compare a6635a7b with 03ef202b across eight tasks. All names, records and identifiers are synthetic.

| Viewport | English | Arabic |
|---|---|---|
| 320 × 640 | [Before](before-en-payment-320.png) → [After](after-en-payment-320.png) | [Before](before-ar-payment-320.png) → [After](after-ar-payment-320.png) |
| 390 × 844 | [Before](before-en-payment-390.png) → [After](after-en-payment-390.png) | [Before](before-ar-payment-390.png) → [After](after-ar-payment-390.png) |
| 768 × 900 | [Before](before-en-payment-768.png) → [After](after-en-payment-768.png) | [Before](before-ar-payment-768.png) → [After](after-ar-payment-768.png) |
| 1366 × 900 | [Before](before-en-payment-1366.png) → [After](after-en-payment-1366.png) | [Before](before-ar-payment-1366.png) → [After](after-ar-payment-1366.png) |

[Raw browser measurements](layout.csv) record the scrollable body after the amount received focus, before typing. Scroll range is scrollHeight minus clientHeight. Negative space below notes means its bottom was clipped. At 390 × 844 both forms fit, saving a scroll to reach notes. At 320 × 640 English scroll range decreased from 650 to 388 CSS pixels and Arabic from 511 to 362. The compact viewport still needs scrolling. Short synthetic identifiers and amounts are not an upper bound. All five payment methods were selected in turn in each capture after the screenshot. Targets measured at least 44 pixels high. There was no horizontal overflow or uncaught page error.

Chromium headless shell loaded authenticated CI4 fixture HTML and matching settlement responses from local files, with other network traffic blocked. The test clicked Record payment, waited for an enabled amount and checked language and direction. Each opening made one settlement request. Removing it would remove fresh balance verification. This CSS change keeps the same submission steps. A routed payment run per language measured 253/321 ms before and 281/223 ms after (EN/AR). These are noisy server samples on a shared host, excluding browser and network time. Neither these nor the earlier 80 samples establish an overall speedup. No physical usability test ran.
