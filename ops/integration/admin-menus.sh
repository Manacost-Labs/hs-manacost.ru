#!/usr/bin/env bash
# «Колоды» and «Настройки» menus, the deck list table and «Настройки → Сервисы сайта» in a disposable
# WordPress with the production settings plugins. Run on a free port: WP_TEST_PORT=8943 bash ops/integration/admin-menus.sh
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
# The WP Rocket cache and other files written by the containers' www-data (uid 33, as compose.yml
# pins for the CLI) must stay deletable for the next start.sh.
release_site() {
    "${compose[@]}" run --rm -T --entrypoint sh cli -c 'find /var/www/html -user 33 -exec chmod a+rwX {} +' || true
    "$ROOT_DIR/ops/integration/stop.sh"
}
if [[ "${1:-}" != --reuse ]]; then
    if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$PROJECT_NAME" --format '{{.ID}}') ]]; then
        echo 'This worktree already has an active integration stack; use --reuse only for an owned fixture.' >&2
        exit 2
    fi
    trap release_site EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
out=.artifacts/admin-menus
# Created here, not by the root browser container, so the artifacts stay removable.
mkdir -p "$out/screenshots" "$site/.integration"

# Fresh copies of the code under test, also when reusing a stack.
rm -rf "$site/wp-content/plugins/wp-manacost-decks_old" "$site/wp-content/mu-plugins/hs-admin-settings-hub"
cp -a wordpress/plugins/wp-manacost-decks_old "$site/wp-content/plugins/"
cp -a wordpress/mu-plugins/hs-admin-settings-hub wordpress/mu-plugins/hs-admin-settings-hub.php "$site/wp-content/mu-plugins/"
cp tests/admin-menus/fixture-plugin.php "$site/wp-content/mu-plugins/zz-admin-menus-fixture.php"
cp tests/admin-menus/setup.php "$site/.integration/admin-menus-setup.php"
# Every plugin that adds a page under «Настройки» on production (start.sh copies only the base plugins).
plugins=(ad-inserter ads-txt cloudflare cyr2lat hs-tooltip manacost-arena-feed perfmatters redis-cache tinymce-advanced wp-rocket)
for plugin in "${plugins[@]}"; do
    rm -rf "$site/wp-content/plugins/$plugin"
    cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/$plugin"
done
find "$site/wp-content/plugins" "$site/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$site/wp-content/plugins" "$site/wp-content/mu-plugins" "$site/.integration" -type f -exec chmod 0644 {} +
# WP Rocket writes its config here.
mkdir -p "$site/wp-content/wp-rocket-config" "$site/wp-content/languages"
chmod 0777 "$site/wp-content/wp-rocket-config"

"${compose[@]}" run --rm -T cli plugin activate wp-manacost-decks_old "${plugins[@]}" --quiet
# Production runs in Russian, and the widths are measured with Russian labels. The pinned core
# pack is unpacked directly: WordPress's upgrader cannot replace the bind-mounted languages folder.
# Without network the suite still runs (core labels then stay English; assertions use slugs and classes).
wp_version=$(bash ops/integration/wp-seed.sh version)
if curl -fsSL --retry 2 -o "$out/ru_RU.zip" "https://downloads.wordpress.org/translation/core/$wp_version/ru_RU.zip" \
    && python3 -m zipfile -e "$out/ru_RU.zip" "$site/wp-content/languages/"; then
    chmod -R a+rX "$site/wp-content/languages"
    "${compose[@]}" run --rm -T cli option update WPLANG ru_RU --quiet
else
    echo 'ru_RU language pack unavailable; continuing with English core labels.' >&2
fi
# Perfmatters adds its «Script Manager» row action once the script manager is on, as on production.
"${compose[@]}" run --rm -T cli option update perfmatters_tools '{"script_manager":"1"}' --format=json --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/admin-menus-setup.php > "$out/fixture.json"

run_browser() {
    "${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
        -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/admin-menus/browser.mjs "$@"
}
run_browser
# An inactive plugin leaves no dead card behind.
"${compose[@]}" run --rm -T cli plugin deactivate cyr2lat --quiet
run_browser inactive

# Our code must not log PHP warnings on the screens the browser opened.
if "${compose[@]}" logs wordpress 2>&1 | grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' \
    | grep -E 'class-deck-list-table|class-admin-dashboard|class-english-title-monitor|hs-decks-manager|hs-admin-settings-hub'; then
    echo 'PHP warnings from the menus, the deck list or the settings hub' >&2
    exit 1
fi
echo 'Admin menus integration: PASS'
