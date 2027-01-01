#!/usr/bin/env bash
# Article image frame on a real WordPress + Newspaper article: uploads through the media library,
# the stored classification, the rendered classes and the look at 320–1440 px. The same article has a
# picture without a file for hs-lost-images and lazy pictures for hs-smooth-loading.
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
mkdir -p .artifacts/image-frame/screenshots
cp wordpress/mu-plugins/{hs-article-image-frame,hs-lost-images,hs-smooth-loading}.php "$site/wp-content/mu-plugins/"
rm -rf "$site/wp-content/mu-plugins/"{hs-article-image-frame,hs-lost-images,hs-smooth-loading}
cp -a wordpress/mu-plugins/{hs-article-image-frame,hs-lost-images,hs-smooth-loading} "$site/wp-content/mu-plugins/"
cp tests/image-frame/setup.php "$site/.integration/image-frame-setup.php"
cp tests/image-frame/render.php "$site/.integration/image-frame-render.php"
cp tests/smooth-loading/first-screen.php "$site/.integration/first-screen.php"
find "$site/.integration" "$site/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$site/.integration" "$site/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/first-screen.php
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/image-frame-setup.php > .artifacts/image-frame/fixture.json
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/image-frame-render.php > .artifacts/image-frame/before.json
# The backfill for pictures uploaded before the frame: count, apply, then a no-op second run.
"${compose[@]}" run --rm cli hs-image-frame classify --dry-run > .artifacts/image-frame/backfill-dry-run.txt
# --after skips everything up to that attachment: past the only pending picture nothing is left.
# shellcheck disable=SC2016
legacy_id=$(php -r '$f = json_decode((string) file_get_contents($argv[1]), true); echo (int) ($f["ids"]["legacy"] ?? 0);' .artifacts/image-frame/fixture.json)
"${compose[@]}" run --rm cli hs-image-frame classify --dry-run "--after=$legacy_id" > .artifacts/image-frame/backfill-after.txt
"${compose[@]}" run --rm cli hs-image-frame classify > .artifacts/image-frame/backfill.txt
"${compose[@]}" run --rm cli hs-image-frame classify > .artifacts/image-frame/backfill-again.txt
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/image-frame-render.php > .artifacts/image-frame/after.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    sh -c 'node tests/image-frame/browser.mjs && node tests/lost-images/browser.mjs && node tests/smooth-loading/browser.mjs && node tests/smooth-loading/failed.mjs && node tests/smooth-loading/motion.mjs && node tests/image-frame/integration.mjs'
