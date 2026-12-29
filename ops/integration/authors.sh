#!/usr/bin/env bash
# Authors page (/avtory/) and the author card of a tag on a disposable integration WordPress with the Newspaper theme.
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
out=.artifacts/authors
mkdir -p "$out/screenshots" "$site/.integration"
cp tests/authors/setup.php "$site/.integration/authors-setup.php"
cp -a wordpress/mu-plugins/hs-authors{,.php} "$site/wp-content/mu-plugins/"
chmod -R a+rX "$site/wp-content/mu-plugins/hs-authors" "$site/.integration/authors-setup.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/avtory/"
cli=("${compose[@]}" run --rm -T cli)
"${cli[@]}" eval-file /var/www/html/.integration/authors-setup.php > "$out/fixture.json"
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/authors/browser.mjs
"${cli[@]}" option update hs_authors_disabled 1 --quiet
status=$(curl -sS -o /dev/null -w '%{http_code}' "$url")
"${cli[@]}" option delete hs_authors_disabled --quiet
[[ "$status" == 404 ]]
echo 'Authors integration OK'
