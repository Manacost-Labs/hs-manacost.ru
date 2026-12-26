#!/usr/bin/env bash
set -euo pipefail

status=0
python3 -IB "$(dirname "${BASH_SOURCE[0]}")/../site-audit/backups.py" --verbose || status=1
if [[ ! -f /etc/hs-manacost/backup.env ]]; then
    echo "Independent S3 backup destination is not configured at /etc/hs-manacost/backup.env" >&2
    exit 2
fi
exit "$status"
