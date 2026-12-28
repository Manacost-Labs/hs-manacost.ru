#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
RUNTIME_DIR="$ROOT_DIR/.artifacts/integration"
SITE_DIR="$RUNTIME_DIR/site"
ENV_FILE="$RUNTIME_DIR/runtime.env"
COMPOSE_FILE="$ROOT_DIR/ops/integration/compose.yml"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")

if [[ ! "${WP_TEST_PORT:-8888}" =~ ^[0-9]+$ ]] \
    || (( ${WP_TEST_PORT:-8888} < 1024 || ${WP_TEST_PORT:-8888} > 65535 )); then
    echo "WP_TEST_PORT must be an unprivileged TCP port" >&2
    exit 2
fi

docker_command=(docker)
if ! docker info >/dev/null 2>&1; then
    docker_command=(sudo -n docker)
fi

mkdir -p "$RUNTIME_DIR"
rm -rf "$SITE_DIR"
mkdir -p "$SITE_DIR/wp-content/mu-plugins" "$SITE_DIR/wp-content/plugins" "$SITE_DIR/wp-content/themes"

db_password=$(openssl rand -hex 24)
db_root_password=$(openssl rand -hex 24)
admin_password=$(openssl rand -base64 30 | tr -d '/+=' | head -c 30)
cat >"$ENV_FILE" <<EOF
WP_TEST_DB_PASSWORD=$db_password
WP_TEST_DB_ROOT_PASSWORD=$db_root_password
WP_TEST_ADMIN_USER=integration-admin
WP_TEST_ADMIN_PASSWORD=$admin_password
WP_TEST_PORT=${WP_TEST_PORT:-8888}
WP_TEST_SITE_PATH=$SITE_DIR
EOF
chmod 600 "$ENV_FILE"

compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file "$ENV_FILE" -f "$COMPOSE_FILE")
# A GitHub machine has none of the images. Fetch them apart from the start: only a download may be repeated.
# The workflow begins the downloads before the checkout, and several stands may start side by side. Docker does not
# share the work of two downloads of one image: both unpack every layer. So one works and the others wait for it.
pull() {
    local image
    if [[ "${GITHUB_ACTIONS:-}" != true ]]; then return 0; fi
    for image in "$@"; do
        (
            exec 9>"$RUNNER_TEMP/image-${image##*:}.lock"
            flock --timeout 60 9 || echo "Nobody finished the download of $image in a minute." >&2
            "${docker_command[@]}" image inspect "$image" >/dev/null 2>&1 ||
                bash "$ROOT_DIR/ops/integration/pull-images.sh" "${docker_command[@]}" pull --quiet "$image"
        )
    done
}
# WordPress does not need the browser. The last lines join its download.
pull 'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' &
browser=$!
# The database needs none of the files below, and its first start takes 4 seconds.
{
    database_image=$("${compose[@]}" config --images database)
    pull "$database_image"
    "${compose[@]}" up -d database
} &
database=$!
# If a step fails before the database starts, let it start: the cleanup of the suite follows.
trap 'wait "$database" || true' EXIT

wp_version=$(bash "$ROOT_DIR/ops/integration/wp-seed.sh" version)
bash "$ROOT_DIR/ops/integration/wp-seed.sh" site "$wp_version" "$SITE_DIR"
for plugin in classic-editor hs-manacost-inline-deck hs-parses-graphs-wp wp-kolodahearthstone-spoilers wp-manacost-decks_old; do
    cp -a "$ROOT_DIR/wordpress/plugins/$plugin" "$SITE_DIR/wp-content/plugins/$plugin"
