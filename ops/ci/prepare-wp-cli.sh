#!/usr/bin/env bash
# The cache is an optimization, never a trust boundary.
set -euo pipefail
phar="${RUNNER_TEMP:?}/wp-cli.phar"
verify() {
    printf '%s  %s\n' "${WP_CLI_SHA256:?}" "$1" | sha256sum --check --quiet -
}
if [[ -f "$phar" && ! -L "$phar" ]] && verify "$phar"; then
    exit 0
fi
tmp=$(mktemp "$RUNNER_TEMP/wp-cli.XXXXXXXX")
trap 'rm -f "$tmp"' EXIT
# One retry via the pinned release asset API when the release URL is unavailable.
for url in "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION:?}/wp-cli-$WP_CLI_VERSION.phar" \
           https://api.github.com/repos/wp-cli/wp-cli/releases/assets/487001819; do
    if curl -fsSL --connect-timeout 10 --max-time 60 --proto '=https' \
        -H 'Accept: application/octet-stream' "$url" >"$tmp" && verify "$tmp"; then
        mv -Tf "$tmp" "$phar"
        exit 0
    fi
done
echo 'Unable to obtain a verified WP-CLI release.' >&2
exit 1
