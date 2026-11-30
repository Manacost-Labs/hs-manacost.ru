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
DROPPED = {"copy", "cut", "paste", "wp_code", "fullscreen"}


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

    def test_media_row_groups_follow_dom_order(self) -> None:
        self.assertEqual(
            group("Медиа", "[Добавить медиафайл][Создать галерею из API][Вставить загрузку]")
            + group("Вставка в текст", "[Вставить статью][Компонент Manacost][Картинка в строке][Вставить шорткод]")
            + group("ИИ-помощник", "[Заполнить карты][Редактура EditorTeam][Пунктуация и опечатки]"),
            self.result["arranged"],
        )

    def test_media_row_is_untouched_outside_article_screens_and_other_editors(self) -> None:
        self.assertTrue(self.result["untouched"].startswith("[Добавить медиафайл][Вставить статью]"))
        self.assertEqual(self.result["untouched"], self.result["other_type"])
        self.assertNotIn("hs-editor-toolbar__group", self.result["excerpt"])
        self.assertEqual("[Добавить медиафайл]", self.result["excerpt"][:20])

    def test_production_toolbar_is_grouped_without_duplicates(self) -> None:
        arranged = self.result["production"]
        self.assertEqual(
            "formatselect,|,bold,italic,underline,strikethrough,|,bullist,numlist,blockquote,|,"
            "alignleft,aligncenter,alignright,alignjustify,|,link,unlink,|,"
            "manacost_rsya,mtp_banner,mtp_spoiler,spqi_picker,hs_manacost_inline_deck,td_button_key,|,"
            "undo,redo,|,wp_adv,dfw",
            arranged["toolbar1"],
        )
        self.assertEqual(
            "styleselect,fontselect,fontsizeselect,|,forecolor,backcolor,tadv_mark,removeformat,|,"
            "outdent,indent,|,image,media,table,|,hr,wp_more,wp_page,anchor,|,"
            "charmap,emoticons,nonbreaking,|,pastetext,searchreplace,code,|,wp_help",
            arranged["toolbar2"],
        )
        self.assertEqual(("", ""), (arranged["toolbar3"], arranged["toolbar4"]))
        self.assertIs(True, arranged["menubar"])

    def test_every_registered_button_except_dropped_appears_exactly_once(self) -> None:
        for name in ("production", "core"):
            with self.subTest(name=name):
                source = {"production": {
                    "toolbar1": "bold,italic,underline,blockquote,bullist,numlist,alignleft,aligncenter,alignright,link,unlink,fullscreen,undo,redo,wp_adv,hr,wp_page,manacost_rsya,spqi_picker,mtp_banner,mtp_spoiler,td_button_key,dfw",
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
                self.assertEqual(expected, set(arranged))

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
        versions = (ROOT / "wordpress/mu-plugins/hs-article-versions.php").read_text(encoding="utf-8")
        self.assertNotIn("'media_buttons'", cards)
        self.assertNotIn("'media_buttons'", versions.split("'media_buttons' => false")[0])
        self.assertRegex(cards, r"add_meta_box\( 'hs-card-changes', [^;]*'side' \)")
        self.assertNotIn("use_block_editor_for_post( $post ) ) {\n\t\t\tadd_meta_box", cards)


if __name__ == "__main__":
    unittest.main()
