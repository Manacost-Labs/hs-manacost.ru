#!/usr/bin/env bash
# «Пользователи → HearthPulse» on a disposable integration WordPress with a fixture database.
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
mkdir -p .artifacts/hearthpulse-users/screenshots "$site/.integration"
database="$site/.integration/hearthpulse-users.sqlite"
php tests/hearthpulse-users/fixture-db.php "$database" > /dev/null
before=$(php tests/hearthpulse-users/verify-db.php "$database" digest)
# The web server (www-data) grants and revokes access in this disposable file and its journal.
chmod 0666 "$database"
cp tests/hearthpulse-users/probe.php "$site/wp-content/mu-plugins/zz-hearthpulse-users-probe.php"
cp tests/hearthpulse-users/setup.php "$site/.integration/hearthpulse-users-setup.php"
chmod 0777 "$site/.integration"
chmod 0644 "$site/wp-content/mu-plugins/zz-hearthpulse-users-probe.php" "$site/.integration/hearthpulse-users-setup.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
WP_HP_USERS_PASSWORD=$(openssl rand -hex 24)
export WP_HP_USERS_PASSWORD
"${compose[@]}" run --rm -T --env WP_HP_USERS_PASSWORD cli eval-file /var/www/html/.integration/hearthpulse-users-setup.php > .artifacts/hearthpulse-users/fixture.json
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    --env WP_HP_USERS_PASSWORD -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/hearthpulse-users/browser.mjs
WP_TEST_ADMIN_USER=$(sed -n 's/^WP_TEST_ADMIN_USER=//p' .artifacts/integration/runtime.env) \
    php tests/hearthpulse-users/verify-db.php "$database" check "$before"
echo 'HearthPulse users integration: PASS'
