# Reader discussions, public profiles and saved articles

HearthPulse authenticates readers and supplies current permissions and paid
status. The Reader service owns sessions, profiles, comments, attachments,
reactions and private bookmarks in SQLite. WordPress renders cacheable shells
and decides which articles each feature can use. Reader sessions are independent
of WordPress users and cookies.

## Public identity and discussion

- A numbered profile at `/account/id<number>/` shows the reader's current public
  fields from the account editor. A comment ban hides this profile. Its optional
  recent feed shows up to ten published comments on eligible articles. A failed
  editorial lookup hides the feed and leaves the profile available. The same
  address opens the whole account for its owner; the shared HTML names nobody and
  the page script picks the view. `/user/<number>/` answers 301.
- Old `/account/?reader=<UUID>` links still resolve through the legacy snapshot
  API. It requires a published comment in an eligible article. Where the API
  supplies a matching numbered address, the browser goes to that profile.
- Guests can read published comments. A reader signs in and posts 2–1000
  Unicode code points of plain text, with an optional staged image. A reply
  targets a published root in the same article. Each new comment and the
  author's versioned snapshot are committed together. Replaying a successful
  operation with the same input cannot publish later profile edits.
- Saving a profile or avatar also requests an update of the author's existing
  discussion snapshot. A missing eligible comment gives HTTP 404. The account
  save still succeeds. The editor has no manual publication control.
- The author's name style, title and frame come from the current profile, so a
  change shows without editing comments. A subscriber's name style is sent only
  while the subscription or the administrator right is confirmed.
- The thread shows social link indicators. The public profile displays the
  links. The service verifies paid and administrator badges separately, and
  `siteAuthor` comes from the list kept in WordPress. A failed entitlement
  check omits the badge. Privileged actions require a current permission check
  regardless of any displayed badge.
- For display only, the service keeps a role for five minutes. An older one is
  shown while a new one is read, at most six hours. Comments wait for an
  unknown role no longer than 350 ms; a later answer serves the next view.

## API contracts

All Reader paths in this table start with `/reader-api/v1`. Private reads
require an active Reader session. Writes require same-origin and CSRF checks
and online identity verification. Responses containing reader data use
`private, no-store`. The cookie-free public profile preview JPEG has its own
ten-minute public cache policy.

| Method and path | Contract |
| --- | --- |
| GET `/threads/{postId}/comments` | Oldest first, 20 per page, public reaction counts |
| GET `/threads/{postId}/reactions` | Reactions to the article: one per kind, `{kind,count,selected}`. No session is needed; a session that cannot be verified hides only the own choice. |
| PUT `/threads/{postId}/reactions` | Exact `{reaction}`, a kind or null. Readers send CSRF as usual. Guests need the same origin and `X-Reader-Reaction: 1`. |
| POST `/threads/{postId}/comments` | Exact `{body,parentId,operationId,profileVersion,attachmentId}`. Use null for absent parent and attachment. The server publishes immediately. |
| DELETE `/comments/{UUID}` | Owner only, exact `{version}` |
| GET `/readers/{number}` or `/readers/{UUID}` | Live numbered profile or legacy snapshot. The matching `/avatar?v={version}` endpoint checks the current version. |
| GET `/community/activity` | Own comments, replies and totals. Listed articles pass a fresh editorial check. |
| GET `/community/export` | Owner's discussion data, 100 comments per page plus reactions |
| DELETE `/community/profile` | Owner only, exact `{profileId,confirm:"erase-community"}` |
| PUT `/community/profile` | Refresh the existing snapshot with `{profileVersion}`. Older callers may also send `publicConsent:true`. |
| GET `/favorites/{postId}` | Saved status and CSRF token for an eligible article |
| PUT or DELETE `/favorites/{postId}` | Save or remove a bookmark with an empty body. Only WordPress supplies metadata. |
| GET `/favorites` | Private `{items,nextCursor}` page with at most one optional `cursor` query parameter |

Export and erasure remain available through authenticated APIs. The account
does not initiate either operation. Community erasure removes discussion data,
including the snapshot, attachments and reactions to comments and articles. The account, numbered
profile, bookmarks and login session are separate.

## Reactions to an article

The row of buttons, one per kind, follows the article text (`article-reactions.php`, `reactions.js`)
wherever comments are allowed. One visitor has one reaction per article and may
change it or take it back. The kinds are those of the comments.

- A guest gets the cookie `__Host-manacost_visitor` with the first reaction, not
  before: 32 random bytes, one year, `HttpOnly`, `Secure`, `SameSite=Lax`. The
  database keeps only its SHA-256. After sign-in the choice of the browser becomes
  the reader's own at the next change and is counted once.
- `reader_article_reactions` holds article, mark of the visitor, kind and time. The
  address is used in memory only, hashed with a salt that dies with the process:
  60 new guest votes per article and address a day, 300 over all articles, 600 writes
  per address an hour, 120 per session. Readers and guests are counted apart, and a
  full memory forgets its oldest entry instead of refusing everyone. The limits are wide because a mobile network or an edge node is
  one address for many readers. An article keeps at most 50,000 votes.
- Export lists the reader's own votes in `articleReactions`; community erasure
  removes them. A guest takes a vote back with the same button. A year after the last
  change the cookie is gone, and the cleanup replaces the stored digest with a random
  mark: the vote stays as a number and nothing leads to a person.

## Editorial boundary and article links

