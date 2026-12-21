#!/usr/bin/env bash
set -euo pipefail

repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$repo_root"

if [[ ! -x vendor/bin/phpcs || ! -x vendor/bin/phpstan ]]; then
    echo "Quality tools are missing. Run: composer install --no-interaction --prefer-dist" >&2
    exit 2
fi

base_ref=${CODE_QUALITY_BASE:-}
if [[ -z "$base_ref" ]] && git rev-parse --verify origin/main >/dev/null 2>&1; then
    base_ref=$(git merge-base HEAD origin/main)
fi
if [[ -z "$base_ref" ]] && git rev-parse --verify HEAD^ >/dev/null 2>&1; then
    base_ref=HEAD^
fi
if [[ -z "$base_ref" ]]; then
    base_ref=HEAD
fi
if ! git rev-parse --verify "$base_ref^{commit}" >/dev/null 2>&1; then
    echo "Cannot resolve CODE_QUALITY_BASE=$base_ref" >&2
    exit 2
fi

ops/code-quality/check-baseline-ratchet.py --base "$base_ref"

# Bound the local coordinator and its single worker. Hosted CI stays parallel.
phpstan=(vendor/bin/phpstan analyse --no-progress)
if [[ -z "${GITHUB_ACTIONS:-}" ]]; then
    phpstan+=(--configuration=ops/code-quality/phpstan-local.neon --memory-limit=2G)
else
    phpstan+=(--configuration=phpstan.neon.dist)
fi

mapfile -t changed_php < <(
    {
        git diff --diff-filter=ACMR --name-only "$base_ref" -- wordpress/mu-plugins
        git ls-files --others --exclude-standard -- wordpress/mu-plugins
    } | awk '/\.php$/ && !seen[$0]++'
)

if (( ${#changed_php[@]} > 0 )); then
    echo "WPCS and PHP compatibility: ${#changed_php[@]} changed first-party PHP file(s)"
    vendor/bin/phpcs --standard=phpcs.xml.dist "${changed_php[@]}"
    vendor/bin/phpcs --standard=phpcompat.xml.dist "${changed_php[@]}"
    vendor/bin/phpcs --standard=phpcs-strict.xml.dist "${changed_php[@]}"
    "${phpstan[@]}" --level=7 "${changed_php[@]}"
    ops/code-quality/check-php-structure.py --base "$base_ref" "${changed_php[@]}"
else
    echo "WPCS and PHP compatibility: no changed first-party PHP files"
fi

"${phpstan[@]}"
