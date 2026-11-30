#!/usr/bin/env bash
# Shared media favourites (hs-media-favorites) in a disposable WordPress: star, «Избранное» tab, two accounts.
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
mkdir -p .artifacts/media-favorites "$site/.integration"
cp tests/media-favorites/setup.php "$site/.integration/media-favorites-setup.php"
cp wordpress/mu-plugins/hs-media-favorites.php "$site/wp-content/mu-plugins/"
cp -a wordpress/mu-plugins/hs-media-favorites "$site/wp-content/mu-plugins/"
find "$site/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$site/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
chmod 0644 "$site/.integration/media-favorites-setup.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/media-favorites-setup.php > .artifacts/media-favorites/fixture.json
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/media-favorites/browser.mjs
star_id=$(python3 -c 'import json; print(json.load(open(".artifacts/media-favorites/fixture.json"))["star"])')
# The last browser step leaves the shared star on: it is stored once, on the attachment.
"${compose[@]}" run --rm -T cli post meta get "$star_id" _hs_media_favorite > .artifacts/media-favorites/meta.txt
[[ $(tr -d '\r\n' < .artifacts/media-favorites/meta.txt) == 1 ]] || { echo 'favourite flag not stored on the attachment' >&2; exit 1; }
echo 'Media favourites integration: PASS'
