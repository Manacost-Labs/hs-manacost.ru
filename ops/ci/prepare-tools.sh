#!/usr/bin/env bash
# Build from a minimal context. No application code or operator credentials enter the image.
set -euo pipefail
if [[ ${1:-} == run ]]; then
    shift
    if [[ -z ${READER_IMAGE:-} ]]; then
        exec "$@"
    fi
    network=(--network none)
    if [[ $1 == ./ops/smoke-check.sh ]]; then network=(); fi
    exec docker run --rm "${network[@]}" --cpus=2 --memory=3g --pids-limit=512 --shm-size=512m \
        --user "$(id -u):$(id -g)" -e HOME=/tmp -e CI=true -e GITHUB_ACTIONS=true \
        --cap-drop=ALL --security-opt=no-new-privileges -v "$PWD:/work" "$READER_IMAGE" "$@"
fi
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cp package.json package-lock.json "$RUNNER_TEMP/wp-cli.phar" "$tmp/"
docker build --file ops/ci/ci-tools.Dockerfile --tag hs-reader-tools:ci "$tmp"
