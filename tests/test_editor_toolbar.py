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
}
# The only control of the removed menu bar the articles use (chart captions).
ADDED = {"subscript"}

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
    "<hr>": "hr",
    "[vip_locker]": "svl_vip_btn",
    "[khs_poll]": "khs_poll",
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
        self.assertEqual([], selection["excerpt"])
        self.assertEqual([], selection["attachment"])
        script = (ROOT / "wordpress/mu-plugins/hs-editor-toolbar/selection.js").read_text(encoding="utf-8")
        # WordPress's inline-toolbar helper: same positioning, Esc and Alt+F8 as the image toolbar.
        self.assertIn("editor.wp._createToolbar(buttons)", script)
        for button in ("'bold'", "'italic'", "'forecolor'", "'backcolor'", "'link'", "hs_icon_before", "'removeformat'"):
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
            "manacost_rsya,mtp_banner,mtp_spoiler,svl_vip_btn,khs_poll,spqi_picker,hs_manacost_inline_deck,|,"
            "undo,redo,|,wp_adv,dfw",
            arranged["toolbar1"],
        )
        self.assertEqual(
            "fontselect,fontsizeselect,|,forecolor,backcolor,subscript,removeformat,|,"
            "outdent,indent,|,media,table,|,hr,anchor,charmap,|,pastetext,searchreplace,code",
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
                self.assertRegex(part.strip(), r"^(#wp-content-media-buttons|#wp-content-wrap)(\s|$)", part)
        # Touch sizes stay WordPress-native: no fixed heights or paddings on the buttons.
        self.assertNotRegex(css, r"\.button\s*\{[^}]*(min-height|height|padding)\s*:")

    def test_removed_buttons_live_in_side_panels(self) -> None:
        cards = (ROOT / "wordpress/mu-plugins/hs-card-changes/admin.php").read_text(encoding="utf-8")
        self.assertNotIn("'media_buttons'", cards)
        self.assertRegex(cards, r"add_meta_box\( 'hs-card-changes', [^;]*'side' \)")
        self.assertNotIn("use_block_editor_for_post( $post ) ) {\n\t\t\tadd_meta_box", cards)


if __name__ == "__main__":
    unittest.main()
