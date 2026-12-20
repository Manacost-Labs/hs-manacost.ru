# Reader compact UI and loading — staging, 2026-09-09

> Historical pilot. The staging site and its release procedure are retired.
> For deployment, verification and rollback follow the [current release guide](operations/ci-release.md).
> Keep archived test data private and leave the old service stopped.

## ZUL-13 surface isolation — candidate, 2026-09-13

The clean candidate starts from `dcf19dba7b1beb70e4c0b57c9b657c31bfa5ceb9`.
Before this change a public profile loaded `ui.css`, all of `reader.css`, all of
`comments.css`, `tailwind.css` and `public-profile.js`: 37,365 raw CSS bytes
across four stylesheets. The complete Reader frontend inventory, including the
public-profile script, was 151,423 raw bytes.

The candidate gives each surface one composition stylesheet and centralizes
handles/dependencies in `assets.php`. The public profile now loads `ui.css`,
`public-profile.css`, `tailwind.css` and `public-profile.js`: 9,313 raw CSS
bytes and 5,063 gzip bytes for all four assets. That removes 28,052 raw CSS
bytes (75.1%) from this route and reduces the complete Reader frontend inventory
to 150,204 raw bytes, below the recalibrated 151,000-byte all-asset budget. The
old 145,000-byte assertion omitted `public-profile.js`; the contract test now
enumerates and content-hash-checks all 12 frontend assets. The private account
is 19,832 raw CSS bytes; the complete eligible
article discussion is 18,909 raw CSS bytes. These are deterministic source
measurements, not field latency or authenticated production evidence.

The visual layer now follows the published geometry: 6 px controls, 8 px
surfaces, no profile/composer shadows, no hover lift and no favorite-class tile.
Shared colors come from `ui.css`; comments no longer redefine them. Asset URLs
still use per-file content hashes, scripts remain deferred, and WP Rocket plus
Perfmatters retain the existing directory-scoped exclusion. No BFF endpoint,
session, authorization, moderation, upload or cache policy changes in this slice.

## Scope and baseline

User-approved compact dark Manacost direction; the working account/editor and
comments remain independent from WordPress users and native comments.
This release targets `test.hs-manacost.ru`, not production or HearthPulse.
Baseline source/runtime: `39a70dc357e9733c9290e4df89e96a825a333ed7`.

Guest account lab: Chromium on the server, 1440×900, no CPU/network throttling,
five fresh browser contexts with one repeat visit each, staging BasicAuth,
six-second observation window. “Cold” means browser cache, not server cache.

| Signal | Cold median | Warm median |
| --- | ---: | ---: |
| Login link usable | 3.097 s | 2.765 s |
| Document TTFB | 1.136 s | 0.848 s |
| FCP | 1.984 s | 1.532 s |
| Requests observed | 63 | 60 |
| Encoded transfer observed | 1.843 MB | 1.839 MB |
| JavaScript transfer observed | 940 KB | 939 KB |

Reader scripts themselves contributed about 7.8 KB. There was one `/me`
request per navigation: no initial duplicate was reproduced. No >50 ms main
thread task was seen under these conditions; this is not proof of field INP.
Load had not completed within the window, so transfer totals are bounded
observations, not final page totals. No eligible field/RUM measurements are
available for this private staging route.

A separate attribution run recorded a 49 px main-content shift alongside
narrowing navigation links; six-second layout-shift sum was approximately
0.337. Holding/releasing font requests confirmed that the live nav uses
**PT Sans**, with narrower loaded metrics; it is not the account's declared
Roboto Condensed. Preserve that distinction when diagnosing remaining shifts.

Pilot comments, one baseline sample: `/me` started at 2.229 s and took 0.696 s;
the list started at 2.927 s and finished at 4.435 s. A visible login link is not
evidence that the discussion is ready.

## Changes and boundaries

- Only the provisioned, non-preview frontend account removes Ad Inserter code,
  Newspaper analytics/footer tracking callbacks and Plausible initialization.
  Supported hooks are used; no vendor files or runtime options are changed.
- Only that account dequeues article image modals, social sharing and native
  comment replies. Ad Inserter prints its script outside WordPress's queue,
  so its footer output callback is removed; buffer cleanup is retained.
  Newspaper's body callback is retained (its current staging option is empty),
  not blanket-removed because that extension point can own consent UI.
  Theme navigation/search,
  jQuery and reader dependencies remain. Articles, other pages, admin and
  Composer previews keep their existing integrations.
- Comments request `/me` and the initial list concurrently. The list is not
  rendered until identity resolution settles; ownership checks for legacy
  pending comments are unchanged. An initial anonymous 401 is not treated as
  an expired session. Abort/generation checks still discard stale results.
- The BFF checks current paid status and editorial availability concurrently
  on public reads. It still checks availability and re-reads current data after
  awaits, so takedown/erasure wins. No new caching or database schema is added.
- UI asset version is bumped to 0.6.0. Authentication, consent, rate limits,
  CSRF, paid-source verification, upload validation and publication policy are
  not relaxed.

