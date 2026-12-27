#!/usr/bin/env bash
# Public cosmetics on disposable WordPress.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
if [[ "${1:-}" != --reuse ]]; then
    if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$PROJECT_NAME" --format '{{.ID}}') ]]; then
        echo 'This worktree already has an active integration stack; use --reuse only for an owned fixture.' >&2
        exit 2
    fi
    trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
integration_refresh_tool_modules "$site/wp-content/mu-plugins"
mu="$site/wp-content/mu-plugins"
out=.artifacts/cosmetics
mkdir -p "$out" "$site/.integration"
cp tests/cosmetics/setup.php "$site/.integration/cosmetics-setup.php"
cp tests/cosmetics/provider.php "$site/.integration/cosmetics-provider.php"
head_fixture="$mu/aa-cosmetics-head-fixture.php"
cp tests/archetypes/head-plugin.php "$head_fixture"
echo "define( 'HS_MANACOST_SITE_HEADER', true );" >> "$head_fixture"
if [[ "${1:-}" == --reuse ]]; then
    trap 'rm -f "$head_fixture"' EXIT
fi
cp -a wordpress/mu-plugins/hs-cosmetics{,.php} "$mu/"
chmod -R a+rX "$mu/hs-cosmetics" "$mu/hs-cosmetics.php" "$head_fixture"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/cosmetics/"
cli=("${compose[@]}" run --rm -T cli)
"${cli[@]}" eval-file /var/www/html/.integration/cosmetics-setup.php
audit=.agents/skills/hearthpulse-page-port/scripts/audit_port_page.py
for path in '' heroes/ coins/ pets/ heroes/HERO_01a/ coins/COIN_1/ pets/PET_3_1/; do
    file="$out/page-${path//\//-}.html"
    curl -fsS "$url$path" > "$file"
    python3 "$audit" --file "$file" --host primary --expect-canonical "https://hs-manacost.ru/cosmetics/$path"
done
curl -fsS "${url}?class=mage" > "$out/filtered.html"
python3 "$audit" --file "$out/filtered.html" --host primary --expect-noindex --expect-canonical https://hs-manacost.ru/cosmetics/
[[ $(curl -sS -o /dev/null -w '%{http_code}' "${url}heroes/unknown/") == 404 ]]
"${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 2)" --tmpfs /tmp:rw,exec,nosuid,size=256m --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/cosmetics/browser.mjs
"${cli[@]}" option update hs_cosmetics_disabled 1 --quiet
status=$(curl -sS -o /dev/null -w '%{http_code}' "$url")
"${cli[@]}" option delete hs_cosmetics_disabled --quiet
[[ "$status" == 404 ]]
echo 'Cosmetics integration OK'