The service sends a signed POST to the loopback WordPress routes
`/wp-json/manacost-reader/v1/threads` and `/wp-json/manacost-reader/v1/favorites`.
Each request contains 1–20 unique positive post IDs. WordPress verifies the
HMAC-SHA256 of the method, REST route, Unix timestamp and raw body joined by
newlines, with a 60-second tolerance. The [internal nginx location](../../ops/reader/internal-editorial.conf)
keeps browser credentials and Basic authentication out of PHP. A denial
contains only `postId` and `allowed:false`.

The body `{"authors":true}` on the same `threads` route returns
`{site, authors}`: up to 200 profile numbers of site authors from the
`hs_reader_author_number` user meta. It shares the route because the nginx
listener admits only the two reviewed paths. An older WordPress release refuses
the body, and the author mark is then absent.

Both features require a published, password-free post with a permalink on
the configured WordPress origin. Editors can disable discussion per post.
Favorites additionally restrict shortcodes to the reviewed presentation
list. Decisions are cached only inside the current WordPress request.

WordPress, the signed clients, storage, the account and public profiles share
[article path examples](../../services/reader/test/article-paths.json).
The original origin-relative path is preserved, including the case of UTF-8
percent escapes such as `%c2%ab`. The maximum is 2000 ASCII characters. Each
validator inspects the decoded path once and rejects malformed encodings,
encoded separators, double escaping, dot segments, whitespace, controls,
queries, fragments and reserved WordPress, Reader and account routes.
All layers reject U+180E and U+FEFF explicitly or through their whitespace
rules. The common examples cover both because PHP and JavaScript classify
these characters differently.

## Bookmark pagination

The service orders the owner's rows by `created_at DESC, id DESC` using the
existing index. It reads one extra row to decide whether there is another
page. A `v1.` continuation stores the last scanned timestamp and UUID under
authenticated encryption. The server derives a dedicated key from its
existing encryption key and binds each position to issuer, subject and
profile. The next query starts strictly below that pair, even after the
bookmark was removed. No cursor table, extra secret or migration is needed.

WordPress checks at most 20 candidates per batch. If a batch yields no
visible items the service may check one more batch within the same request.
After each lookup the service rechecks the session and updates or discards
only the exact bookmarks it inspected. An editorial failure leaves unverified
rows intact. If an empty page still has a cursor, the reader can continue
with «Показать ещё». Only a null cursor ends the list.

Updated clients request positions with `X-Reader-Favorites-Cursor: v1` and
pass the cursor back unchanged. The account sends the last confirmed profile
ID in `X-Reader-Profile` for bookmarks, activity and permissions. A mismatch
returns `409 profile_changed` before any private data lookup. The tab clears
private state and requests a fresh bootstrap once, leaving the current session
cookie intact. The server always determines ownership from the session.
When the tab supplies that header, the server confirms the profile ID in
the response to a successful read or a rejected cursor. The tab checks
this confirmation before displaying data or accepting a cursor reset.
If the header is missing or different, it clears the account view and offers
a page reload. A 401 on any of these reads also clears the private view.
The client handles these decisions as soon as the response headers arrive,
even if the body stalls or the connection closes. It checks again that the
request is still current before displaying the data.
During a session check, the account defers reads until the same owner is
confirmed. A change of owner or logout discards deferred requests.

Previously opened tabs without the cursor header receive the last visible
bookmark UUID when more rows remain. Those tabs reject a whole list if one
link contains a percent escape. The API omits such entries from the legacy
response and keeps the bookmarks for updated clients. If neither batch
contains a compatible bookmark, these older tabs need a refresh to continue.
The service accepts a legacy UUID
while the corresponding bookmark still belongs to the reader. A missing
legacy row, a foreign cursor or a malformed token yields `400 invalid_cursor`.
After a confirmed cursor rejection the account retries from the beginning.
A transient page failure keeps the previous rows and position. If the
identity check itself fails, the account clears private lists and counts,
keeps the profile draft, and waits for confirmation before reloading.
Late reads cannot restore a removed bookmark. The account hides a removed
UUID from the list and the count. If removal fails in the same confirmed
session, the account shows only rows in the latest server response, using
their current titles and order. A late failure across a session check
requires a fresh list from the server. This cancels any in-flight continuation
and clears its cursor. While the owner is unconfirmed, a click on “Load more”
cannot change the restart into a continuation. A failed restart retries the
first page. A failed continuation retries its own cursor. Saving the article
again creates a distinct bookmark.

For an approved recovery, retain the compatible Reader service while
restoring the previous WordPress client. Earlier Reader versions ignore
the owner header, reject position cursors and fail to reconcile an entire
page when WordPress returns a percent-encoded permalink. A recovery that
also changes Reader must preserve these three contracts. Keep the existing
SQLite data and verify the old tab, the current tab and a change of account.

## Retention and operations

- Deleted comments lose their text. Tombstones preserve the reply structure.
  Legacy pending and rejected bodies expire after 30 days, audit records
  after 90 days. Erased operation hashes and rate events last up to 24 hours.
- New messages are limited to five per minute and 50 per day per issuer
  and subject. Community erasure handles up to 5000 rows atomically. Larger
  requests stop before mutation and require operator assistance.
- `services/reader/comments-admin.js` is restricted to an isolated staging
  database. Use synthetic data for inspection and tests. Keep private data,
  credentials, inspection output and backups out of logs and Git.
- Production requires the separate community gates on both WordPress and
  Reader. See [Reader readiness](../reader-production-readiness.md) and the
  [current release and rollback procedure](../operations/ci-release.md).
  The former standalone staging site is retired. A source change provides
  no evidence of live activation. Preserve the current database, sessions,
  keys and backups when reverting application code.
