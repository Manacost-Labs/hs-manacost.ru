#!/usr/bin/env bash
# «Картинка в тексте» on a disposable integration WordPress with the Newspaper theme: the image panel in
# the Classic Editor (author through KSES, keyboard, phone-width admin), the saved draft and its
# revisions, «Итог» at phone width and the published layouts at 320–1440 px.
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
mkdir -p .artifacts/article-images/screenshots "$site/.integration"
cp tests/article-images/setup.php "$site/.integration/article-images-setup.php"
cp tests/article-images/verify.php "$site/.integration/article-images-verify.php"
chmod 0644 "$site/.integration/article-images-setup.php" "$site/.integration/article-images-verify.php"
# Fresh copies of the plugins under test, also when reusing a stack.
for plugin in hs-article-images hs-editor-toolbar hs-old-guide-layout; do
    cp "wordpress/mu-plugins/$plugin.php" "$site/wp-content/mu-plugins/"
    rm -rf "$site/wp-content/mu-plugins/$plugin"
    cp -a "wordpress/mu-plugins/$plugin" "$site/wp-content/mu-plugins/$plugin"
done
find "$site/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$site/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
WP_IMAGES_AUTHOR_PASSWORD=$(openssl rand -hex 24)
export WP_IMAGES_AUTHOR_PASSWORD
"${compose[@]}" run --rm -T --env WP_IMAGES_AUTHOR_PASSWORD cli eval-file /var/www/html/.integration/article-images-setup.php > .artifacts/article-images/fixture.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    --env WP_IMAGES_AUTHOR_PASSWORD \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/article-images/browser.mjs
IMAGES_FIXTURE=$(cat .artifacts/article-images/fixture.json)
export IMAGES_FIXTURE
"${compose[@]}" run --rm -T --env IMAGES_FIXTURE cli eval-file /var/www/html/.integration/article-images-verify.php
echo 'Article images integration: PASS'
