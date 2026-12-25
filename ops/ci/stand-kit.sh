#!/usr/bin/env bash
# Every GitHub machine with a WordPress stand needs the same downloads: the files of the checkout, the WordPress
# core and the browser test package. One cache entry, the kit, brings them all.
#   stand-kit.sh build   pack the kit from this checkout (Prepare CI tools, main only)
#   stand-kit.sh use     put its parts in place after the checkout
# The kit only saves time. A part that is missing or does not match this checkout is downloaded as usual.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
kit="${RUNNER_TEMP:?}/stand-kit"

case "${1:-}" in
    build)
        rm -rf "$kit"
        mkdir "$kit"
        bash ops/ci/prepare-wp-cli.sh
        bash ops/integration/wp-seed.sh build
        npm ci
        cp -a node_modules package.json package-lock.json "$kit/"
        cp -a .git/objects "$kit/objects"
        ;;
    use)
        # KIT names the restored entry. An interrupted download has no name and may leave some of the files.
        if [[ -z "${KIT:-}" ]]; then rm -rf "$kit"; fi
        if [[ -d "$kit/objects" ]]; then
            # The checkout step already read these objects. Later Git commands need them too.
            echo "$kit/objects" >>.git/objects/info/alternates
        fi
        if cmp -s "$kit/package.json" package.json && cmp -s "$kit/package-lock.json" package-lock.json; then
            mv -T "$kit/node_modules" node_modules
        else
            npm ci
        fi
        if ! bash ops/integration/wp-seed.sh check; then
            # start.sh will download the core with WP-CLI.
            bash ops/ci/prepare-wp-cli.sh
            sudo install -m 0755 "$RUNNER_TEMP/wp-cli.phar" /usr/local/bin/wp
        fi
        ;;
    *) exit 2 ;;
esac
