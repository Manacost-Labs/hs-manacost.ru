#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
# With no explicit stage, preserve the local integration/visual/performance entry points.
stage=${HS_INTEGRATION_STAGE:-}
case "$stage" in
    ""|behaviour|admin-perf|editor-media|frontend-perf) ;;
    *) echo "Invalid HS_INTEGRATION_STAGE" >&2; exit 2 ;;
esac
if [[ -n "$stage" && ( "${RUN_VISUAL:-0}" == 1 || "${RUN_PERFORMANCE:-0}" == 1 || "${HS_INTEGRATION_FIXTURES_ONLY:-0}" == 1 ) ]]; then
    echo "Select a single integration stage or use the local run flags" >&2
    exit 2
fi
if [[ "$stage" == editor-media ]]; then
    export HS_INTEGRATION_EDITOR_MEDIA=true
    export HS_INTEGRATION_EDITOR_BATCH_ONLY=${HS_INTEGRATION_EDITOR_BATCH_ONLY:-true}
fi

trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT

"$ROOT_DIR/ops/integration/start.sh"
if [[ -z "$stage" || "$stage" == behaviour ]]; then
    "$ROOT_DIR/ops/integration/test.sh"
    if [[ "${RUN_VISUAL:-0}" != 1 && "${RUN_PERFORMANCE:-0}" != 1 ]]; then
        exit 0
    fi
fi

docker_command=(docker)
if ! docker info >/dev/null 2>&1; then
    docker_command=(sudo -n docker)
fi
runtime_env="$ROOT_DIR/.artifacts/integration/runtime.env"
compose=("${docker_command[@]}" compose --project-name "$(integration_project_name "$ROOT_DIR")"
    --env-file "$runtime_env" -f "$ROOT_DIR/ops/integration/compose.yml")
playwright_image='mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e'
if [[ "${RUN_VISUAL:-0}" == "1" ]]; then
    # Every worker opens its own browser. Authenticated cases share one WordPress user and take turns to
    # sign in (tests/support/one-login.mjs), because a login rewrites the session-token store of that user.
    # One worker at a time (nightly) fills 1 GB.
    integration_browsers 1 2
    visual_command=(npx playwright test tests/visual "--workers=$browser_jobs")
    if [[ "${UPDATE_VISUAL:-0}" == "1" ]]; then
        visual_command+=(--update-snapshots)
    fi
    # CI splits the suite across machines, each with its own disposable site.
    if [[ -n "${VISUAL_SHARD:-}" ]]; then
        [[ "$VISUAL_SHARD" =~ ^[1-9][0-9]*/[1-9][0-9]*$ ]] || { echo "VISUAL_SHARD must look like 1/2" >&2; exit 2; }
        visual_command+=("--shard=$VISUAL_SHARD")
    fi
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        --env CI \
        --env-file "$runtime_env" \
        -v "$ROOT_DIR:/work" -w /work \
        "$playwright_image" "${visual_command[@]}"
fi

if [[ -z "$stage" && "${RUN_PERFORMANCE:-0}" != 1 ]]; then
    exit 0
fi

raw_directory="$ROOT_DIR/.artifacts/admin-performance/raw"
report_directory="$ROOT_DIR/.artifacts/admin-performance/reports"
rm -rf "$raw_directory" "$report_directory"
mkdir -p "$raw_directory" "$report_directory"
site="$ROOT_DIR/.artifacts/integration/site"
# No outgoing WordPress HTTP requests. Let fixture providers answer first.
cat >"$site/wp-content/mu-plugins/zz-perf-offline.php" <<'PHP'
<?php
add_filter('pre_http_request', static fn($result) => false === $result ? new WP_Error('offline') : $result, PHP_INT_MAX);
PHP
if [[ ! -d "$site/wp-content/plugins/hs-tooltip" ]]; then
    cp -a "$ROOT_DIR/wordpress/plugins/hs-tooltip" "$site/wp-content/plugins/"
