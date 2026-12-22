#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
optimizer=wordpress/mu-plugins/hs-local-image-optimizer

echo "Media pipeline status (read-only)"
echo "hs-local-image-optimizer: source $optimizer, last change $(git -C "$repo_root" log -1 --format='%h %cs' -- "$optimizer" 2>/dev/null || echo unknown)"

for binary in cwebp avifenc; do
  if command -v "$binary" >/dev/null 2>&1; then
    echo "$binary: available"
  else
    echo "$binary: unavailable"
  fi
done

for unit in hs-manacost-s3-offload.timer hs-manacost-s3-offload.service; do
  if command -v systemctl >/dev/null 2>&1 && systemctl show "$unit" >/dev/null 2>&1; then
    state="$(systemctl show "$unit" --property=ActiveState --value 2>/dev/null || true)"
    result="$(systemctl show "$unit" --property=Result --value 2>/dev/null || true)"
    echo "$unit: state=${state:-unknown} result=${result:-n/a}"
  else
    echo "$unit: unavailable on this host"
  fi
done

if command -v systemctl >/dev/null 2>&1; then
  cleanup="$(systemctl show hs-manacost-s3-offload.service --property=Environment --value 2>/dev/null | grep -o 'HS_S3_DELETE_LOCAL=[01]' || true)"
  echo "local cleanup after verified offload: ${cleanup:-off or unknown}"
fi

echo "Safety: source images are immutable; verify SHA256, dimensions, MIME and S3 before cleanup."
