#!/usr/bin/env bash
# New home page, the menu switch between home pages, the right column and the cover header of articles on disposable WordPress.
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
mu="$site/wp-content/mu-plugins"
out=.artifacts/new-home
mkdir -p "$out/screenshots" "$site/.integration/archetypes" "$site/.integration/bg-heroes"
integration_refresh_tool_modules "$mu"
# The numbers come from the real modules, filled by the fixtures of their own suites.
cp tests/fixtures/archetypes/*.json "$site/.integration/archetypes/"
cp tests/fixtures/bg-heroes/hero-stats.json "$site/.integration/bg-heroes/"
cp tests/archetypes/setup.php "$site/.integration/new-home-archetypes.php"
cp tests/bg-heroes/setup.php "$site/.integration/new-home-heroes.php"
cp tests/new-home/setup.php "$site/.integration/new-home-setup.php"
head_fixture="$mu/aa-new-home-head-fixture.php"
cp tests/archetypes/head-plugin.php "$head_fixture"
echo "define( 'HS_MANACOST_SITE_HEADER', true );" >> "$head_fixture"
if [[ "${1:-}" == --reuse ]]; then
    trap 'rm -f "$head_fixture"' EXIT
fi
rm -rf "$mu/hs-new-home" "$mu/hs-sidebar"
cp -a wordpress/mu-plugins/hs-new-home{,.php} wordpress/mu-plugins/hs-sidebar{,.php} wordpress/mu-plugins/hs-manacost-site-header{,.php} wordpress/mu-plugins/manacost-color-scheme "$mu/"
chmod -R a+rX "$mu/hs-new-home" "$mu/hs-new-home.php" "$mu/hs-sidebar" "$mu/hs-sidebar.php" "$mu/hs-manacost-site-header" "$mu/hs-manacost-site-header.php" "$mu/manacost-color-scheme" "$head_fixture" "$site/.integration"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
cli() { "${compose[@]}" run --rm -T cli "$@"; }
# The last part of an earlier run leaves them on.
if [[ "${1:-}" == --reuse ]]; then cli plugin deactivate td-composer td-standard-pack --quiet || true; fi
cli eval-file /var/www/html/.integration/new-home-archetypes.php > /dev/null
cli eval-file /var/www/html/.integration/new-home-heroes.php > /dev/null
cli eval-file /var/www/html/.integration/new-home-setup.php > "$out/fixture.json"
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/glavnaya/"
# The present home page stays the one in search on both hosts.
head_is_right() {
    if ! grep -Eq "<meta name='robots' content='(noindex, follow|follow, noindex)'" "$1" ||
        [[ $(grep -o '<link rel="canonical"[^>]*>' "$1") != '<link rel="canonical" href="https://hs-manacost.ru/glavnaya/">' ]]; then
        echo "Wrong robots or canonical in $1" >&2
        return 1
    fi
}
curl -fsS "$url" > "$out/page.html"
head_is_right "$out/page.html"
curl -fsS -H "Host: hs-manacost.com:$port" "$url" > "$out/mirror.html"
head_is_right "$out/mirror.html"
integration_browsers 2 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/new-home/browser.mjs
# The browser copied the deck of the day once: the feed counter went from 40 to 41.
daily=$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["daily"])' "$out/fixture.json")
[[ $(cli post meta get "$daily" _deck_copies) == 41 ]] || { echo 'The copy of the deck of the day was not counted.' >&2; exit 1; }
# Kill switch: the page, the links and the script leave, the present home page stays.
cli option update hs_new_home_disabled 1 --quiet
status=$(curl -sS -o /dev/null -w '%{http_code}' "$url")
curl -fsS "http://127.0.0.1:$port/" > "$out/off.html"
cli option delete hs_new_home_disabled --quiet
[[ "$status" == 404 ]]
if grep -q 'hs-home-choice\|data-hs-home=' "$out/off.html"; then
    echo 'The switched-off page left its link or script behind.' >&2
    exit 1
fi
# The right column stands in the place of real tagDiv widgets, so this part needs the plugins of the theme.
for plugin in td-composer td-standard-pack; do
    cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/"
    chmod -R a+rX "$site/wp-content/plugins/$plugin"
done
cp tests/new-home/sidebar-setup.php "$site/.integration/new-home-sidebar.php"
cli plugin activate td-composer td-standard-pack --quiet
cli eval-file /var/www/html/.integration/new-home-sidebar.php > "$out/sidebar.json"
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/new-home/sidebar.mjs
# The article header on the cover (mc-cover-hero) copies two templates of td-standard-pack, active since the part above.
hero=.artifacts/cover-hero
mkdir -p "$hero" "$site/.integration/cover-hero"
rm -rf "$mu/mc-cover-hero"
cp -a wordpress/mu-plugins/mc-cover-hero{,.php} "$mu/"
cp tests/cover-hero/*.jpg "$site/.integration/cover-hero/"
cp tests/cover-hero/setup.php "$site/.integration/cover-hero-setup.php"
sed 's/hs_reader_/hs_test_/g' wordpress/mu-plugins/hs-manacost-reader/article-favorite.php > "$site/.integration/cover-hero/article-favorite.php"
cp tests/cover-hero/reader.php "$mu/integration-cover-hero-reader.php"
chmod -R a+rX "$mu/mc-cover-hero" "$mu/mc-cover-hero.php" "$mu/integration-cover-hero-reader.php" "$site/.integration"
cli eval-file /var/www/html/.integration/cover-hero-setup.php > "$hero/fixture.json"
cover_hero() {
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/cover-hero/browser.mjs "$@"
}
cover_hero off
# Two covers without a palette, then none.
[[ $(cli mc-cover backfill --limit=20) == *'Готово: 2 из 2'* ]]
[[ $(cli mc-cover backfill --limit=20) == *'Готово: 0 из 0'* ]]
cli option update mc_cover_hero_enabled 1 --quiet
cover_hero
cli option delete mc_cover_hero_enabled --quiet
rm "$mu/integration-cover-hero-reader.php"
echo 'New home page integration OK'
