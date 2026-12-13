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

# Only an operator may install these reviewed sources. A runner workspace
# cannot select the root-side code used to migrate an application database.
core_dir=/usr/local/libexec/hs-manacost-core
install -d -o root -g root -m 0755 "$core_dir"
for core_file in wp_core_release.py wp_core_files.py wp_core_database.py wp_core_object_cache.php; do
  install -o root -g root -m 0644 "$repo_root/ops/ci/$core_file" "$core_dir/$core_file"
done
install -o root -g root -m 0755 "$repo_root/ops/backup/audit-status.sh" "$core_dir/audit-status.sh"
install -o root -g root -m 0755 "$source_path" "$target_path"
echo "Installed $target_path from $source_path"
