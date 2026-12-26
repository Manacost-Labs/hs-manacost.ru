#!/usr/bin/env bash
# Card library (/library/) on a disposable integration WordPress with the Newspaper theme: real import job through
# the shared provider client, routes, filters, SEO head, widths and the dark theme in a browser.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
mode=${1:---all}
case "$mode" in
    --all|--reuse|--functional|--perf) ;;
    *) echo 'Expected --all, --reuse, --functional or --perf' >&2; exit 2 ;;
esac
# CI gives each half of the suite a stand of its own. The first one saves every page that the audit at the end
# reads. The second one has only browser parts.
shard=${LIBRARY_SHARD:-}
parts=(tests/card-library/{browser,slow-answers,widths,in-place,card-page,battlegrounds,devices,controls}.mjs)
case "$mode $shard" in
    "$mode ") ;;
    '--functional 1/2') parts=(tests/card-library/{browser,in-place,card-page,battlegrounds}.mjs) ;;
    '--functional 2/2') parts=(tests/card-library/{widths,slow-answers,devices,controls}.mjs) ;;
    *) echo 'LIBRARY_SHARD must be 1/2 or 2/2 and needs --functional' >&2; exit 2 ;;
esac
# The page checks of the measured swap belong to every run. Functional runs do one round of them beside the other
# parts and leave the time to the nightly budgets.
if [[ "$mode" == --functional && "$shard" != 2/2 ]]; then parts+=(tests/card-library/perf.mjs); fi
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
if [[ "${1:-}" != --reuse ]]; then
    if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$PROJECT_NAME" --format '{{.ID}}') ]]; then
        echo 'This worktree already has an active integration stack; use --reuse only for an owned fixture.' >&2
        exit 2
    fi
    trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
mu="$site/wp-content/mu-plugins"
rm -rf .artifacts/card-library "$site/.integration/card-library"
mkdir -p .artifacts/card-library/screenshots .artifacts/card-library/html "$site/.integration/card-library"
cp tests/fixtures/card-library/*.json tests/fixtures/bg-timewarp/timewarped.json "$site/.integration/card-library/"
cp tests/card-library/sample.php "$site/.integration/card-library-sample.php"
cp tests/card-library/setup.php "$site/.integration/card-library-setup.php"
cp tests/card-library/verify.php "$site/.integration/card-library-verify.php"
# Fresh copies of the module, the shared client and the menu, also when reusing a stack.
integration_refresh_tool_modules "$mu"
cp wordpress/mu-plugins/hs-card-library.php wordpress/mu-plugins/manacost-koloda-api.php "$mu/"
rm -rf "$mu/hs-card-library"
cp -a wordpress/mu-plugins/hs-card-library "$mu/"
cp wordpress/mu-plugins/hs-archetypes.php "$mu/"
rm -rf "$mu/hs-archetypes"
cp -a wordpress/mu-plugins/hs-archetypes "$mu/"
cp wordpress/mu-plugins/hs-card-tile.php "$mu/"
rm -rf "$mu/hs-card-tile"
cp -a wordpress/mu-plugins/hs-card-tile "$mu/"
cp wordpress/mu-plugins/hs-manacost-site-header/tree.php "$mu/hs-manacost-site-header/tree.php"
cp wordpress/mu-plugins/hs-soft-nav/soft-nav.js "$mu/hs-soft-nav/"
cp -a wordpress/plugins/hs-tooltip "$site/wp-content/plugins/"
cp tests/card-library/provider.php "$mu/zz-card-library-provider.php"
# IndexPilot's schema graph: the library extends it through indexpilot_schema_graph.
cp tests/card-library/schema-plugin.php "$mu/zz-card-library-schema-fixture.php"
# IndexPilot's head timing: output hooked on template_redirect (default priority) must reach the library pages.
cp tests/bg-games/head-plugin.php "$mu/zz-card-library-head-fixture.php"
owned=("$mu/hs-archetypes" "$mu/hs-archetypes.php" "$mu/hs-card-library" "$mu/hs-card-library.php" "$mu/hs-card-tile" "$mu/hs-card-tile.php" "$mu/manacost-koloda-api.php" "$mu/hs-manacost-site-header/tree.php" "$mu/zz-card-library-provider.php" "$mu/zz-card-library-head-fixture.php" "$mu/zz-card-library-schema-fixture.php" "$site/.integration/card-library" "$site/.integration"/card-library-*.php)
find "${owned[@]}" -type d -exec chmod 0755 {} +
find "${owned[@]}" -type f -exec chmod 0644 {} +
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/card-library-setup.php > .artifacts/card-library/fixture.json
if [[ "$mode" != --perf ]]; then
    # The parts share only the read-only pages of this stand. The longest ones start first.
    # One part at a time (nightly) fills 1 GB.
    integration_browsers 1 2
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS=report -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/support/run-parts.mjs "${parts[@]}" tests/card-library/frame-metrics.test.mjs
    integration_join_reports .artifacts/card-library
fi
if [[ "$mode" != --functional ]]; then
    # The frame budget of a swap runs in a container of its own with two CPUs: under a one-CPU quota the browser's own
    # threads stall the page's main thread at random (tests/card-library/perf.mjs); CPU throttling models the slow phone.
    # Keep disposable Chromium profiles off the runner overlay filesystem, as in matchups.
    # Reports still use the bind mount and the browser keeps the same CPU and memory limits.
    "${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 2)" --tmpfs /tmp:rw,exec,nosuid,size=256m --memory=1g --pids-limit=256 \
        -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/card-library/perf.mjs
fi
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/card-library-verify.php
if [[ "$mode" == --perf || "$shard" == 2/2 ]]; then
    exit 0
fi
# Clean-port and SEO gate on the saved pages. The test origin stands in for https://hs-manacost.ru, which is what
# home_url() returns in production; the audit then checks canonical, robots, schema and source traces as on .ru.
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
for name in library library-wild card battlegrounds battlegrounds-minions battlegrounds-card battlegrounds-timewarped battlegrounds-timewarped-card; do
    url=$(python3 -c 'import json, sys; print(json.load(open(".artifacts/card-library/report.json"))["html"][sys.argv[1]]["url"])' "$name")
    echo "audit $name"
    sed "s#http://127.0.0.1:$port#https://hs-manacost.ru#g" ".artifacts/card-library/html/$name.html" \
        | python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file /dev/stdin \
        --host primary --expect-canonical "${url/http:\/\/127.0.0.1:$port/https://hs-manacost.ru}"
done
