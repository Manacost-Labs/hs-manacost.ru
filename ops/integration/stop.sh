#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
ENV_FILE="$ROOT_DIR/.artifacts/integration/runtime.env"
COMPOSE_FILE="$ROOT_DIR/ops/integration/compose.yml"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")

if [[ ! -f "$ENV_FILE" ]]; then
    exit 0
fi

# Suites side by side on a disposable runner (ops/ci/lanes.sh): removing a network
# changes the addresses of the host, and the browsers of the neighbours lose requests.
if [[ "${HS_KEEP_STAND:-}" == 1 && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]; then
    exit 0
fi

docker_command=(docker)
if ! docker info >/dev/null 2>&1; then
    docker_command=(sudo -n docker)
fi

"${docker_command[@]}" compose \
    --project-name "$PROJECT_NAME" \
    --env-file "$ENV_FILE" \
    -f "$COMPOSE_FILE" down --volumes --remove-orphans
