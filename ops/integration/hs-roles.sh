#!/usr/bin/env bash
# Roles screen, the «Автор» workspace and the hidden deck pool on a disposable integration WordPress.
# WP_TEST_PORT=<free port> avoids collisions with other worktrees' stacks.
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
mkdir -p .artifacts/hs-roles/screenshots
# The decks plugin and the shortcodes plugin own the «Колоды» and «Шорткоды» menus the author keeps.
rm -rf "$site/wp-content/plugins/manacost-shortcodes"
cp -a wordpress/plugins/manacost-shortcodes "$site/wp-content/plugins/manacost-shortcodes"
cp tests/hs-roles/setup.php "$site/.integration/hs-roles-setup.php"
cp tests/hs-roles/probe.php "$site/wp-content/mu-plugins/zz-hs-roles-probe.php"
cp tests/hs-roles/verify.php "$site/.integration/hs-roles-verify.php"
find "$site/.integration" "$site/wp-content/plugins/manacost-shortcodes" -type d -exec chmod 0755 {} +
find "$site/.integration" "$site/wp-content/plugins/manacost-shortcodes" "$site/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate wp-manacost-decks_old manacost-shortcodes --quiet
WP_ROLES_PASSWORD=$(openssl rand -hex 24)
export WP_ROLES_PASSWORD
"${compose[@]}" run --rm -T --env WP_ROLES_PASSWORD cli eval-file /var/www/html/.integration/hs-roles-setup.php > .artifacts/hs-roles/fixture.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    --env WP_ROLES_PASSWORD -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/hs-roles/browser.mjs
install -m 0644 .artifacts/hs-roles/browser.json "$site/.integration/hs-roles-browser.json"
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/hs-roles-verify.php
echo 'Roles integration: PASS'
