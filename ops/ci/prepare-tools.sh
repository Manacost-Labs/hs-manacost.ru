#!/usr/bin/env bash
# Build from a minimal context. No application code or operator credentials enter the image.
set -euo pipefail
if [[ ${1:-} == run ]]; then
    shift
    network=(--network none)
    yield=()
    # The analytics check runs beside the Reader tests, which judge single animation frames.
    if [[ $1 == ./ops/smoke-check.sh ]]; then network=(--cpu-shares=2) yield=(nice -n 19); fi
    if [[ -z ${READER_IMAGE:-} ]]; then
        exec "${yield[@]}" "$@"
    fi
    # Room for four browsers at once. The runner has nothing else to do, so every processor is theirs.
    exec docker run --rm "${network[@]}" --memory=6g --pids-limit=2048 --shm-size=1g \
        --user "$(id -u):$(id -g)" -e HOME=/tmp -e CI=true -e GITHUB_ACTIONS=true -e HS_BROWSER_JOBS \
        --cap-drop=ALL --security-opt=no-new-privileges -v "$PWD:/work" "$READER_IMAGE" "$@"
fi
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cp package.json package-lock.json "$RUNNER_TEMP/wp-cli.phar" "$tmp/"
docker build --file ops/ci/ci-tools.Dockerfile --tag hs-reader-tools:ci "$tmp"