fi
# Split jobs start from a fresh stack. The local combined run already has this dataset.
if [[ -n "$stage" ]]; then
    cp "$ROOT_DIR/ops/integration/performance-fixture.php" "$site/.integration/"
    post_id=$("${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/performance-fixture.php)
    [[ "$post_id" =~ ^[1-9][0-9]*$ ]] || { echo "Invalid performance article ID" >&2; exit 1; }
    printf 'WP_TEST_POST_ID=%s\nWP_TEST_DATASET_SIZE=1\n' "$post_id" >>"$runtime_env"
fi
# Confirm the Compose fixture before adding any diagnostic data.
# shellcheck disable=SC2016
"${compose[@]}" run --rm -T cli eval '
    if (wp_get_environment_type() !== "local" || wp_parse_url(home_url(), PHP_URL_HOST) !== "127.0.0.1"
        || get_post_field("post_name", (int) get_option("hs_integration_post_id")) !== "integration-article") {
        throw new RuntimeException("Disposable WordPress fixture required.");
    }'
perf_options=(--env CI --env HS_TIME_BUDGETS --env HS_ADMIN_PERF_SAMPLES --env HS_ADMIN_PERF_EXTRA_SCREENS=1 --env HS_MEDIA_TEST_DISPOSABLE=1
    --env HS_INTEGRATION_EDITOR_MEDIA --env HS_INTEGRATION_EDITOR_BATCH_ONLY
    --env-file "$runtime_env" -v "$ROOT_DIR:/work" -w /work "$playwright_image" node)
perf=("${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 1)" --memory=1g --pids-limit=256 "${perf_options[@]}")
failed=0
if [[ -z "$stage" || "$stage" == admin-perf ]]; then
    "${perf[@]}" ops/performance/collect-admin-performance.mjs || failed=1
    # Additional screens and SQL attribution have no approved budgets.
    for diagnostic in plugins users settings sql-callers; do
        cp "$raw_directory/diagnostic-$diagnostic.json" "$report_directory/" || failed=1
    done
    for screen in dashboard posts-list media-library post-editor; do
        raw_report="$raw_directory/$screen.json"
        report_path="$report_directory/$screen.json"
        "$ROOT_DIR/ops/performance/build-admin-performance-report.py" \
            "$raw_report" "$ROOT_DIR/config/admin-performance-budgets.json" \
            >"$report_path" || { failed=1; continue; }
        "$ROOT_DIR/.agents/skills/wordpress-admin-performance/scripts/evaluate_admin_performance.py" \
            "$report_path" || failed=1
    done
fi

if [[ -z "$stage" || "$stage" == editor-media ]]; then
    if [[ "$stage" == editor-media ]]; then
        "$ROOT_DIR/ops/integration/test.sh" --media-upload
    fi
    "${perf[@]}" ops/performance/diagnose-article-save.mjs || failed=1
    "${perf[@]}" ops/performance/diagnose-media-upload.mjs || failed=1
fi

if [[ -z "$stage" || "$stage" == frontend-perf ]]; then
    # Seed the public routes only after measuring the original admin dataset.
    mkdir -p "$site/.integration/card-library"
    cp "$ROOT_DIR"/tests/fixtures/card-library/*.json "$ROOT_DIR/tests/fixtures/bg-timewarp/timewarped.json" "$site/.integration/card-library/"
    cp "$ROOT_DIR/tests/card-library/sample.php" "$site/.integration/card-library-sample.php"
    cp "$ROOT_DIR/tests/card-library/setup.php" "$site/.integration/card-library-setup.php"
    cp "$ROOT_DIR/tests/card-library/provider.php" "$site/wp-content/mu-plugins/zz-card-library-provider.php"
    "${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/card-library-setup.php >/dev/null
    # The Reader host allowlist excludes loopback. Load the real account shell only
    # in this fixture, with an anonymous API response supplied by Playwright.
    cat >"$site/wp-content/mu-plugins/zz-perf-reader.php" <<'PHP'
<?php
if ('local' !== wp_get_environment_type() || !hs_manacost_reader_is_account_request()) return;
require_once __DIR__ . '/hs-manacost-reader/comments-loader.php';
require_once __DIR__ . '/hs-manacost-reader/account.php';
add_shortcode('hs_manacost_reader_account', 'hs_manacost_reader_account_shell');
add_filter('template_include', 'hs_manacost_reader_template');
add_action('wp_enqueue_scripts', 'hs_manacost_reader_assets');
add_action('wp_head', 'hs_manacost_reader_early_bootstrap', 2);
add_action('template_redirect', 'hs_manacost_reader_cache_policy');
PHP
    # shellcheck disable=SC2016
    "${compose[@]}" run --rm -T cli eval '
        update_option("blog_public", "0");
        update_option("posts_per_page", 2);
        foreach ([
            ["page", "account", "[hs_manacost_reader_account]"],
            ["page", "hearthstone-top-decks", "[hs_decks deck=16]"],
            ["hs_deck", "integration-druid", "Integration deck"],
            ["post", "integration-news", "Integration news"],
        ] as [$type, $slug, $content]) {
            $id = wp_insert_post(["post_type" => $type, "post_name" => $slug, "post_title" => $slug,
                "post_status" => "publish", "post_content" => $content], true);
            if (is_wp_error($id)) throw new RuntimeException("Failed to prepare performance fixtures.");
            if ("hs_deck" === $type) update_post_meta($id, "_hide_from_feed", "0");
        }
        flush_rewrite_rules(false);'
    # Page loads run side by side only where their times are not judged. One at a time keeps its own CPU.
    integration_browsers 1 1
    if ((browser_jobs > 1)); then
        perf=("${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" "${perf_options[@]}")
    fi
    "${perf[@]}" ops/performance/collect-frontend-performance.mjs || failed=1
fi
exit "$failed"
