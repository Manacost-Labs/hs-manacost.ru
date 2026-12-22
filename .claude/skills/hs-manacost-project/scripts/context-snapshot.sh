#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
site_config="$repo_root/config/site.json"
plugins_config="$repo_root/config/wordpress-plugins.json"
skills_config="$repo_root/config/ai-skills.json"

for required in "$site_config" "$plugins_config" "$skills_config" "$repo_root/AGENTS.md"; do
  if [[ ! -f "$required" ]]; then
    echo "Missing required project file: $required" >&2
    exit 1
  fi
done

if ! command -v jq >/dev/null 2>&1; then
  echo "context-snapshot requires jq" >&2
  exit 1
fi

code=false
if [[ ${1:-} == --code ]]; then
  code=true
  shift
fi

# Preserve baseline and route order. Reject typos before printing any plan.
# The first two skills of a route are read before editing, the rest on demand.
skills="$(jq -er --argjson code "$code" --args '
  def unique_in_order: reduce .[] as $skill ([]; if index($skill) then . else . + [$skill] end);
  .task_routes as $routes |
  [ $ARGS.positional[] as $name | $routes[$name] // error("Unknown task route: " + $name) ] as $chosen |
  (.baseline_for_project_tasks +
   (if $code then .baseline_for_code_changes else [] end) +
   [ $chosen[][:2][] ] | unique_in_order) as $required |
  ([ $chosen[][2:][] ] + (if $code then .supporting_for_code_changes else [] end) |
   unique_in_order - $required) as $supporting |
  "Required project skills", ($required[] | "- " + .),
  (if $supporting == [] then empty else
    "", "Supporting skills, read when the edit touches their subject", ($supporting[] | "- " + .) end)
' -- "$@" < "$skills_config")"

branch="$(git -C "$repo_root" branch --show-current)"
commit="$(git -C "$repo_root" rev-parse HEAD)"
dirty_count="$(git -C "$repo_root" status --short | wc -l | tr -d ' ')"

echo "HS Manacost project context"
echo "Source: $repo_root"
echo "Git: branch=${branch:-detached} commit=$commit changed_paths=$dirty_count"
echo
echo "Sites"
jq -r '.site | "- Primary: \(.primary_url)\n- Mirror: \(.mirror_url)\n- Verification: \(.verification) (test.hs-manacost.ru retired)"' "$site_config"
echo
echo "Runtime"
jq -r '.runtime | "- WordPress \(.wordpress); PHP-FPM \(.php_fpm); MariaDB \(.mariadb)\n- Theme: \(.theme) \(.theme_version)"' "$site_config"
echo
echo "Source inventory"
jq -r '"- Active plugins: \(.plugins | length) (see config/wordpress-plugins.json)"' "$plugins_config"
printf '%s\n' "- MU-plugins: $(find "$repo_root/wordpress/mu-plugins" -maxdepth 1 -type f -name '*.php' | wc -l | tr -d ' ')"
echo
# Read the current worktree's rules so corrections and revocations appear immediately.
awk '
  /^## / { show = ($0 == "## Правила проекта по умолчанию") }
  show && NF { print; if ($0 !~ /^## /) found = 1 }
  END { exit !found }
' "$repo_root/AGENTS.md" || { echo "Missing project defaults in AGENTS.md" >&2; exit 1; }
echo
printf '%s\n' "$skills"
echo
echo "Select skills with context-snapshot.sh [--code] [route ...] from config/ai-skills.json."
