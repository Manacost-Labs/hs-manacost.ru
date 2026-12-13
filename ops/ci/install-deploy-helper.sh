#!/usr/bin/env bash
set -euo pipefail

if [[ "${EUID}" -ne 0 ]]; then
  echo 'Run this installer as root.' >&2
  exit 1
fi

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
source_path="$repo_root/ops/ci/hs-manacost-ci-deploy"
target_path='/usr/local/sbin/hs-manacost-ci-deploy'

[[ -f "$source_path" ]] || {
  echo 'Deployment helper source is missing.' >&2
  exit 1
}

reader_source="$repo_root/ops/ci/deploy-reader.py"
reader_target='/usr/local/lib/hs-manacost/deploy-reader.py'
[[ -f "$reader_source" && ! -L "$reader_source" && ! -L "$source_path" ]]
install -d -o root -g root -m 0755 /usr/local/lib/hs-manacost
install -o root -g root -m 0644 "$reader_source" "$reader_target"
install -o root -g root -m 0755 "$source_path" "$target_path"
echo "Installed $reader_target from $reader_source"
echo "Installed $target_path from $source_path"
