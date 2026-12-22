#!/usr/bin/env bash
# Deterministic filesystem image for the bind-mounted site and host WP-CLI.
# The PHP and MariaDB images stay pinned by digest in compose.yml.
set -euo pipefail

# The only pin of the CI core. It must match the production core in config/site-host.json.
version=6.9.12
image_sha256=fa57c30dcfb5a1dd981393b55a4108e9a22f1137b546ce12a15f517af9adebf4
image="${RUNNER_TEMP:-}/wp-seed.tar"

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
            --mtime=@0 --mode='u=rwX,go=rX' -C "$tmp" -cf "$tmp/image.tar" wordpress wp-cli.phar
        verified_image "$tmp/image.tar"
        mv -Tf "$tmp/image.tar" "$image"
        ;;
    cli)
        # prepare-wp-cli.sh checks the phar again and downloads it on a miss.
        if verified_image "$image"; then
            tar -xf "$image" -C "$RUNNER_TEMP" wp-cli.phar
        fi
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
