#!/usr/bin/env bash
# Separator & Placeholder Quick Insert in a disposable WordPress: custom sections, the Classic picker,
# the admin-only lightbox button, and visitor HTML that stays byte-identical.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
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
out=.artifacts/spqi
rm -rf "$out"
mkdir -p "$out/screenshots" "$site/.integration"
playwright_image='mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e'
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)

install_lightbox() { # <directory holding hs-manacost-lightbox.php and hs-manacost-lightbox/>
    cp "$1/hs-manacost-lightbox.php" "$site/wp-content/mu-plugins/hs-manacost-lightbox.php"
    rm -rf "$site/wp-content/mu-plugins/hs-manacost-lightbox"
    cp -a "$1/hs-manacost-lightbox" "$site/wp-content/mu-plugins/hs-manacost-lightbox"
    find "$site/wp-content/mu-plugins/hs-manacost-lightbox" -type d -exec chmod 0755 {} +
    find "$site/wp-content/mu-plugins/hs-manacost-lightbox" "$site/wp-content/mu-plugins/hs-manacost-lightbox.php" -type f -exec chmod 0644 {} +
}
anonymous_html() { # <file>
    curl --fail --silent --show-error --cookie '' "$(python3 -c 'import json; print(json.load(open(".artifacts/spqi/fixture.json"))["url"])')" > "$1"
}
run_browser() {
    "${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
        --env WP_SPQI_EDITOR_PASSWORD -v "$ROOT_DIR:/work" -w /work "$playwright_image" node tests/spqi/browser.mjs "$@"
}

install_lightbox wordpress/mu-plugins
rm -rf "$site/wp-content/plugins/separator-placeholder-quick-insert"
cp -a wordpress/plugins/separator-placeholder-quick-insert "$site/wp-content/plugins/separator-placeholder-quick-insert"
cp tests/spqi/setup.php "$site/.integration/spqi-setup.php"
find "$site/wp-content/plugins/separator-placeholder-quick-insert" "$site/.integration" -type d -exec chmod 0755 {} +
find "$site/wp-content/plugins/separator-placeholder-quick-insert" "$site/.integration" -type f -exec chmod 0644 {} +

WP_SPQI_EDITOR_PASSWORD=$(openssl rand -hex 24)
export WP_SPQI_EDITOR_PASSWORD
"${compose[@]}" run --rm -T --env WP_SPQI_EDITOR_PASSWORD cli eval-file /var/www/html/.integration/spqi-setup.php > "$out/fixture.json"

# Visitor HTML with the plugin inactive, then active: the admin feature must add nothing.
"${compose[@]}" run --rm cli plugin deactivate separator-placeholder-quick-insert --quiet 2>/dev/null || true
anonymous_html "$out/visitor-without-spqi.html"
"${compose[@]}" run --rm cli plugin activate separator-placeholder-quick-insert --quiet
anonymous_html "$out/visitor-with-spqi.html"

# Visitor HTML and lightbox screenshots with the viewer of the base revision (before this change).
base_ref=${SPQI_BASE_REF:-origin/main}
if git rev-parse --verify --quiet "$base_ref^{commit}" >/dev/null \
    && git cat-file -e "$base_ref:wordpress/mu-plugins/hs-manacost-lightbox/lightbox.js" 2>/dev/null; then
    before="$out/base-lightbox"
    mkdir -p "$before/hs-manacost-lightbox"
    git show "$base_ref:wordpress/mu-plugins/hs-manacost-lightbox.php" > "$before/hs-manacost-lightbox.php"
    for asset in lightbox.css lightbox.js; do
        git show "$base_ref:wordpress/mu-plugins/hs-manacost-lightbox/$asset" > "$before/hs-manacost-lightbox/$asset"
    done
    install_lightbox "$before"
    anonymous_html "$out/visitor-base.html"
    run_browser before
    install_lightbox wordpress/mu-plugins
else
    echo "Base revision $base_ref is unavailable; skipping the before/after visitor comparison." >&2
