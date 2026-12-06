#!/usr/bin/env bash
# VIP admin screens (koloda-vip-locker) on a disposable integration WordPress: menu, every screen,
# saves and the stored-option round-trip. Run on your own port: WP_TEST_PORT=8942 bash ops/integration/vip-admin.sh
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
mkdir -p .artifacts/vip-admin/screenshots "$site/.integration"
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
plugin=koloda-vip-locker
rm -rf "${site:?}/wp-content/plugins/$plugin"
cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/$plugin"
find "$site/wp-content/plugins/$plugin" -type d -exec chmod 0755 {} +
find "$site/wp-content/plugins/$plugin" -type f -exec chmod 0644 {} +
cp tests/vip-admin/setup.php "$site/.integration/vip-admin-setup.php"
cp tests/vip-admin/verify.php "$site/.integration/vip-admin-verify.php"
chmod 0644 "$site/.integration/vip-admin-setup.php" "$site/.integration/vip-admin-verify.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate "$plugin" --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/vip-admin-setup.php > .artifacts/vip-admin/fixture.json
install -m 0644 .artifacts/vip-admin/fixture.json "$site/.integration/vip-admin-fixture.json"
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/vip-admin/browser.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/vip-admin-verify.php
# The fixture holds a throwaway bot secret: keep it out of the artifacts once the run is over.
rm -f "$site/.integration/vip-admin-fixture.json"
python3 - <<'PY'
import json
from pathlib import Path
path = Path(".artifacts/vip-admin/fixture.json")
data = json.loads(path.read_text())
data["bot_secret"] = "<removed>"
data["snapshot"].pop("svl_bot_secret", None)
path.write_text(json.dumps(data, ensure_ascii=False, indent=2))
PY
# PHP notices, warnings and errors of the plugin during the run (WP_DEBUG logs to the web container).
"${compose[@]}" logs --no-color --since "$since" wordpress > .artifacts/vip-admin/php.log 2>&1 || true
if grep -E 'PHP (Notice|Warning|Deprecated|Fatal error|Parse error)' .artifacts/vip-admin/php.log | grep -q "plugins/$plugin/"; then
    grep -E 'PHP (Notice|Warning|Deprecated|Fatal error|Parse error)' .artifacts/vip-admin/php.log | grep "plugins/$plugin/" >&2
    echo 'VIP admin integration: FAIL (PHP notices from the plugin)' >&2
    exit 1
fi
echo 'VIP admin integration: PASS (menu, screens, saves, stored-option round-trip, no plugin PHP notices)'
