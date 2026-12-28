#!/usr/bin/env bash
# Archetype statistics (/archetypes/) on a disposable integration WordPress with the Newspaper theme.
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
mkdir -p .artifacts/archetypes/screenshots "$site/.integration/archetypes"
cp tests/fixtures/archetypes/*.json "$site/.integration/archetypes/"
cp tests/archetypes/setup.php "$site/.integration/archetypes-setup.php"
cp tests/archetypes/verify.php "$site/.integration/archetypes-verify.php"
# Fresh copies of the code under test, also when reusing a stack.
integration_refresh_tool_modules "$site/wp-content/mu-plugins"
cp wordpress/mu-plugins/hs-archetypes.php wordpress/mu-plugins/manacost-koloda-api.php "$site/wp-content/mu-plugins/"
cp wordpress/mu-plugins/hs-manacost-site-header/tree.php "$site/wp-content/mu-plugins/hs-manacost-site-header/"
rm -rf "$site/wp-content/mu-plugins/hs-archetypes"
cp -a wordpress/mu-plugins/hs-archetypes "$site/wp-content/mu-plugins/"
cp wordpress/plugins/wp-manacost-decks_old/templates/taxonomy-deck-archetype.php "$site/wp-content/plugins/wp-manacost-decks_old/templates/"
cp -a wordpress/plugins/wp-manacost-decks_old/{components,hs-deck-manager} "$site/wp-content/plugins/wp-manacost-decks_old/"
cp wordpress/plugins/wp-manacost-decks_old/includes/class-unified-hs-{article-deck,deck-visibility}.php "$site/wp-content/plugins/wp-manacost-decks_old/includes/"
cp wordpress/plugins/wp-manacost-decks_old/assets/js/{hs-deck-picture,hs-decks-front}.js "$site/wp-content/plugins/wp-manacost-decks_old/assets/js/"
cp wordpress/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css "$site/wp-content/plugins/wp-manacost-decks_old/assets/css/"
chmod 0644 "$site/wp-content/plugins/wp-manacost-decks_old/assets/js/"{hs-deck-picture,hs-decks-front}.js "$site/wp-content/plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css"
# The shared card tile style and the site lightbox.
cp wordpress/mu-plugins/hs-card-tile.php "$site/wp-content/mu-plugins/"
rm -rf "$site/wp-content/mu-plugins/hs-card-tile"
cp -a wordpress/mu-plugins/hs-card-tile "$site/wp-content/mu-plugins/"
find "$site/wp-content/mu-plugins/hs-card-tile" -type d -exec chmod 0755 {} +
rm -rf "$site/wp-content/mu-plugins/hs-manacost-lightbox"
cp -a wordpress/mu-plugins/hs-manacost-lightbox "$site/wp-content/mu-plugins/"
cp wordpress/mu-plugins/hs-manacost-lightbox.php "$site/wp-content/mu-plugins/"
find "$site/wp-content/mu-plugins/hs-manacost-lightbox" -type d -exec chmod 0755 {} +
find "$site/wp-content/mu-plugins/hs-manacost-lightbox" "$site/wp-content/mu-plugins/hs-manacost-lightbox.php" "$site/wp-content/mu-plugins/hs-card-tile" "$site/wp-content/mu-plugins/hs-card-tile.php" -type f -exec chmod 0644 {} +
# The site card tooltip: its dictionary gives Russian names, its script the card hover.
rm -rf "$site/wp-content/plugins/hs-tooltip"
cp -a wordpress/plugins/hs-tooltip "$site/wp-content/plugins/hs-tooltip"
find "$site/wp-content/plugins/hs-tooltip" "$site/wp-content/plugins/wp-manacost-decks_old/"{components,hs-deck-manager} -type d -exec chmod 0755 {} +
find "$site/wp-content/plugins/hs-tooltip" "$site/wp-content/plugins/wp-manacost-decks_old/"{components,hs-deck-manager} -type f -exec chmod 0644 {} +
find "$site/wp-content/mu-plugins/hs-archetypes" -type d -exec chmod 0755 {} +
find "$site/wp-content/mu-plugins/hs-archetypes" "$site/wp-content/mu-plugins/hs-archetypes.php" "$site/wp-content/mu-plugins/manacost-koloda-api.php" -type f -exec chmod 0644 {} +
# IndexPilot-like head: timing on template_redirect, social tags of the home page and the schema graph.
cp tests/archetypes/head-plugin.php "$site/wp-content/mu-plugins/zz-archetypes-head-fixture.php"
chmod 0644 "$site/wp-content/mu-plugins/zz-archetypes-head-fixture.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
# Production runs in Russian: dates read «14 декабря». The pinned core pack is unpacked directly, as the
# upgrader cannot replace the bind-mounted folder; without network the dates stay English.
mkdir -p "$site/wp-content/languages"
wp_version=$(bash ops/integration/wp-seed.sh version)
if [[ -f "$site/wp-content/languages/ru_RU.mo" ]] || { curl -fsSL --retry 2 -o .artifacts/archetypes/ru_RU.zip "https://downloads.wordpress.org/translation/core/$wp_version/ru_RU.zip" \
    && python3 -m zipfile -e .artifacts/archetypes/ru_RU.zip "$site/wp-content/languages/"; }; then
    chmod -R a+rX "$site/wp-content/languages"
    "${compose[@]}" run --rm -T cli option update WPLANG ru_RU --quiet
else
    echo 'ru_RU language pack unavailable; dates stay English.' >&2
fi
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/archetypes-setup.php > .artifacts/archetypes/fixture.json
# The parts share only the read-only pages of this stand. The longest ones start first.
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/support/run-parts.mjs tests/archetypes/{swaps,detail,browser,search}.mjs
integration_join_reports .artifacts/archetypes
# The frame budget of the deck view switch and the lightbox runs in a container of its own with two CPUs: under a
# one-CPU quota the browser's own threads stall the page's main thread at random (tests/archetypes/perf.mjs, as
# tests/card-library/perf.mjs); CPU throttling models the slow phone.
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=2 --memory=1g --pids-limit=256 \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/archetypes/perf.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/archetypes-verify.php
# Staging is hidden from search engines: the same pages keep noindex, nofollow there.
"${compose[@]}" run --rm -T cli option update blog_public 0 --quiet
"${docker_command[@]}" run --rm --network host --cpus=1 --memory=512m --pids-limit=128 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/archetypes/hidden.mjs
"${compose[@]}" run --rm -T cli option update blog_public 1 --quiet
