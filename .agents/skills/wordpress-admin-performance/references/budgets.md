# Admin performance budgets

Use budgets as release gates, not aspirational prose. Measure the same authenticated role, dataset, cache state and viewport before and after.

## Required metrics and units

Read `config/admin-performance-budgets.json` for the exact screen. Isolated integration uses `profiles.integration.screens`, with separate values under `screens`. For example, a post editor query budget of 75 in integration is stricter than the evaluator ceiling of 120. Keep a configured baseline separate from a measured before-run.

| Fields | Unit | Observation |
|---|---|---|
| `ttfb_ms`, `interactive_ms` | `ms` | First byte and primary control ready, timed from navigation start |
| `sql_queries`, `long_tasks` | `count` | Server query count and browser tasks over 50 ms before interaction |
| `peak_memory_mb` | `MB` | Peak PHP memory for the same request |

Keep only finite non-negative measurements. The evaluator checks the submitted aggregate, sample count and maximum budgets. It cannot establish that the samples came from the same environment or that a stricter screen budget was selected. Preserve the redacted samples and report how the aggregate was calculated.

## Journey targets

| Journey | Additional target |
|---|---:|
| Open posts list | usable within 1,500 ms warm |
| Open article editor | usable within 2,000 ms warm |
| Save draft/publish response | p95 within 1,500 ms |
| Filter/search response | p95 within 700 ms |
| Autosave request | p95 within 800 ms |
| Small AJAX toggle/action | p95 within 500 ms |

Use five or more samples. Prefer median for navigation and p95 for repeated actions. Record failures and timeouts rather than discarding them.

## Regression rule

Block when an after-value exceeds its budget or is more than 5% worse than baseline. Do not trade a severe regression in one metric for an average improvement elsewhere. A faster response that returns incomplete data, skips permission checks or loses saves is a failure.
