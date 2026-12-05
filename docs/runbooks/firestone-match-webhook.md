# Firestone Constructed match webhook

Send one `ManacostGameData` JSON object per delivery to
`POST https://hs-manacost.ru/wp-json/manacost/v1/game`.
The pilot accepts ranked Standard and Wild only (`gameType = 7`,
`formatType = 2` or `1`). The contract does not cover Battlegrounds.
Both player objects carry the Firestone player hashes, not BattleTags. The
opponent's full deck is not provided. This endpoint queues validated matches
for later processing. It does not publish games or calculate statistics.

## Proposed sender setup

- Send `Content-Type: application/json`.
- Set `X-Firestone-Timestamp` to the current Unix time in seconds.
- Set `X-Firestone-Signature` to `sha256=<lowercase hex digest>`, where the
  digest is HMAC-SHA256 with the shared server-side secret over
  `<delivery timestamp>.<exact raw JSON bytes>`. Do not reserialize the JSON
  after signing it. Re-sign on each retry. The delivery timestamp is separate
  from the match's `timestamp`. The receiver accepts a five-minute clock skew.
- Treat `201 accepted` and `200 duplicate` as delivered. Keep the same
  `gameId` for retries. Retry timeouts, 429 (honoring Retry-After) and 5xx with
  bounded backoff. Other 4xx responses need sender correction, not a retry.
- Send one sample per format to staging before enabling live traffic. Confirm
  the match timestamp units, null/unknown rank representation, peak delivery
  rate, and whether both tracked players can report the same match ID.

## Receiver operation

Set `MANACOST_FIRESTONE_WEBHOOK_SECRET` and
`MANACOST_FIRESTONE_INBOX_DIR` in the PHP worker's environment. Keep the
secret out of application code, clients, and logs. Configure staging with
`MANACOST_FIRESTONE_WEBHOOK_SECRET_STAGING` and
`MANACOST_FIRESTONE_INBOX_DIR_STAGING` on the shared PHP pool. The receiver
selects these only when the WordPress environment type is `staging`. Create the inbox on local storage outside
all HTTP document roots, with mode 0700 and ownership assigned to the PHP
worker, and ensure the PHP SQLite3 extension is enabled. Body size is limited to 512 KiB.

Validated JSON is written to a private `matches.sqlite3` archive under a
SHA-256 hash of `gameId`. Writers never overwrite an accepted match. The inbox holds private per-match data; do not
copy payloads to CI logs or a public dataset. For the pilot, verify acceptance,
duplicates, non-2xx responses and inbox size before expanding delivery.
Agree the sustained rate and retention with the data owner before enabling a
large feed. Unset the secret to stop ingestion without removing accepted data.

A production route that returns `404 rest_no_route` is not deployed.
A route that returns 503 for a validly formed delivery is not ready to accept
data. Do not start the production sender until staging accepts both samples
and the production endpoint is configured.
