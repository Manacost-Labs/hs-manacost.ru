#!/usr/bin/env bash
# «Шорткоды → Все шорткоды» (manacost-shortcodes gallery) in a disposable WordPress with the
# production shortcode plugins: every registered tag listed, live previews, filters, copy,
# permissions of a writer, and the preview endpoint closed to guests and caches.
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
out="$ROOT_DIR/.artifacts/shortcodes-gallery"
mkdir -p "$out" "$site/.integration"
cp tests/shortcodes-gallery/setup.php "$site/.integration/shortcodes-gallery-setup.php"
cp tests/shortcodes-gallery/fixture-plugin.php "$site/wp-content/mu-plugins/zz-shortcodes-gallery-fixture.php"
chmod 0644 "$site/.integration/shortcodes-gallery-setup.php" "$site/wp-content/mu-plugins/zz-shortcodes-gallery-fixture.php"
# Production plugins that register shortcodes (start.sh copies only the base set). A plugin
# that is no longer in the repository is skipped: the gallery lists whatever is registered.
candidates=(manacost-shortcodes td-composer td-standard-pack koloda-vip-locker koloda-content-shortcodes wp-kolodahearthstone-banner wp-kolodahearthstone-spoilers hs-tooltip manacost-arena-feed hs-parses-graphs-wp wp-manacost-decks_old hs-manacost-inline-deck members ad-inserter)
plugins=()
for plugin in "${candidates[@]}"; do
    [[ -d "wordpress/plugins/$plugin" ]] || continue
    plugins+=("$plugin")
    rm -rf "$site/wp-content/plugins/$plugin"
    cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/$plugin"
    find "$site/wp-content/plugins/$plugin" -type d -exec chmod 0755 {} +
    find "$site/wp-content/plugins/$plugin" -type f -exec chmod 0644 {} +
done
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate "${plugins[@]}" --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/shortcodes-gallery-setup.php > "$out/fixture.json"
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=2 --memory=2g --pids-limit=512 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/shortcodes-gallery/browser.mjs
# The gallery reads only: no post, option or meta changed while every preview rendered.
"${compose[@]}" run --rm -T cli eval 'echo wp_json_encode( array( "pinned" => get_option( "hs_bg_games_pinned", null ), "svl_code_posts" => get_option( "svl_code_posts", null ) ) );' > "$out/after.json"
python3 - "$out/after.json" <<'PY'
import json
import sys
after = json.load(open(sys.argv[1]))
if after["svl_code_posts"] not in (None, [], {}):
    raise SystemExit(f"A preview wrote the VIP code map: {after['svl_code_posts']!r}")
PY
echo 'Shortcode gallery integration: PASS'
