"""Classic Editor arrangement: grouped media row and a de-duplicated TinyMCE layout."""
from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-editor-toolbar.php"
CSS = ROOT / "wordpress/mu-plugins/hs-editor-toolbar/toolbar.css"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


def group(label: str, buttons: str) -> str:
    return f'<span class="hs-editor-toolbar__group" role="group" aria-label="{label}">{buttons}</span>'


def menu(menu_id: str, label: str, icon: str, buttons: str) -> str:
    return (
        f'<div class="hs-editor-toolbar__menu"><button type="button" class="button hs-editor-toolbar__toggle" '
        f'id="{menu_id}-toggle" aria-expanded="false" aria-controls="{menu_id}">'
        f'<span class="dashicons {icon}" aria-hidden="true"></span>{label}'
        '<span class="dashicons dashicons-arrow-down-alt2 hs-editor-toolbar__caret" aria-hidden="true"></span></button>'
        f'<div class="hs-editor-toolbar__panel" id="{menu_id}" role="group" aria-labelledby="{menu_id}-toggle" hidden>'
        f'{buttons}</div></div>'
    )


DROPPED = {
    # Clipboard buttons browsers block, the second «<>», TinyMCE fullscreen next to dfw.
    "copy", "cut", "paste", "wp_code", "fullscreen",
    # Unused in the 2025–2026 articles or a duplicate of another control.
    "unlink", "td_button_key", "styleselect", "tadv_mark", "image", "wp_more", "wp_page",
    "emoticons", "nonbreaking", "wp_help",
    # Removed at the owner's request (2026-12-06).
    "manacost_rsya", "mtp_banner", "mtp_spoiler", "khs_poll", "hr",
}
# Subscript: the one menu-bar format the articles use (chart captions); game icons replace the emoticons.
ADDED = {"subscript", "hs_game_icons"}
ICONS = ROOT / "wordpress/mu-plugins/hs-editor-toolbar/game-icons"

# Markup the 2025–2026 articles contain → the button that produces it; each must stay on the toolbar.
USED_IN_ARTICLES = {
    "font-family": "fontselect",
    "font-size": "fontsizeselect",
    "<sub>": "subscript",
    "text-align: justify": "alignjustify",
    "padding-left": "indent",
    "background-color": "backcolor",
    "line-through": "strikethrough",
    "<u>": "underline",
    "<table>": "table",
    '<a id="…">': "anchor",
    "<iframe>": "media",
    "[vip_locker]": "svl_vip_btn",
}


def buttons(row: str) -> list[str]:
    return [button for button in row.split(",") if button and button != "|"]


class EditorToolbarTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        completed = subprocess.run(
            [PHP_BINARY, "tests/fixtures/editor-toolbar.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30, check=False,
        )
        assert completed.returncode == 0, completed.stdout + completed.stderr
        cls.result = json.loads(completed.stdout)

    def test_media_row_is_one_button_and_two_menus(self) -> None:
        self.assertEqual(
            group("Медиа", "[Добавить медиафайл]")
            + menu(
                "hs-editor-toolbar-insert", "Вставить", "dashicons-plus-alt2",
                "[Вставить статью][Компонент Manacost][Картинка в строке][Вставить шорткод]"
                "[Создать галерею из API][Вставить загрузку]",
            )
            + menu(
                "hs-editor-toolbar-ai", "ИИ-помощник", "dashicons-lightbulb",
                "[Заполнить карты][Редактура EditorTeam][Пунктуация и опечатки]",
            ),
            self.result["arranged"],
        )

    def test_colour_pickers_start_with_the_site_colours(self) -> None:
        arranged = self.result["production"]
        for picker, first in (("forecolor", ["000000", "Чёрный", "003366", "Тёмно-синий"]), ("backcolor", ["ECDAB3", "Бежевый", "F8E6BE", "Светло-бежевый"])):
            with self.subTest(picker=picker):
                colours = json.loads(arranged[f"{picker}_map"])
                self.assertEqual(first, colours[:4])
                # Eight site colours, then TinyMCE's 39 standard ones unchanged.
                self.assertEqual(94, len(colours))
                self.assertEqual(["000000", "Black", "993300", "Burnt orange"], colours[16:20])
                self.assertEqual(["CC99FF", "Plum"], colours[-2:])
                # 47 colours plus «No color» fill 6 rows of 8: every cell is shown.
                self.assertEqual(6, arranged[f"{picker}_rows"])
        own = self.result["own_colors"]
        self.assertEqual('["000000","Black"]', own["textcolor_map"])
        self.assertNotIn("forecolor_map", own)
        self.assertNotIn("forecolor_map", self.result["other"])

    def test_selection_toolbar_plugin_only_in_the_article_editor(self) -> None:
        selection = self.result["selection"]
        self.assertEqual("table.js", selection["content"]["table"])
        self.assertRegex(selection["content"]["hs_selection_toolbar"], r"/hs-editor-toolbar/selection\.js\?ver=\d+$")
        self.assertRegex(selection["content"]["hs_game_icons"], r"/hs-editor-toolbar/game-icons\.js\?ver=\d+$")
        self.assertRegex(selection["content"]["hs_card_tips"], r"/hs-editor-toolbar/card-tips\.js\?ver=\d+$")
        self.assertEqual([], selection["excerpt"])
        self.assertEqual([], selection["attachment"])
        script = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/selection.js").read_text(encoding="utf-8")
        # WordPress's inline-toolbar helper: same positioning, Esc and Alt+F8 as the image toolbar.
        self.assertIn("editor.wp._createToolbar(buttons)", script)
        for button in ("'forecolor'", "'backcolor'", "hs_icon_before", "'removeformat'", "'hs_tip_card'"):
            self.assertIn(button, script)

    def test_media_row_is_untouched_outside_article_screens_and_other_editors(self) -> None:
        self.assertTrue(self.result["untouched"].startswith("[Добавить медиафайл][Вставить статью]"))
        self.assertEqual(self.result["untouched"], self.result["other_type"])
        self.assertNotIn("hs-editor-toolbar__group", self.result["excerpt"])
        self.assertEqual("[Добавить медиафайл]", self.result["excerpt"][:20])

    def test_production_toolbar_is_grouped_without_duplicates(self) -> None:
        arranged = self.result["production"]
        self.assertEqual(
            "formatselect,|,bold,italic,underline,strikethrough,|,bullist,numlist,blockquote,|,"
            "alignleft,aligncenter,alignright,alignjustify,|,link,|,"
            "svl_vip_btn,spqi_picker,hs_manacost_inline_deck,|,"
            "undo,redo,|,wp_adv,dfw",
            arranged["toolbar1"],
        )
        self.assertEqual(
            "fontselect,fontsizeselect,|,forecolor,backcolor,subscript,removeformat,|,"
            "outdent,indent,|,media,table,|,anchor,charmap,hs_game_icons,|,pastetext,searchreplace,code",
            arranged["toolbar2"],
        )
        self.assertEqual(("", ""), (arranged["toolbar3"], arranged["toolbar4"]))

    def test_menu_bar_is_off_in_the_article_editor_only(self) -> None:
        # Every menu item the articles need is a toolbar button; the menu's own «Вставить»
        # competed with the «Вставить ▾» menu above the editor.
        self.assertIs(False, self.result["production"]["menubar"])
        self.assertIs(False, self.result["core"]["menubar"])
        self.assertIs(True, self.result["other"]["menubar"])
        self.assertNotIn("menubar", self.result["empty"])

    def test_game_icons_catalogue_matches_the_files(self) -> None:
        groups = self.result["game_icons"]
        self.assertEqual(["Оформление", "Классы", "Герои", "Силы героев", "Характеристики", "Редкость", "Поля сражений: таверна", "Поля сражений: типы", "Игровой интерфейс", "Эмоции БГ"], [group["title"] for group in groups])
        icons = [icon for group in groups for icon in group["icons"]]
        files = sorted(path.stem for path in ICONS.glob("*.webp"))
        # Every file is offered once; articles keep these URLs, so nothing may disappear.
        self.assertEqual(files, sorted(icon["id"] for icon in icons))
        # 67 site icons, 20 game-interface icons (hearthstone.wiki.gg) and 245 emotes (hsbg.cards).
        self.assertEqual(332, len(icons))
        self.assertEqual(20, len(groups[8]["icons"]))
        self.assertEqual(245, len(groups[9]["icons"]))
        self.assertEqual("Эмоция БГ: Happy Tauren", groups[9]["icons"][0]["label"])
        self.assertEqual(len(icons), len({icon["label"] for icon in icons}), "every icon has its own name")
        for icon in icons:
            with self.subTest(icon=icon["id"]):
                self.assertTrue(icon["label"].strip())
                self.assertEqual(f"https://example.test/wp-content/mu-plugins/hs-editor-toolbar/game-icons/{icon['id']}.webp", icon["src"])
                self.assertTrue(0 < icon["width"] <= 64 and 0 < icon["height"] <= 64)
        self.assertEqual(["Мана", "Атака", "Здоровье", "Броня"], [icon["label"] for icon in groups[4]["icons"]])
        # The owner's example: bronze screws for plaques and lists, as on the VIP article plaques.
        self.assertEqual("Винтик", groups[0]["icons"][0]["label"])
        # The editor gets the same catalogue, and inline images keep the height of the text there too.
        arranged = self.result["production"]
        self.assertEqual(groups, json.loads(arranged["hs_game_icons"]))
        self.assertIn("img.hs-inline-image{display:inline-block;height:1em;", arranged["content_style"])
        # A style of another plugin stays, and ours follows it.
        self.assertEqual("body{margin:0} " + arranged["content_style"], self.result["styled"]["content_style"])
        self.assertNotIn("hs_game_icons", self.result["other"])
        script = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/game-icons.js").read_text(encoding="utf-8")
        # «В строку» keeps the text height; «Крупно слева» floats the icon at its own size, as the VIP articles do.
        self.assertIn("'class': (large ? 'alignleft' : 'hs-inline-image') + ' hs-game-icon'", script)
        self.assertIn("editor.getParam('hs_game_icons')", script)
        # The rendered site styles these images only when the article carries the class.
        render = (ROOT / "wordpress/mu-plugins/hs-article-cards/render.php").read_text(encoding="utf-8")
        self.assertIn("str_contains( $post->post_content, 'hs-inline-image' )", render)

    def test_card_tooltips_over_the_selection(self) -> None:
        selection = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/selection.js").read_text(encoding="utf-8")
        tips = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/card-tips.js").read_text(encoding="utf-8")
        source = PLUGIN.read_text(encoding="utf-8")
        # Owner: no bold, italic, strikethrough or link over the selection; card tooltips instead.
        self.assertIn("var buttons = ['forecolor', 'backcolor', '|'];", selection)
        for dropped in ("'bold'", "'italic'", "'strikethrough'", "'link'"):
            self.assertNotIn(dropped, selection)
        self.assertIn("(narrow ? ['hs_tip_menu'] : ['hs_tip_card', 'hs_tip_bg', 'hs_tip_hero', 'hs_tip_timewarp', 'hs_tip_extra'])", selection)
        self.assertIn("window.matchMedia('(max-width: 600px)')", selection)
        self.assertIn("open(offered[0], true);", tips)
        # Switching the kind cancels a search still running for the previous one; a refused search inserts nothing.
        show = tips[tips.index("function show(state, kind) {"):]
        self.assertLess(show.index("state.sequence++;"), show.index("var problem = refusal("))
        self.assertIn("if (!state || state.input.disabled || !item", tips)
        # An escaped [[hs_card …]] pairs with a later closing tag in WordPress: no lookbehind exemption.
        self.assertIn("var pattern = new RegExp('\\\\[' + tag + '(?![\\\\w-])", tips)
        self.assertNotIn("(?<!", tips)
        # A self-closing tag after an unclosed opener does not close it.
        self.assertIn("if (match[0].charAt(1) === '/') open = false;\n\t\t\t\telse if (!match[1]) open = true;", tips)
        # The picked card wraps the author's own words; only a safe card id goes into the shortcode.
        self.assertIn("var CARD_ID = /^[A-Za-z0-9_]{1,64}$/;", tips)
        self.assertIn("(sub && sub.attr ? ' kind=\"' + sub.key + '\"' : '')", tips)
        # Never inside another tooltip, a shortcode tag or across paragraphs; nothing the label would lose.
        self.assertIn("if (!start || start !== end) return 'Выделите слова внутри одного абзаца.';", tips)
        self.assertIn("var LABEL_TAGS = ['STRONG', 'B', 'EM', 'I', 'U', 'S', 'MARK', 'SMALL', 'SUB', 'SUP', 'SPAN', 'BR'];", tips)
        self.assertIn("if (head.lastIndexOf('[') > head.lastIndexOf(']')) return", tips)
        self.assertIn("var TOOLTIP = /\\[(hs_card|hs_bg)\\b(?:[^\\]\\/]|\\/(?!\\]))*\\][\\s\\S]*?\\[\\/\\1\\]/g;", tips)
        # Edge spaces stay outside the shortcode: the site trims the label.
        self.assertIn("editor.selection.setContent(parts[1] + '[' + config.tag + attrs + ']' + parts[2] + '[/' + config.tag + ']' + parts[3]);", tips)
        # card-tips.js loads before the selection toolbar asks for its buttons; settings only on article screens.
        self.assertLess(source.index("'hs_card_tips'         => 'card-tips.js'"), source.index("'hs_selection_toolbar' => 'selection.js'"))
        self.assertIn("$init['hs_card_tips']  = (string) wp_json_encode( self::card_tips() );", source)
        css = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/card-tips.css").read_text(encoding="utf-8")
        for selector in re.findall(r"^([^\s/*@}][^{]*)\{", css, flags=re.M):
            for part in selector.split(","):
                self.assertRegex(part.strip(), r"^(\.hs-card-tip|\.mce-inline-toolbar-grp\.hs-selection-toolbar)", part)

    def test_vip_dialog_previews_edits_and_keeps_the_shortcode_safe(self) -> None:
        plugin = ROOT / "wordpress/plugins/koloda-vip-locker"
        script = (plugin / "svl-tinymce.js").read_text(encoding="utf-8")
        pro = (plugin / "svl-pro.php").read_text(encoding="utf-8")
        # Preview: the plugin's own endpoint, nonce and themes, printed on the post screens only.
        self.assertIn("window.svlEditorPreview = { ajax: ajax, nonce: nonce, themes:", pro)
        self.assertIn("add_action('admin_footer-post.php', 'svl_pro_preview_button_js');", pro)
        self.assertIn("form.append('action', 'svl_preview_locker');", script)
        # The rendered page is static and its frame may not run scripts; same origin only lets the dialog
        # measure it to fit the whole lock into the pane.
        self.assertIn("element('iframe', { sandbox: 'allow-same-origin', title: 'Предпросмотр VIP-замка'", script)
        self.assertNotIn("allow-scripts", script)
        # A native dialog (focus trap, Esc, phone layout) instead of a TinyMCE window.
        self.assertIn("element('dialog', { id: 'svl-vip-dialog'", script)
        self.assertIn("ui.dialog.showModal();", script)
        # Attribute values: themes from the plugin's list only, code and teaser cleaned.
        self.assertIn("return Object.prototype.hasOwnProperty.call(themes, value) ? value : '';", script)
        self.assertIn("var CODE_OK = /^[\\p{L}\\p{N}_-]+$/u;", script)
        # A selection touching another lock is refused; edits rewrite only the changed fields.
        self.assertIn("ui.submit.disabled = bad || session.refused;", script)
        self.assertIn("if (current.lock && value === initial) return;", script)
        self.assertIn("current.lock.node.textContent = tag;", script)

    def test_every_feature_the_articles_use_stays_on_the_toolbar(self) -> None:
        arranged = self.result["production"]
        names = {button for key in ("toolbar1", "toolbar2") for button in buttons(arranged[key])}
        for markup, button in USED_IN_ARTICLES.items():
            with self.subTest(markup=markup):
                self.assertIn(button, names)

    def test_every_registered_button_except_dropped_appears_exactly_once(self) -> None:
        for name in ("production", "core"):
            with self.subTest(name=name):
                source = {"production": {
                    "toolbar1": "bold,italic,underline,blockquote,bullist,numlist,alignleft,aligncenter,alignright,link,unlink,fullscreen,undo,redo,wp_adv,hr,wp_page,manacost_rsya,spqi_picker,mtp_banner,mtp_spoiler,svl_vip_btn,khs_poll,td_button_key,dfw",
                    "toolbar2": "formatselect,alignjustify,strikethrough,outdent,indent,pastetext,removeformat,charmap,wp_more,emoticons,forecolor,wp_help,backcolor,image,code,wp_code,mtp_banner,hs_manacost_inline_deck",
                    "toolbar3": "fontselect,fontsizeselect,copy,paste,cut,styleselect,media,nonbreaking,table,anchor,searchreplace,tadv_mark",
                }, "core": {
                    "toolbar1": "formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,wp_more,spellchecker,fullscreen,wp_adv",
                    "toolbar2": "strikethrough,hr,forecolor,pastetext,removeformat,charmap,outdent,indent,undo,redo,wp_help,future_plugin_button",
                }}[name]
                registered = {button for row in source.values() for button in buttons(row)}
                arranged = [button for key in ("toolbar1", "toolbar2", "toolbar3", "toolbar4") for button in buttons(self.result[name][key])]
                self.assertEqual(len(arranged), len(set(arranged)), arranged)
                has_dfw = "dfw" in registered
                expected = {button for button in registered if button not in DROPPED or (button == "fullscreen" and not has_dfw)}
                self.assertEqual(expected | ADDED, set(arranged))

    def test_unknown_buttons_and_fullscreen_without_dfw_are_kept(self) -> None:
        core = self.result["core"]
        self.assertTrue(core["toolbar2"].endswith(",|,spellchecker,future_plugin_button"), core["toolbar2"])
        self.assertTrue(core["toolbar1"].endswith(",|,fullscreen,wp_adv"), core["toolbar1"])
        self.assertNotRegex(core["toolbar1"] + core["toolbar2"], r"(^|,)\|,\||\|$|^\|")

    def test_other_editors_and_empty_toolbars_are_not_changed(self) -> None:
        self.assertIn("copy,paste,cut", self.result["other"]["toolbar3"])
        self.assertEqual("", self.result["empty"]["toolbar1"])
        self.assertEqual("", self.result["empty"]["toolbar2"])

    def test_assets_are_scoped_to_the_article_editor(self) -> None:
        source = PLUGIN.read_text(encoding="utf-8")
        self.assertIn("array( 'post.php', 'post-new.php' )", source)
        self.assertIn("'hs-editor-toolbar/toolbar.js', __FILE__ ), array( 'jquery' ), (string) filemtime( $dir . 'toolbar.js' ), true", source)
        self.assertIn("'post' === $screen->base", source)
        self.assertIn("self::EDITOR_ID !== $editor_id", source)
        css = CSS.read_text(encoding="utf-8")
        # Every rule targets the main editor only, never global admin buttons.
        for selector in re.findall(r"^([^\s/*@}][^{]*)\{", css, flags=re.M):
            for part in selector.split(","):
                # State classes on the wrapper (`#wp-content-wrap.final-active`) stay inside the scope.
                self.assertRegex(part.strip(), r"^(#wp-content-media-buttons|#wp-content-wrap)(\.[\w-]+)*(\s|$)", part)
        # Touch sizes stay WordPress-native: no fixed heights or paddings on the buttons.
        self.assertNotRegex(css, r"\.button\s*\{[^}]*(min-height|height|padding)\s*:")

    def test_final_tab_switches_smoothly_and_respects_reduced_motion(self) -> None:
        script = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/final.js").read_text(encoding="utf-8")
        css = CSS.read_text(encoding="utf-8")
        # An unchanged article reuses the page already built; a changed one is rebuilt behind it.
        self.assertIn("if (force === true || (key !== built && !(waiting && key === pending))) build(key);", script)
        self.assertIn("['title', 'content', 'excerpt']", script)
        # Back in the editor the page returns to where the author was.
        self.assertIn("window.requestAnimationFrame(() => window.scrollTo(0, y));", script)
        # Motion only when the system allows it, and opacity only: a transform on the editor container
        # would become the containing block of TinyMCE's pinned toolbars.
        self.assertIn("matchMedia('(prefers-reduced-motion: no-preference)')", script)
        motion = css[css.index("@media (prefers-reduced-motion: no-preference)"):css.index("@keyframes hs-editor-enter")]
        self.assertIn("animation: hs-editor-enter", motion)
        enter = css[css.index("@keyframes hs-editor-enter"):css.index("@keyframes hs-editor-progress")]
        self.assertNotIn("transform", enter)
        self.assertNotRegex(css.split("@media (prefers-reduced-motion: no-preference)")[0], r"animation\s*:")

    def test_removed_buttons_live_in_side_panels(self) -> None:
        cards = (ROOT / "wordpress/mu-plugins/hs-card-changes/admin.php").read_text(encoding="utf-8")
        self.assertNotIn("'media_buttons'", cards)
        self.assertRegex(cards, r"add_meta_box\( 'hs-card-changes', [^;]*'side' \)")
        self.assertNotIn("use_block_editor_for_post( $post ) ) {\n\t\t\tadd_meta_box", cards)

    def test_card_tips_numeric_id_thumbnails_route_koloda_and_uploads(self) -> None:
        script = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/card-tips.js").read_text(encoding="utf-8")
        self.assertIn("https:\\/\\/api\\.kolodahearthstone\\.com\\/", script)
        self.assertIn("wp-content\\/uploads\\/", script)
        self.assertIn("/?hs_tooltip_img=", script)


if __name__ == "__main__":
    unittest.main()
