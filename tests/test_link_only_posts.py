from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / "tests/fixtures/link-only-posts.php"
SEARCH_INDEX = ROOT / "wordpress/mu-plugins/hs-manacost-search/index.php"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"

HIDDEN = {"77": {"_hs_link_only": "1"}}
EDITOR_FORM = {"hs_link_only_nonce": "nonce", "hs_link_only": "1"}


class LinkOnlyPostsTest(unittest.TestCase):
    def run_step(self, step: str, **scenario: object) -> dict:
        scenario["step"] = step
        result = subprocess.run(
            [PHP_BINARY, str(FIXTURE), json.dumps(scenario)],
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        return json.loads(result.stdout)

    # Editor control and saving.

    def test_saves_before_indexpilot_reacts_to_the_status_change(self) -> None:
        hooks = self.run_step("hooks", option=[])
        self.assertIn(["save_from_editor", 5], hooks["actions"]["pre_post_update"])
        self.assertIn(["save_from_editor", 5], hooks["actions"]["save_post_post"])
        self.assertIn(["exclude_from_query", 1], hooks["actions"]["pre_get_posts"])
        # A last pass catches listings that set post__in in their own pre_get_posts.
        self.assertIn(["exclude_from_query", 9223372036854775807], hooks["actions"]["pre_get_posts"])
        self.assertIn(["indexpilot_robots", 20], hooks["filters"]["indexpilot_robots"])
        self.assertIn(["exclude_from_search_index", 10], hooks["filters"]["hs_search_exclude_post"])

    def test_control_explains_the_effect_and_reflects_the_saved_choice(self) -> None:
        html = self.run_step("render", option=[77], meta=HIDDEN)["html"]
        self.assertIn('name="hs_link_only"', html)
        self.assertIn('checked="checked"', html)
        self.assertIn('aria-describedby="hs_link_only_help"', html)
        self.assertIn("Только по ссылке", html)
        self.assertIn("по прямой ссылке", html)
        self.assertIn('value="hs_link_only_save_77"', html)
        unchecked = self.run_step("render", option=[])["html"]
        self.assertNotIn("checked=", unchecked)

    def test_checking_the_box_stores_meta_and_the_autoloaded_id_list(self) -> None:
        out = self.run_step("save", option=[12], meta={"12": {"_hs_link_only": "1"}}, post=EDITOR_FORM)
        self.assertEqual(out["meta"]["77"]["_hs_link_only"], "1")
        self.assertEqual(out["options"]["hs_link_only_ids"], [12, 77])
        self.assertTrue(out["autoload"]["hs_link_only_ids"])

    def test_saving_rebuilds_the_list_so_parallel_saves_keep_each_other(self) -> None:
        # Another editor marked post 30 a moment ago; this request still holds the older list.
        meta = {"12": {"_hs_link_only": "1"}, "30": {"_hs_link_only": "1"}}
        out = self.run_step("save", option=[12], meta=meta, post=EDITOR_FORM)
        self.assertEqual(out["options"]["hs_link_only_ids"], [12, 30, 77])

    def test_unchecking_the_box_removes_meta_and_id(self) -> None:
        meta = {"12": {"_hs_link_only": "1"}, **HIDDEN}
        out = self.run_step("save", option=[12, 77], meta=meta, post={"hs_link_only_nonce": "nonce"})
        self.assertNotIn("_hs_link_only", out["meta"].get("77", {}))
        self.assertEqual(out["options"]["hs_link_only_ids"], [12])

    def test_requests_without_a_valid_editor_form_change_nothing(self) -> None:
        cases = {
            "no editor form (quick edit, REST, cron)": {"post": {}},
            "invalid nonce": {"post": EDITOR_FORM, "nonce_ok": False},
            "no permission": {"post": EDITOR_FORM, "can_edit": False},
            "autosave": {"post": EDITOR_FORM, "autosave": True},
            "revision": {"post": EDITOR_FORM, "revision": True},
            "page": {"post": EDITOR_FORM, "post_type": "page"},
            "unexpected value": {"post": {"hs_link_only_nonce": "nonce", "hs_link_only": "yes"}},
        }
        for name, extra in cases.items():
            with self.subTest(name):
                out = self.run_step("save", option=[12], meta=HIDDEN, **extra)
                self.assertEqual(out["options"]["hs_link_only_ids"], [12])
                self.assertEqual(out["meta"]["77"]["_hs_link_only"], "1")

    def test_deleted_post_leaves_the_list(self) -> None:
        # WordPress removes the meta before deleted_post fires.
        out = self.run_step("delete", option=[12, 77], meta={"12": {"_hs_link_only": "1"}})
        self.assertEqual(out["options"]["hs_link_only_ids"], [12])

    def test_lost_option_is_rebuilt_once_from_post_meta(self) -> None:
        out = self.run_step("query", option=None, meta={"77": {"_hs_link_only": "1"}, "5": {"_hs_link_only": "0"}})
        self.assertEqual(out["db_reads"], 1)
        self.assertEqual(out["options"]["hs_link_only_ids"], [77])
        self.assertEqual(out["vars"]["post__not_in"], [77])

    def test_post_list_labels_link_only_articles(self) -> None:
        self.assertEqual(self.run_step("states", option=[77])["states"], {"hs_link_only": "По ссылке"})

    # Public listings.

    def test_public_listings_skip_link_only_articles_and_keep_existing_exclusions(self) -> None:
        out = self.run_step("query", option=[77, 90], vars={"post_type": "post", "post__not_in": [3, 77]})
        self.assertEqual(out["vars"]["post__not_in"], [3, 77, 90])

    def test_no_link_only_articles_leaves_queries_untouched(self) -> None:
        out = self.run_step("query", option=[], vars={"post_type": "post"})
        self.assertNotIn("post__not_in", out["vars"])

    def test_direct_lookups_still_open_the_article(self) -> None:
        for vars_ in ({"name": "secret-guide"}, {"p": 77}, {"page_id": 4}, {"pagename": "about"}):
            with self.subTest(vars_):
                out = self.run_step("query", option=[77], vars=vars_)
                self.assertNotIn("post__not_in", out["vars"])

    def test_lists_of_chosen_ids_lose_link_only_articles(self) -> None:
        # WP_Query ignores post__not_in when post__in is set (TagDiv sort modes, search ranking).
        out = self.run_step("query", option=[77], vars={"post__in": [5, 77, 9]})
        self.assertEqual(out["vars"]["post__in"], [5, 9])
        self.assertNotIn("post__not_in", out["vars"])
        only_hidden = self.run_step("query", option=[77], vars={"post__in": [77]})
        self.assertEqual(only_hidden["vars"]["post__in"], [0])

    def test_article_page_modules_still_see_the_article_itself(self) -> None:
        out = self.run_step("query", option=[77, 90], vars={}, singular=True, queried=77)
        self.assertEqual(out["vars"]["post__not_in"], [90])

    def test_who_sees_link_only_articles_in_listings(self) -> None:
        hidden = {
            "front end visitor": {},
            "front end editor": {"can_edit": True},
            "TagDiv AJAX for a visitor": {"ajax": True, "can_edit": False},
            "REST for a visitor": {"rest": True, "can_edit": False},
        }
        visible = {
            "wp-admin screen": {"admin": True},
            "editor AJAX": {"ajax": True, "can_edit": True},
            "editor REST": {"rest": True, "can_edit": True},
            "WP-Cron maintenance": {"cron": True},
        }
        for name, extra in hidden.items():
            with self.subTest(name):
                self.assertEqual(self.run_step("query", option=[77], vars={}, **extra)["vars"]["post__not_in"], [77])
        for name, extra in visible.items():
            with self.subTest(name):
                self.assertNotIn("post__not_in", self.run_step("query", option=[77], vars={}, **extra)["vars"])

    def test_previous_and_next_links_skip_link_only_articles(self) -> None:
        where = self.run_step("adjacent", option=[77, 90])["where"]
        self.assertTrue(where.endswith(" AND p.ID NOT IN (77,90)"))
        self.assertEqual(self.run_step("adjacent", option=[])["where"], "WHERE p.post_date < '2026-12-01'")

    # Indexing and search.

    def test_indexpilot_marks_link_only_articles_noindex(self) -> None:
        robots = ["index", "follow", "max-snippet:-1"]
        hidden = self.run_step("indexpilot", option=[77], context={"type": "post", "object_id": 77}, robots=robots)
        self.assertEqual(hidden["robots"], ["noindex", "follow"])
        nofollow = self.run_step("indexpilot", option=[77], context={"type": "post", "object_id": 77}, robots=["index", "nofollow"])
        self.assertEqual(nofollow["robots"], ["noindex", "nofollow"])
        other = self.run_step("indexpilot", option=[77], context={"type": "post", "object_id": 12}, robots=robots)
        self.assertEqual(other["robots"], robots)
        term = self.run_step("indexpilot", option=[77], context={"type": "term", "object_id": 77}, robots=robots)
        self.assertEqual(term["robots"], robots)

    def test_article_page_gets_noindex_without_indexpilot(self) -> None:
        robots = self.run_step("wp_robots", option=[77], singular=True, queried=77)["robots"]
        self.assertNotIn("index", robots)
        self.assertTrue(robots["noindex"])
        self.assertTrue(robots["follow"])
        other = self.run_step("wp_robots", option=[77], singular=True, queried=12)["robots"]
        self.assertTrue(other["index"])

    def test_search_index_leaves_out_link_only_articles(self) -> None:
        self.assertEqual(self.run_step("search", option=[77])["excluded"], {"77": True, "12": False})
        source = SEARCH_INDEX.read_text(encoding="utf-8")
        self.assertIn("apply_filters( 'hs_search_exclude_post', false, $post )", source)


if __name__ == "__main__":
    unittest.main()