fi

python3 - "$port" <<'PY'
import re
import sys
from pathlib import Path

out = Path(".artifacts/spqi")
without = (out / "visitor-without-spqi.html").read_bytes()
with_plugin = (out / "visitor-with-spqi.html").read_bytes()
if without != with_plugin:
    a, b = without.decode().splitlines(), with_plugin.decode().splitlines()
    first = next((i for i, (x, y) in enumerate(zip(a, b)) if x != y), min(len(a), len(b)))
    raise SystemExit(f"Visitor HTML changes when the plugin is active (line {first + 1}):\n{a[first:first + 2]}\n{b[first:first + 2]}")
html = with_plugin.decode()
for marker in ("spqi", "separator-placeholder-quick-insert", "lightbox-tools", "rest-nonce", "wp_rest", "x-wp-nonce"):
    if marker in html.lower():
        raise SystemExit(f"Visitor HTML contains admin code: {marker}")
if "hs-manacost-lightbox/lightbox.js" not in html:
    raise SystemExit("The article does not load the lightbox; the comparison proves nothing")
base = out / "visitor-base.html"
if base.exists():
    normalize = lambda text: re.sub(r"(hs-manacost-lightbox/lightbox\.(?:css|js)\?ver=)[0-9a-f]{12}", r"\1HASH", text)
    before = base.read_text()
    if normalize(before) != normalize(html):
        a, b = normalize(before).splitlines(), normalize(html).splitlines()
        first = next((i for i, (x, y) in enumerate(zip(a, b)) if x != y), min(len(a), len(b)))
        raise SystemExit(f"Visitor HTML differs from the base revision beyond the lightbox asset versions (line {first + 1}):\n{a[first:first + 2]}\n{b[first:first + 2]}")
    lightbox = lambda text: re.findall(r"<(?:script|link)\b[^>]*lightbox[^>]*>|<script\b[^>]*>[^<]*hsManacostLightboxConfig[^<]*</script>", text)
    if [normalize(x) for x in lightbox(before)] != [normalize(x) for x in lightbox(html)] or not lightbox(html):
        raise SystemExit("Lightbox markup or scripts differ for visitors")
    print("Visitor HTML: byte-identical to the base revision except the two lightbox asset versions")
print("Visitor HTML: byte-identical with the plugin inactive and active; no admin code")
PY

run_browser

# PHP, not the shell, expands these variables.
# shellcheck disable=SC2016
"${compose[@]}" run --rm -T cli eval '
$sections = get_option( "spqi_sections" );
global $wpdb;
echo wp_json_encode( array(
    "placeholders" => get_option( "spqi_placeholders" ),
    "sections"     => $sections,
    "autoload"     => $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = \"spqi_sections\"" ),
    "attachments"  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = \"attachment\"" ),
) );' > "$out/stored.json"
python3 - <<'PY'
import json
from pathlib import Path

fixture = json.loads(Path(".artifacts/spqi/fixture.json").read_text())
stored = json.loads(Path(".artifacts/spqi/stored.json").read_text())
if stored["placeholders"] != [fixture["placeholder"], fixture["separator"]]:
    raise SystemExit(f"Lightbox add did not append once to placeholders: {stored['placeholders']}")
sections = stored["sections"]
if [s["key"] for s in sections] != ["sbanners001"] or sections[0]["ids"] != [fixture["extra"], fixture["art"], fixture["placeholder"]]:
    raise SystemExit(f"Custom sections not stored as edited: {sections}")
if stored["autoload"] not in ("off", "no"):
    raise SystemExit(f"spqi_sections is autoloaded: {stored['autoload']}")
if stored["attachments"] != fixture["attachments"]:
    raise SystemExit(f"Deleting a section touched the media library: {stored['attachments']} attachments")
print("Stored state: placeholders appended once, custom section order saved, not autoloaded, media intact")
PY
echo 'SPQI integration: PASS'
