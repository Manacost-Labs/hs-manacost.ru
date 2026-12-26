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

full_phpstan() {
    local cache=.artifacts/phpstan/resultCache.php
    local stubs=vendor/php-stubs/wordpress-stubs/wordpress-stubs.php
    # On a cold worker, reading the 5 MiB WordPress stubs for each new symbol
    # exhausts 2 GiB. Prime reflection data in a separate, sequential process.
    # Explicit file arguments cannot populate the full analysis result cache.
    if [[ -z "${GITHUB_ACTIONS:-}" && ( ! -s "$cache" || "$stubs" -nt "$cache" ||
            ops/code-quality/phpstan-local.neon -nt "$cache" ) ]]; then
        "${phpstan[@]}" wordpress/mu-plugins/*.php
    fi
    exec "${phpstan[@]}"
}

if [[ "$half" == full ]]; then
    full_phpstan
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

# A renamed file counts as a new one: comparing names needs no old file version,
# which CI may still have to download. A failure must not look like an empty list.
changed=$(git diff --no-renames --diff-filter=ACM --name-only "$base_ref" -- wordpress/mu-plugins)
untracked=$(git ls-files --others --exclude-standard -- wordpress/mu-plugins)
mapfile -t changed_php < <(awk '/\.php$/ && !seen[$0]++' <<<"$changed"$'\n'"$untracked")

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

ops/code-quality/check-plugins.py --base "$base_ref"
ops/code-quality/check-architecture.py --base "$base_ref"

if [[ "$half" == both ]]; then
    full_phpstan
fi