done
cp -a "$ROOT_DIR/wordpress/themes/Newspaper_new" "$SITE_DIR/wp-content/themes/Newspaper_new"
mkdir -p "$SITE_DIR/.integration"
cp "$ROOT_DIR/ops/integration/wordpress-tests.php" "$SITE_DIR/.integration/wordpress-tests.php"
cp "$ROOT_DIR/ops/integration/dashboard-latest-decks.php" "$SITE_DIR/.integration/dashboard-latest-decks.php"
cp "$ROOT_DIR/tests/fixtures/admin-meta-key-cache-integration.php" "$SITE_DIR/.integration/admin-meta-key-cache.php"
cp "$ROOT_DIR/tests/fixtures/admin-media-months-cache-integration.php" "$SITE_DIR/.integration/admin-media-months-cache.php"
cp "$ROOT_DIR/tests/fixtures/article-cover-integration.php" "$SITE_DIR/.integration/article-cover.php"
cp "$ROOT_DIR/tests/fixtures/deck-image-integration.php" "$SITE_DIR/.integration/deck-image.php"
cp "$ROOT_DIR/tests/fixtures/deck-events-schema-integration.php" "$SITE_DIR/.integration/deck-events-schema.php"
cp "$ROOT_DIR/tests/fixtures/deck-feed-layout-integration.php" "$SITE_DIR/.integration/deck-feed-layout.php"
cp "$ROOT_DIR/tests/fixtures/deck-card-archetype-integration.php" "$SITE_DIR/.integration/deck-card-archetype.php"
cp "$ROOT_DIR/tests/fixtures/deck-archive-integration.php" "$SITE_DIR/.integration/deck-archive.php"
cp "$ROOT_DIR/tests/fixtures/deck-feed-index-integration.php" "$SITE_DIR/.integration/deck-feed-index.php"
cp "$ROOT_DIR/tests/fixtures/deck-archetype-translation-integration.php" "$SITE_DIR/.integration/deck-archetype-translation.php"
cp "$ROOT_DIR/tests/fixtures/morph-decks-integration.php" "$SITE_DIR/.integration/morph-decks.php"
cp "$ROOT_DIR/tests/fixtures/listing-thumbnails-integration.php" "$SITE_DIR/.integration/listing-thumbnails.php"
cp "$ROOT_DIR/tests/fixtures/optimizer-missed-integration.php" "$SITE_DIR/.integration/optimizer-missed.php"
cp "$ROOT_DIR/tests/fixtures/image-edge-purge-integration.php" "$SITE_DIR/.integration/image-edge-purge.php"
cp "$ROOT_DIR/tests/fixtures/english-edition-integration.php" "$SITE_DIR/.integration/english-edition.php"
# Classes of the production SEO plugin for that check; the plugin itself stays inactive here.
cp -R "$ROOT_DIR/wordpress/plugins/indexpilot/src" "$SITE_DIR/.integration/indexpilot-src"
cp "$ROOT_DIR/tests/fixtures/search-integration.php" "$SITE_DIR/.integration/search.php"
mkdir -p "$SITE_DIR/wp-content/uploads"
mkdir -p "$SITE_DIR/wp-content/cache"
find "$SITE_DIR" -type d -exec chmod 0755 {} +
# The site lets browsers keep these files for a year. The stand sends no such header, and Chrome keeps a file for a
# tenth of its age: dated seconds ago, it is downloaded again and again, the more often the faster the stand starts.
find "$SITE_DIR" -type f -exec touch -d '30 days ago' {} +
find "$SITE_DIR" -type f -exec chmod 0644 {} +
chmod 0777 "$SITE_DIR/wp-content/uploads"
chmod 0777 "$SITE_DIR/wp-content/cache"

stand_images=$("${compose[@]}" config --images)
mapfile -t stand_images <<<"$stand_images"
pull "${stand_images[@]}"
wait "$database"
# Without --wait the first requests come too early and leave PHP warnings about the database in the log.
"${compose[@]}" up -d --wait database wordpress

for _ in $(seq 1 600); do
    if curl --fail --silent --output /dev/null "http://127.0.0.1:${WP_TEST_PORT:-8888}/wp-admin/install.php"; then
        break
    fi
    sleep 0.2
done
curl --fail --silent --output /dev/null "http://127.0.0.1:${WP_TEST_PORT:-8888}/wp-admin/install.php"

set -a
# shellcheck disable=SC1090
source "$ENV_FILE"
set +a
"${compose[@]}" run --rm cli core install \
    --url="http://127.0.0.1:${WP_TEST_PORT}" \
    --title="Manacost Integration" \
    --admin_user="$WP_TEST_ADMIN_USER" \
    --admin_password="$WP_TEST_ADMIN_PASSWORD" \
    --admin_email="integration@example.invalid" \
    --skip-email --quiet
cp -a "$ROOT_DIR/wordpress/mu-plugins/." "$SITE_DIR/wp-content/mu-plugins/"
cp "$ROOT_DIR/tests/fixtures/partner-wallpaper-theme.php" "$SITE_DIR/wp-content/mu-plugins/integration-partner-wallpaper.php"
find "$SITE_DIR/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$SITE_DIR/wp-content/mu-plugins" -type f -exec touch -d '30 days ago' {} +
find "$SITE_DIR/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
# Share a container, but boot WordPress afresh after each configuration change.
# Only the explicitly generated Apache rules belong in .htaccess.
"${compose[@]}" run --rm -T --entrypoint sh cli -eu -s >"$RUNTIME_DIR/rewrite.tmp" <<'WP_SETUP'
{
    wp theme activate Newspaper_new --quiet >&2
    wp plugin activate classic-editor hs-manacost-inline-deck wp-kolodahearthstone-spoilers --quiet >&2
    wp option update permalink_structure '/%postname%/' --quiet >&2
    wp eval 'flush_rewrite_rules(); global $wp_rewrite; echo $wp_rewrite->mod_rewrite_rules();'
} </dev/null
WP_SETUP
mv "$RUNTIME_DIR/rewrite.tmp" "$SITE_DIR/.htaccess"
chmod 0644 "$SITE_DIR/.htaccess"

wait "$browser"
printf 'Integration WordPress is ready at http://127.0.0.1:%s\n' "$WP_TEST_PORT"
