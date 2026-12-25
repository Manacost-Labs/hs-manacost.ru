#!/usr/bin/env bash
# Deterministic filesystem image for the bind-mounted site, one part of ops/ci/stand-kit.sh.
# The PHP and MariaDB images stay pinned by digest in compose.yml.
set -euo pipefail

# The only pin of the CI core. It must match the production core in config/site-host.json.
version=6.9.12
image_sha256=6ec8d83f52d77bbfb5e4880ca0af834f1522f34938446ce2356793d7e3e29cf4
image="${RUNNER_TEMP:-}/stand-kit/wp-seed.tar"

verified_image() {
    [[ -n ${RUNNER_TEMP:-} && -f $1 && ! -L $1 ]] &&
        printf '%s  %s\n' "$image_sha256" "$1" | sha256sum --check --quiet -
}

case "${1:-}" in
    version)
        echo "$version"
        ;;
    build)
        # Only the main workflow saves this file. Never snapshot a running site.
        tmp=$(mktemp -d "${RUNNER_TEMP:?}/wp-seed.XXXXXXXX")
        trap 'rm -rf "$tmp"' EXIT
        install -m 0644 "$RUNNER_TEMP/wp-cli.phar" "$tmp/wp-cli.phar"
        printf '%s  %s\n' "${WP_CLI_SHA256:?}" "$tmp/wp-cli.phar" | sha256sum --check --quiet -
        php "$tmp/wp-cli.phar" core download --version="$version" --skip-content --path="$tmp/wordpress" --quiet
        LC_ALL=C tar --sort=name --format=gnu --owner=0 --group=0 --numeric-owner \
            --mtime=@0 --mode='u=rwX,go=rX' -C "$tmp" -cf "$tmp/image.tar" wordpress
        verified_image "$tmp/image.tar"
        mv -Tf "$tmp/image.tar" "$image"
        ;;
    check)
        verified_image "$image"
        ;;
    site)
        if [[ $2 == "$version" ]] && verified_image "$image"; then
            # OPcache skips files with the reproducible archive timestamp (epoch zero).
            tar -xmf "$image" -C "$3" --strip-components=1 wordpress
            echo "Restored verified WordPress $version seed"
        else
            wp core download --version="$2" --skip-content --path="$3" --quiet
        fi
        ;;
    *) exit 2 ;;
esac
