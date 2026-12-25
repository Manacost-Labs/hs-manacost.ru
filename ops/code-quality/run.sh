#!/usr/bin/env bash
# Coding rules for the changed files, then PHPStan for the whole code.
# CI runs the two halves side by side: run.sh changed, run.sh full.
set -euo pipefail

half=${1:-both}
if [[ ! "$half" =~ ^(both|changed|full)$ ]]; then
    echo "Usage: ops/code-quality/run.sh [changed|full]" >&2
    exit 2
fi

repo_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$repo_root"

if [[ ! -x vendor/bin/phpcs || ! -x vendor/bin/phpstan ]]; then
    echo "Quality tools are missing. Run: composer install --no-interaction --prefer-dist" >&2
    exit 2
fi

# Bound the local coordinator and its single worker. Hosted CI stays parallel.
phpstan=(vendor/bin/phpstan analyse --no-progress)
if [[ -z "${GITHUB_ACTIONS:-}" ]]; then
    phpstan+=(--configuration=ops/code-quality/phpstan-local.neon --memory-limit=2G)
else
    phpstan+=(--configuration=phpstan.neon.dist)
fi

if [[ "$half" == full ]]; then
    exec "${phpstan[@]}"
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
    # CI clones without old file versions. This gets all of them in one request.
    git diff --shortstat "$base_ref" -- "${changed_php[@]}"
    ops/code-quality/check-php-structure.py --base "$base_ref" "${changed_php[@]}"
else
    echo "WPCS and PHP compatibility: no changed first-party PHP files"
fi

if [[ "$half" == both ]]; then
    "${phpstan[@]}"
fi
