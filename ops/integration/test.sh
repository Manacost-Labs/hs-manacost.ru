#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
ENV_FILE="$ROOT_DIR/.artifacts/integration/runtime.env"
COMPOSE_FILE="$ROOT_DIR/ops/integration/compose.yml"

[[ -f "$ENV_FILE" ]] || { echo "Run ops/integration/start.sh first" >&2; exit 1; }

docker_command=(docker)
if ! docker info >/dev/null 2>&1; then
    docker_command=(sudo -n docker)
fi
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file "$ENV_FILE" -f "$COMPOSE_FILE")

"${compose[@]}" run --rm -e HS_MANACOST_S3_RESTORE=1 cli eval-file /var/www/html/.integration/wordpress-tests.php
# Match Apache's local-only URL constants before the domain bootstrap MU loads.
"${compose[@]}" run --rm -e WP_ENVIRONMENT_TYPE=local \
    -e "WORDPRESS_CONFIG_EXTRA=define('WP_HOME', 'http://127.0.0.1:${WP_TEST_PORT:-8888}'); define('WP_SITEURL', WP_HOME); define('DISABLE_WP_CRON', true);" \
    cli eval-file /var/www/html/.integration/admin-meta-key-cache.php
"${compose[@]}" run --rm -e WP_ENVIRONMENT_TYPE=local \
    -e "WORDPRESS_CONFIG_EXTRA=define('WP_HOME', 'http://127.0.0.1:${WP_TEST_PORT:-8888}'); define('WP_SITEURL', WP_HOME); define('DISABLE_WP_CRON', true);" \
    cli eval-file /var/www/html/.integration/admin-media-months-cache.php
post_id=$("${compose[@]}" run --rm cli option get hs_integration_post_id)
printf 'WP_TEST_POST_ID=%s\nWP_TEST_DATASET_SIZE=1\n' "$post_id" >>"$ENV_FILE"
views_json=$(curl --fail --silent \
    --data-urlencode action=td_ajax_get_views \
    --data-urlencode "post_id=$post_id" \
    "http://127.0.0.1:${WP_TEST_PORT:-8888}/wp-admin/admin-ajax.php")
# PHP, not the shell, expands its argv expressions.
# shellcheck disable=SC2016
php -r '$d=json_decode($argv[1], true); $id=(string)$argv[2]; if (!is_array($d) || (int)($d[$id] ?? -1) !== 41) { fwrite(STDERR, "views endpoint contract failed\n"); exit(1); }' "$views_json" "$post_id"
printf 'WordPress integration behaviour: OK\n'

"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/search.php
search_headers=$(mktemp)
search_json=$(curl --fail --silent --get --dump-header "$search_headers" --data-urlencode 'q=друид' \
    "http://127.0.0.1:${WP_TEST_PORT:-8888}/wp-json/hs-search/v1/suggest")
grep -qi '^x-hs-search: early' "$search_headers" || { echo 'search endpoint did not use the early path' >&2; exit 1; }
rm -f "$search_headers"
# shellcheck disable=SC2016
php -r '$d=json_decode($argv[1], true); $p=$d["posts"][0]["url"] ?? ""; if (!is_array($d) || true !== ($d["ready"] ?? null) || "" === $p || "/" !== $p[0]) { fwrite(STDERR, "search endpoint contract failed\n"); exit(1); }' "$search_json"
printf 'Search endpoint: OK\n'
# shellcheck disable=SC2016
"${compose[@]}" run --rm cli eval '$c = (array) get_option("hs_integration_search_cleanup", array()); foreach ((array) ($c["posts"] ?? array()) as $id) { wp_delete_post((int) $id, true); } if (!empty($c["term"])) { wp_delete_term((int) $c["term"], "category"); } delete_option("hs_integration_search_cleanup"); echo "Search fixtures removed\n";'

# The parallel visual suite needs only the site state built above; the media
# upload and editor checks below run in the behaviour suite.
if [[ "${HS_INTEGRATION_FIXTURES_ONLY:-0}" == "1" ]]; then
    exit 0
fi

# Tag pages use the rubric page design: header, a tab to the post's rubric, the list; «Популярные» is noindex.
# shellcheck disable=SC2016
tag_post=$("${compose[@]}" run --rm cli eval '$c = get_term_by("slug", "integration-category", "category"); $id = wp_insert_post(array("post_title" => "Integration tag post", "post_status" => "publish", "post_category" => array((int) $c->term_id), "tags_input" => array("integration tag")), true); if (is_wp_error($id)) { throw new RuntimeException("Tag page fixture failed."); } echo (int) $id;')
tag_url="http://127.0.0.1:${WP_TEST_PORT:-8888}/tag/integration-tag/"
tag_html=$(curl --fail --silent "$tag_url")
for needle in '<h1 class="hs-cat-head__title">Integration tag</h1>' '<span aria-current="page">Тег «integration tag»</span>' \
    "<a class=\"hs-cat-tab\" href=\"http://127.0.0.1:${WP_TEST_PORT:-8888}/category/integration-category/\">" '>Integration tag post</a>' 'data-hs-cat-list'; do
    grep -qF "$needle" <<<"$tag_html" || { echo "Tag page is missing: $needle" >&2; exit 1; }
done
grep -qF "<meta name='robots' content='noindex, follow' />" <<<"$(curl --fail --silent "${tag_url}?sort=popular")" \
    || { echo 'The popular order of a tag page is indexable' >&2; exit 1; }
"${compose[@]}" run --rm cli eval "wp_delete_post($tag_post, true); \$t = get_term_by('slug', 'integration-tag', 'post_tag'); if (\$t) { wp_delete_term((int) \$t->term_id, 'post_tag'); }"
printf 'Tag pages: OK\n'

# Run the real native uploader, not media_handle_sideload or a mocked API.
# shellcheck disable=SC2016
"${compose[@]}" run --rm cli eval 'if ("local" !== wp_get_environment_type() || "127.0.0.1" !== wp_parse_url(home_url(), PHP_URL_HOST)) { throw new RuntimeException("Disposable loopback WordPress is required."); }'
"${docker_command[@]}" run --rm --network host --ipc=host \
    --env-file "$ENV_FILE" -e HS_MEDIA_TEST_DISPOSABLE=1 -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node ops/integration/media-upload.mjs
cp "$ROOT_DIR/.artifacts/integration/media-upload-report.json" "$ROOT_DIR/.artifacts/integration/site/.integration/"
cp "$ROOT_DIR/ops/integration/media-upload-check.php" "$ROOT_DIR/.artifacts/integration/site/.integration/"
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/media-upload-check.php

# Explicitly requested editor suggestions, tested only on this disposable stack.
"$ROOT_DIR/tests/editor-ai/run.sh"
