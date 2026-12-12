#!/usr/bin/env bash
# Dedicated disposable WordPress site. Never reuse an existing stack.
set -euo pipefail
cd "$(dirname "$0")/../.."
source ops/integration/scope.sh
project=$(integration_project_name "$PWD")
export WP_TEST_PORT="${WP_TEST_PORT:-8888}"
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
containers=$("${docker_command[@]}" ps --all --filter "label=com.docker.compose.project=$project" --format '{{.ID}}')
if [[ -n "$containers" ]]; then
    echo "Use a free integration checkout." >&2
    exit 2
fi
trap 'ops/integration/stop.sh' EXIT
ops/integration/start.sh
site=.artifacts/integration/site
cp tests/seo-recovery/setup.php "$site/.integration/seo-setup.php"
compose=("${docker_command[@]}" compose --project-name "$project" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli plugin activate wp-manacost-decks_old --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/seo-setup.php
node tests/seo-recovery/browser.mjs
node tests/seo-recovery/public.mjs
cp tests/seo-recovery/local-picks.php "$site/wp-content/mu-plugins/zz-seo-local-picks.php"
EXPECT_PICKS=3 node tests/seo-recovery/public.mjs
