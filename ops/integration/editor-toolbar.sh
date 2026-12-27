#!/usr/bin/env bash
# Classic Editor arrangement (hs-editor-toolbar) in a disposable WordPress with the production editor plugins.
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
integration_refresh_tool_modules "$site/wp-content/mu-plugins"
mkdir -p .artifacts/editor-toolbar "$site/.integration"
cp tests/editor-toolbar/setup.php "$site/.integration/editor-toolbar-setup.php"
# Fresh copies of the plugins under test, also when reusing a stack.
cp wordpress/mu-plugins/hs-editor-toolbar.php wordpress/mu-plugins/hs-card-changes.php wordpress/mu-plugins/hs-editor-ai.php wordpress/mu-plugins/hs-bg-timewarp.php "$site/wp-content/mu-plugins/"
rm -rf "$site/wp-content/mu-plugins/hs-editor-toolbar" "$site/wp-content/mu-plugins/hs-bg-timewarp"
cp -a wordpress/mu-plugins/hs-editor-toolbar wordpress/mu-plugins/hs-card-changes wordpress/mu-plugins/hs-editor-ai wordpress/mu-plugins/hs-bg-timewarp "$site/wp-content/mu-plugins/"
find "$site/wp-content/mu-plugins" -type d -exec chmod 0755 {} +
find "$site/wp-content/mu-plugins" -type f -exec chmod 0644 {} +
cp tests/editor-toolbar/fixture-plugin.php "$site/wp-content/mu-plugins/zz-editor-toolbar-fixture.php"
chmod 0644 "$site/.integration/editor-toolbar-setup.php" "$site/wp-content/mu-plugins/zz-editor-toolbar-fixture.php"
# The production editor stack that adds TinyMCE buttons (start.sh copies only the base plugins).
plugins=(tinymce-advanced wp-kolodahearthstone-banner separator-placeholder-quick-insert manacost-shortcodes td-composer koloda-vip-locker koloda-content-shortcodes hs-tooltip)
for plugin in "${plugins[@]}"; do
    rm -rf "$site/wp-content/plugins/$plugin"
    cp -a "wordpress/plugins/$plugin" "$site/wp-content/plugins/$plugin"
    find "$site/wp-content/plugins/$plugin" -type d -exec chmod 0755 {} +
    find "$site/wp-content/plugins/$plugin" -type f -exec chmod 0644 {} +
done
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate "${plugins[@]}" --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/editor-toolbar-setup.php > .artifacts/editor-toolbar/fixture.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/support/run-parts.mjs tests/editor-toolbar/{browser,selection,tips}.mjs
integration_join_reports .artifacts/editor-toolbar
post_id=$(python3 -c 'import json; print(json.load(open(".artifacts/editor-toolbar/fixture.json"))["post"])')
"${compose[@]}" run --rm -T cli post get "$post_id" --field=post_content > .artifacts/editor-toolbar/saved-content.txt
format_id=$(python3 -c 'import json; print(json.load(open(".artifacts/editor-toolbar/fixture.json"))["format"])')
"${compose[@]}" run --rm -T cli post get "$format_id" --field=post_content > .artifacts/editor-toolbar/formatted-content.txt
# The card tooltips the author picked over selected words, as the site renders them (HS Smart Tooltip).
tips_id=$(python3 -c 'import json; print(json.load(open(".artifacts/editor-toolbar/fixture.json"))["tips"])')
"${compose[@]}" run --rm -T cli post get "$tips_id" --field=post_content > .artifacts/editor-toolbar/tips-content.txt
"${compose[@]}" run --rm -T cli eval "echo do_shortcode( get_post( $tips_id )->post_content );" > .artifacts/editor-toolbar/tips-rendered.html
# WordPress's own shortcode parser reads the VIP lock: code and teaser are attributes and the text stays inside.
"${compose[@]}" run --rm -T cli eval "\$c = get_post( $format_id )->post_content; preg_match( '/' . get_shortcode_regex( array( 'vip_locker' ) ) . '/s', \$c, \$m ); \$a = shortcode_parse_atts( \$m[3] ?? '' ); echo wp_json_encode( array( 'code' => \$a['code'] ?? '', 'theme' => \$a['theme'] ?? '', 'teaser' => \$a['teaser'] ?? '', 'closed' => str_contains( \$m[5] ?? '', 'Второй' ) && str_contains( \$m[5] ?? '', 'class-mage.webp' ) ), JSON_UNESCAPED_UNICODE );" > .artifacts/editor-toolbar/vip.json
# Browsers submit textarea line breaks as CRLF (HTML form encoding); the markup itself must not change.
python3 - <<'PY'
import json
import re
from pathlib import Path
before = json.loads(Path(".artifacts/editor-toolbar/fixture.json").read_text())["content"]
after = Path(".artifacts/editor-toolbar/saved-content.txt").read_text().replace("\r\n", "\n").removesuffix("\n")
if before != after:
    raise SystemExit(f"Saving the article changed post_content:\n{before!r}\n{after!r}")
