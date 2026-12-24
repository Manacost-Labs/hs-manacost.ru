#!/usr/bin/env bash
# Collects results of the existing checks. Reads only; never touches caches, services or queues.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
probe=${1:-}
healthcheck_log=${HEALTHCHECK_LOG:-/var/log/hs-manacost-healthcheck.log}
units=(
  server-backup-core server-backup-databases server-backup-media server-backup-check
  server-backup-restore hs-manacost-restore-drill hs-manacost-s3-offload hs-manacost-s3-backup
  hs-manacost-queue hs-manacost-site-audit
)

if [[ -n "$probe" && "$probe" != "--probe" ]]; then
  echo "Usage: $0 [--probe]" >&2
  exit 2
fi

echo "HS Manacost read-only health snapshot, $(date -u +%FT%TZ)"
echo "Source commit: $(git -C "$repo_root" rev-parse --short HEAD 2>/dev/null || echo unavailable)"

echo
echo "Healthcheck: $healthcheck_log"
if [[ -r "$healthcheck_log" ]]; then
  recent="$(tail -n 2000 "$healthcheck_log")"
  echo "  last result: $(grep -E ' END ' <<<"$recent" | tail -n 1 || true)"
  echo "  failed runs in the last 60: $(grep -E ' END ' <<<"$recent" | tail -n 60 | grep -vcE 'status=(ok|0)$' || true)"
  grep -E ' (FAIL|UNKNOWN) ' <<<"$recent" | grep -v ' runner ' | tail -n 5 | cut -c1-260 | sed 's/^/  /' || true
else
  echo "  unavailable on this host"
fi

echo
echo "Jobs (systemd reports \"success\" even before the first run, so check the time):"
if command -v systemctl >/dev/null 2>&1; then
  for unit in "${units[@]}"; do
    timer="$(systemctl show "$unit.timer" --property=ActiveState --value 2>/dev/null || true)"
    triggered="$(systemctl show "$unit.timer" --property=LastTriggerUSec --value 2>/dev/null || true)"
    active="$(systemctl show "$unit.service" --property=ActiveState --value 2>/dev/null || true)"
    result="$(systemctl show "$unit.service" --property=Result --value 2>/dev/null || true)"
    [[ "$active" == activating ]] && result="running now"
    [[ -z "$triggered" ]] && result="no run recorded"
    echo "  $unit: timer=${timer:-unavailable} last_start=${triggered:-never} result=${result:-unavailable}"
  done
else
  echo "  systemd: unavailable"
fi

echo
echo "Disk:"
df -h --output=target,avail,pcent / /data 2>/dev/null | sed 's/^/  /' || true

echo
echo "Routes: hs-manacost.ru (primary), hs-manacost.com (mirror)"
python3 - "$repo_root/config/network.json" <<'PY'
import json, sys

network = json.load(open(sys.argv[1], encoding="utf-8"))
print(f"  origin {network['origin']['region']}: not measured here")
for edge in network["edges"]:
    print(f"  edge {edge['region']}: not measured here")
print("  edge London: serves Europe, absent from network.json and from the smoke check")
PY
if [[ "$probe" == "--probe" ]]; then
  "$repo_root/ops/smoke-check.sh" production
else
  echo "  pass --probe to run ops/smoke-check.sh production"
fi