## Verification and release

Behavioral regressions hold each independent request and prove overlap rather
than asserting source strings or relying on artificial speed thresholds. They
also erase a profile during held requests and verify that private data cannot
return. Route fixtures verify that account-only integration filtering cannot
affect an article, other page, admin, preview or missing account.

Run `make check`, `make code-quality`, `make visual`, and
`READER_TEST_CHROMIUM=/usr/bin/chromium make reader-browser-test`, followed by
independent review, secret checks and PR Quality. The release workflow
validates the Reader package built for the merged revision.

After deployment, verify the actual asset versions, guest/login/profile/pilot
flows, menu/search, no account ad/tracker requests, unchanged article surface,
and equivalent cold/warm measurements. Record results separately: fixtures do
not prove real-account OAuth/save/publish latency, and new lab results do not
establish field improvements.

Rollback is code-only to the baseline WP/BFF artifacts. Keep the live SQLite
database, current sessions, profiles, comments and protected release history;
do not restore an old database over new user activity. No production promotion
is authorized by this task.

Profile: WordPress. The project-mandated baseline plus UI/accessibility,
performance and release skills exceed the generic skill-count budget. They
were applied in bounded phases; no catalog/policy edits or unbounded indexes.

## Live first release and 0.6.1 follow-up

The compact UI and BFF were deployed to staging at `36390c00ab914e8790aa1a6e29dfe36c7552cd9e`.
Account requests no longer contained the selected advertising/analytics hosts.
First-release diagnostic medians fell to approximately 100 KB JavaScript and
974 KB observed transfer (about 89% and 47% below the original cold baseline).
These are provisional diagnostics: the first samples overlapped a separate
browser verification. Repeat the final benchmark without concurrent browsers.

The lighter page now completed its load within the observation window. This
exposed an initial `pageshow` handler restarting `/me`: two calls in all ten
desktop observations. Version 0.6.1 refreshes on persisted BFCache restoration,
not the initial `pageshow`; the initial request and focus revalidation remain.
A browser regression failed with two calls before this fix and passes with one;
the existing restoration test explicitly exercises `PageTransitionEvent.persisted`.

A separate alternating control/preload experiment (three fresh contexts each,
1440×900, six seconds) isolated the navigation font. Median layout-shift sum
fell from 0.25866 to 0.01093 when the already-used Latin/Cyrillic PT Sans files
were preloaded. Both variants fetched/fulfilled the same document route; only
the preload variant inserted links. This was an in-browser HTML experiment,
not a deployed result.
The follow-up uses WordPress resource preloads only on the account, and only
while the queued Google stylesheet still includes PT Sans 400. It does not
change the theme font family, weights, local-font configuration or article
routes. The v18 URLs are pinned to the currently observed Google CSS; recheck
them if the upstream stylesheet changes. Existing third-party preloads remain.

This follow-up changes only the WordPress UI; the reviewed staging BFF artifact
at `36390c0` does not require a restart. Its rollback is the preceding WordPress
artifact, with database and sessions untouched. Real OAuth/profile-save/comment
publication latency remains separate from anonymous and synthetic UI checks.

Live 0.6.1 verification confirmed both preloaded faces were consumed at 1440
and 1024 px, but neither was used at 390 px (the theme renders another menu).
The resource hints now use `media="(min-width: 768px)"`, matching Newspaper's
767 px mobile breakpoint. Browsers must not preload these desktop-only fonts
on a narrow initial viewport; normal CSS font loading remains available when
needed. No asset content/version or server/account behavior changes here.

## Production-readiness density and interaction slice — 2026-09-13

The 0.8.1 candidate starts from staging-tested source
`b5d4a1d3dbee245e0cc376e48651df9b9de89109`. It changes the Reader surfaces,
not Newspaper, WP Rocket, Perfmatters or their global options.

The cabinet now uses a 32px desktop and 24px mobile section rhythm instead of
48px and 32px. Profile padding is 24px on roomy screens and 16px below 430px.
The comment composer uses 16px desktop and 12px mobile padding, a 96px/88px
initial textarea and 6px row gaps while every interactive target remains at
least 44px. Synthetic browser checks cover 320, 390, 560, 768, 1024 and 1440px
plus 200% zoom; the 390px composer remains below 560px high and the 1440px
composer below 420px.

A successful comment POST already returns the canonical comment and the browser
renders it before releasing the submit lock. Previously the same path started a
full thread GET immediately. The candidate performs no reconciliation GET in
the first 250ms and schedules one after one second. Rapid publications are
coalesced into that refresh and all canonical POST results remain visible even
when they fall beyond the first 20-item page. This removes the redundant read
from the interaction-critical window without changing authorization,
idempotency or eventual server reconciliation. Reactions remain optimistic and
roll back on failure.

The complete twelve-asset Reader source inventory is 150,920 bytes, below the
existing 151,000-byte guard; `comments.js` remains within its 35,500-byte guard.
These are deterministic source and synthetic interaction measurements. They do
not claim field latency for an authenticated production user.