formatted = Path(".artifacts/editor-toolbar/formatted-content.txt").read_text()
vip = json.loads(Path(".artifacts/editor-toolbar/vip.json").read_text())
expected_vip = {"code": "new-code", "theme": "dark", "teaser": "Колода \u201dWild\u201d (гайд) /)", "closed": True}
if vip != expected_vip:
    raise SystemExit(f"VIP lock not parsed as one shortcode around the text: {vip!r}")
for name, pattern in {
    "icon before the text": r'<img [^>]*class="hs-inline-image"[^>]*>\s*Первый',
    "site colour": r"color: #00ab00",
    "subscript": r"<sub>абзац</sub>",
    "game icon": r'<img [^>]*class="hs-inline-image hs-game-icon"[^>]*>',
    "large hero portrait": r'<img [^>]*class="alignleft hs-game-icon"[^>]*>',
    "VIP lock around the selection": r'\[vip_locker code="new-code" theme="dark" teaser="[^"]*"\]\s*(<p>)?[\s\S]*Второй[\s\S]*class-mage\.webp[\s\S]*\[/vip_locker\]',
}.items():
    if not re.search(pattern, formatted, re.I):
        raise SystemExit(f"Selection toolbar result not saved ({name}):\n{formatted!r}")
tips = Path(".artifacts/editor-toolbar/tips-content.txt").read_text()
rendered = Path(".artifacts/editor-toolbar/tips-rendered.html").read_text()
for name, pattern, text in (
    ("BG minion", r'\[hs_bg id="BG19_010"\]Сточной крысой\[/hs_bg\]', tips),
    ("hero, the space after it outside", r'\[hs_bg id="[^"]+"\]Вандар\[/hs_bg\] и через', tips),
    ("link untouched", r'<a href="https://example.test/">Лирой Дженкинс</a>', tips),
    # WordPress stores the editor's <br> as a plain line break in post_content.
    ("line break kept", r'Черепашонок\[/hs_bg\](<br ?/?>\s*|[ \t]*\n\s*)и всё', tips),
    ("nothing wrapped after an unclosed [hs_card]", r'Дальше Лирой Дженкинс снова', tips),
    ("trinket", r'\[hs_bg id="[^"]+"\]Дарнасский пирог\[/hs_bg\]', tips),
    ("timewarp", r'\[hs_bg id="BG37_Giant_524"\]Хрономальная гниль\[/hs_bg\]', tips),
    ("dark gift", r'\[hs_bg id="[^"]+" kind="dark_gift"\]Сакральный дар\[/hs_bg\]', tips),
    ("constructed card after a self-closing tag", r'\[hs_card id="CS2_029" /\] и \[hs_card id="[^"]+"\]Лирой\[/hs_card\]', tips),
    ("existing tooltip untouched", r'\[hs_bg id="BG19_010"\]Сточная крыса\[/hs_bg\] в тексте', tips),
    ("tier icon of a minion", r'<img class="hs-bg-tier"[^>]*data-tier="2"[^>]*>Сточной крысой', rendered),
    ("hero frame", r'<img class="hs-bg-mark hs-bg-mark--hero" src="[^"]*bg_icon/mark-hero\.webp"[^>]*>Вандар', rendered),
    ("crown before a trinket", r'<img class="hs-bg-mark hs-bg-mark--trinket" src="[^"]*bg_icon/mark-bg\.webp"[^>]*>Дарнасский пирог', rendered),
    ("chronum price", r'<img class="hs-bg-mark hs-bg-mark--chronum" src="[^"]*hs-bg-timewarp/assets/chronum-2\.webp" alt="2\xa0хронума"[^>]*>Хрономальная гниль', rendered),
    ("bloodstone before a dark gift", r'<img class="hs-bg-mark hs-bg-mark--dark-gift" src="[^"]*bg_icon/mark-dark-gift\.webp"[^>]*>Сакральный дар', rendered),
    ("constructed tooltip", r'class="hs-card-tooltip[^"]*"[^>]*>Лирой</span>', rendered),
    ("no glued words", r'>Вандар</span> и через', rendered),
):
    if not re.search(pattern, text):
        raise SystemExit(f"Card tooltip not saved or rendered ({name}):\n{text!r}")
PY
echo 'Editor toolbar integration: PASS (post_content unchanged after update; selection formatting saved)'
