#!/usr/bin/env bash
# Retry only the image fetch. Never repeat stack creation or fixture writes.
set -euo pipefail
log=$(mktemp)
trap 'rm -f "$log"' EXIT
if "$@" 2>"$log"; then
    exit 0
else
    status=$?
fi
cat "$log" >&2
if ! grep -Eiq 'connection reset by peer|TLS handshake timeout|i/o timeout|unexpected EOF|temporary failure in name resolution|502 Bad Gateway|503 Service Unavailable|504 Gateway Timeout' "$log"; then
    exit "$status"
fi
echo 'Transient registry failure, retrying pull once.' >&2
sleep 3
"$@"
