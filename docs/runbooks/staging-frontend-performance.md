# Protected staging frontend measurements

The workflow collects five anonymous cold loads on each of seven routes (35 total).
It checks home, page 2, account, the card library, top decks, one article and one
deck. It discovers the article on home and the deck on top decks once per run.
Each detail page must keep its permalink and expected WordPress body class.
At 390 × 844 / DPR 3, the browser uses 150 ms latency, 200000 bytes/s download
and fourfold CPU slowdown. The laboratory report includes TTFB, FCP, LCP, CLS,
long tasks, visible-image failures, fonts, transfer sizes and layout overflow.
Use field data to assess actual visitors and INP.

The protected HTTP credentials stay in memory. The observer permits read-only
staging navigation and static assets, blocks mutations, analytics/view endpoints,
and production pages/APIs. No cookies or Authorization headers enter artifacts.
Reports retain only allowlisted metrics/headers; caught errors emit their class.
Staging must remain noindex. Every sample requires CLS <=0.1 and no missing or
pending visible image or overflow. The first eligible layout shift starts the
CLS window. A gap of at least one second or a span of five seconds starts a new
window. The largest window score determines the result. The fifth load of each
route checks widths 320/360/390/412/768/1024/1440. Reader scenarios cover keyboard and
200% zoom separately; the collector does not replace functional/accessibility
checks or actual rendered-font comparisons.

A successful deployment's performance run must not be cancelled by a later
skipped deployment event; concurrency preserves the running measurement. The
existing authenticated admin, save/revision and upload diagnostics still run.
The report is `frontend-slow-mobile.json` in the existing staging evidence artifact.
# Failed admin diagnostics

Failed editor navigation reports only its stage, error class, main response
status and pending resource types grouped as staging/external. Upload cleanup
reports DELETE and verification GET statuses without response bodies or transport
error messages. A missing attachment confirms cleanup even if the DELETE response
was lost. An uncertain verification remains a failure; never repeat a DELETE
blindly or weaken the existing performance budgets. Recover only fixture IDs
whose unique prefix and author match the failed diagnostic.
