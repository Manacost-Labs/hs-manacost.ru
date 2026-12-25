#!/usr/bin/env bash
# «Шорткоды → Все шорткоды» (manacost-shortcodes gallery) in a disposable WordPress with the
# production shortcode plugins: every registered tag listed, every live preview rendered, no
# unpublished or hidden data in examples, unreviewed shortcodes never run, filters, copy,
# permissions of a writer and a subscriber, the preview endpoint closed to guests and caches,
# and no option, postmeta row or post written while all of it ran.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
# CI gives each half of the suite a stand of its own.
case "${GALLERY_SHARD:-}" in
    '') parts=(tests/shortcodes-gallery/{browser,previews}.mjs) ;;
    1/2) parts=(tests/shortcodes-gallery/browser.mjs) ;;
    2/2) parts=(tests/shortcodes-gallery/previews.mjs) ;;
    *) echo 'GALLERY_SHARD must be 1/2 or 2/2' >&2; exit 2 ;;
esac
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
out="$ROOT_DIR/.artifacts/shortcodes-gallery"
mkdir -p "$out" "$site/.integration"
cp tests/shortcodes-gallery/setup.php "$site/.integration/shortcodes-gallery-setup.php"
cp tests/shortcodes-gallery/snapshot.php "$site/.integration/shortcodes-gallery-snapshot.php"
cp tests/shortcodes-gallery/fixture-plugin.php "$site/wp-content/mu-plugins/zz-shortcodes-gallery-fixture.php"
chmod 0644 "$site/.integration/shortcodes-gallery-setup.php" "$site/.integration/shortcodes-gallery-snapshot.php" "$site/wp-content/mu-plugins/zz-shortcodes-gallery-fixture.php"
# Production plugins that register shortcodes (start.sh copies only the base set). A plugin
# that is no longer in the repository is skipped: the gallery lists whatever is registered.
candidates=(manacost-shortcodes td-composer td-standard-pack koloda-vip-locker koloda-content-shortcodes wp-kolodahearthstone-banner wp-kolodahearthstone-spoilers hs-tooltip manacost-arena-feed hs-parses-graphs-wp wp-manacost-decks_old hs-manacost-inline-deck ad-inserter)
plugins=()
for plugin in "${candidates[@]}"; do
    [[ -d "wordpress/plugins/$plugin" ]] || continue
    plugins+=("$plugin")
    rm -rf "$site/wp-content/plugins/$plugin"
    cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/$plugin"
    find "$site/wp-content/plugins/$plugin" -type d -exec chmod 0755 {} +
    find "$site/wp-content/plugins/$plugin" -type f -exec chmod 0644 {} +
done
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate "${plugins[@]}" --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/shortcodes-gallery-setup.php > "$out/fixture.json"
integration_browsers 2 2
playwright() {
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        -e GALLERY_SHARD -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node "$@"
}
# Plugins set themselves up on their first web requests; that happens before the snapshot.
playwright tests/shortcodes-gallery/warmup.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/shortcodes-gallery-snapshot.php > "$out/before.json"
playwright tests/support/run-parts.mjs "${parts[@]}"
integration_join_reports "$out"
# The gallery reads only. Two proofs: no preview request wrote to any table (the fixture
# mu-plugin logs every write statement of a preview request), and between the snapshots no
# option outside the wp-admin bookkeeping below changed and no postmeta row or post appeared.
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/shortcodes-gallery-snapshot.php > "$out/after.json"
"${compose[@]}" logs --no-color wordpress > "$out/wordpress.log" 2>&1
python3 - "$out/before.json" "$out/after.json" "$out/wordpress.log" "$out/report.json" <<'PY'
import json
import re
import sys

before, after = (json.load(open(path, encoding="utf-8")) for path in sys.argv[1:3])
log = open(sys.argv[3], encoding="utf-8", errors="replace").read()
report = json.load(open(sys.argv[4], encoding="utf-8"))

writes = re.findall(r"MCS-PREVIEW-WRITE (.+)", log)
if writes:
    raise SystemExit("A preview wrote to the database:\n" + "\n".join(writes[:20]))
seen = len(re.findall(r"MCS-PREVIEW-SEEN ", log))
if seen < len(report["previews"]):
    raise SystemExit(f"The preview write log saw {seen} preview requests, fewer than the {len(report['previews'])} rendered")

# Written by other plugins on every wp-admin page the suite opens, never by a preview (the write
# log above covers these options for preview requests too).
admin_bookkeeping = {
    "td_011": "tagDiv saves its timestamps and update checks when a wp-admin request ends",
    "manacost_cache_purge_last_results": "the cache purge that a td_011 change starts",
    "cron": "the deferred purge event that a td_011 change schedules",
    "su_option_unsafe_features": "Shortcodes Ultimate turns unsafe features off once a user who cannot insert shortcodes opens wp-admin (already off on production)",
    "su_option_unsafe_features_auto_off": "the flag of that one-time switch",
}
for name in ("svl_code_posts", "mcs_unreviewed_probe_ran"):
    if before["options"].get(name) != after["options"].get(name):
        raise SystemExit(f"The option {name} was written")
changed = sorted(
    name
    for name in set(before["options"]) | set(after["options"])
    if before["options"].get(name) != after["options"].get(name) and name not in admin_bookkeeping
)
if changed:
    raise SystemExit(f"Options changed while the gallery ran: {', '.join(changed)}")
if after["postmeta"] != before["postmeta"]:
    raise SystemExit(f"Postmeta rows changed: {before['postmeta']} -> {after['postmeta']}")
if after["newest_post"] != before["newest_post"]:
    raise SystemExit(f"A post was created: newest ID {before['newest_post']} -> {after['newest_post']}")
print(
    f"Database: {seen} preview requests wrote nothing; {len(after['options'])} options, "
    f"{after['postmeta']} postmeta rows and newest post {after['newest_post']} unchanged"
)
PY
echo 'Shortcode gallery integration: PASS'
