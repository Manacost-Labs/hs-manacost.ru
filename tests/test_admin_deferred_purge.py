"""Regression tests for wp-admin deferred/deduplicated purges and Cloudflare zone-metadata cache."""
from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class AdminDeferredPurgeTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        completed = subprocess.run(
            [PHP_BINARY, "tests/fixtures/admin-deferred-purge.php"],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )
        assert completed.returncode == 0, completed.stdout + completed.stderr
        cls.result = json.loads(completed.stdout)

    def test_bulk_delete_defers_and_deduplicates_after_fastcgi_finish(self) -> None:
        bulk = self.result["bulk_delete"]
        self.assertTrue(bulk["deferred_local"])
        self.assertEqual([], bulk["events_before_shutdown"])
        self.assertEqual(1, bulk["fastcgi_calls"])

        after = bulk["events_after_shutdown"]
        # Regular plugins' PHP_INT_MAX shutdown hooks complete BEFORE fastcgi_finish_request().
        self.assertEqual("plugin_probe_php_int_max", after[0])
        self.assertEqual("fastcgi_finish_request", after[1])
        self.assertEqual("local_decks_cache_cleanup", after[2])

        partial_events = [e for e in after if isinstance(e, list) and e[0] == "rocket_cf:partial"]
        self.assertEqual(1, len(partial_events))
        self.assertEqual(5, len(partial_events[0][1]))
        self.assertEqual(1, after.count("rocket_cf:home:"))

        desktop = bulk["desktop_batch"]
        for expected in (
            "https://hs-manacost.ru/decks/deck-1/",
            "https://hs-manacost.ru/decks/deck-2/",
            "https://hs-manacost.ru/decks/deck-3/",
            "https://hs-manacost.ru/wp-content/uploads/pic.webp",
            "https://hs-manacost.ru/",
        ):
            self.assertIn(expected, desktop)
        for forbidden in (
            "https://hs-manacost.ru/decks/draft-4/",
            "https://hs-manacost.ru/feed/",
            "http://hs-manacost.ru/decks/deck-1/",
            "https://evil.example.com/outside-zone/",
        ):
            self.assertNotIn(forbidden, desktop)
        self.assertEqual(len(desktop), bulk["mobile_batch_count"])
        self.assertEqual([101, 102, 103, 105], bulk["purged_hook_ids"])
        self.assertIn("action_scheduler_dispatch", after)
        self.assertIn("rucss_dispatch", after)

    def test_trash_unpublish_and_slug_rename_capture_pre_mutation_urls(self) -> None:
        desktop = self.result["pre_mutation_capture"]["desktop_batch"]
        self.assertIn("https://hs-manacost.ru/trashed-article/", desktop)
        self.assertIn("https://hs-manacost.ru/unpublished-page/", desktop)
        self.assertIn("https://hs-manacost.ru/decks/old-slug/", desktop)

    def test_bulk_term_changes_prefer_cf_purge_everything_and_supersede_partials(self) -> None:
        terms = self.result["bulk_terms"]
        self.assertEqual([], terms["events_before_shutdown"])
        after = terms["events_after_shutdown"]
        self.assertEqual("fastcgi_finish_request", after[0])
        self.assertEqual(1, after.count("rocket_clean_domain"))
        # Official Cloudflare Hooks::purgeCacheEverything() is preferred over WP Rocket's DB-option-only gate.
        self.assertEqual(1, after.count("cf_hooks:everything"))
        self.assertEqual(0, after.count("rocket_cf:purge_everything"))
        self.assertFalse(any(isinstance(e, list) and e[0] == "rocket_cf:partial" for e in after))
        self.assertNotIn("rocket_cf:home:", after)

    def test_readonly_locked_get_and_unhooked_action_scheduler_respected(self) -> None:
        self.assertEqual(0, self.result["readonly_locked_get"]["fastcgi_calls"])
        unhooked = self.result["unhooked_as"]
        self.assertNotIn("action_scheduler_dispatch", unhooked["events"])
        self.assertEqual(0, unhooked["fastcgi_calls"])

    def test_excluded_actions_and_unauthenticated_requests_stay_synchronous(self) -> None:
        bypasses = self.result["bypasses"]
        self.assertEqual(["rocket_cf:purge_everything"], bypasses["as_worker"])
        self.assertEqual(["rocket_cf:purge_everything"], bypasses["manual_purge"])
        self.assertEqual(["rocket_cf:home:"], bypasses["unauth"])

    def test_zone_metadata_cache_behaviour_null_safety_and_invalidation(self) -> None:
        cache = self.result["zone_meta_cache"]
        self.assertTrue(cache["null_url_safe"])
        self.assertTrue(cache["non_arr_args_safe"])
        self.assertTrue(cache["null_resp_safe"])
        self.assertTrue(cache["miss_before_store"])
        self.assertTrue(cache["miss_after_500"])
        self.assertEqual(200, cache["hit_after_200_code"])
        self.assertEqual('{"success":true,"result":[]}', cache["hit_after_200_body"])
        self.assertTrue(cache["delete_bypass"])
        self.assertTrue(cache["proxy_bypass"])
        self.assertTrue(cache["https_hit_before_patch"])
        self.assertTrue(cache["https_miss_after_patch"])


if __name__ == "__main__":
    unittest.main()
