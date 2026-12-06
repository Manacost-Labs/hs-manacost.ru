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
        # Zero blocking purges or queue dispatches during the interactive delete loop.
        self.assertEqual([], bulk["events_before_shutdown"])
        self.assertEqual(1, bulk["fastcgi_calls"])

        after = bulk["events_after_shutdown"]
        self.assertEqual("fastcgi_finish_request", after[0])
        self.assertEqual("local_decks_cache_cleanup", after[1])
        # Partial purge merged into ONE call with unique URLs; home purge called ONCE.
        partial_events = [e for e in after if isinstance(e, list) and e[0] == "rocket_cf:partial"]
        self.assertEqual(1, len(partial_events))
        self.assertEqual(5, len(partial_events[0][1]))
        self.assertEqual(1, after.count("rocket_cf:home:"))

        # Deleted URLs include published/trashed decks + attachment, exclude drafts, feeds, HTTP, and foreign hosts.
        desktop = bulk["desktop_batch"]
        self.assertIn("https://hs-manacost.ru/decks/deck-1/", desktop)
        self.assertIn("https://hs-manacost.ru/decks/deck-2/", desktop)
        self.assertIn("https://hs-manacost.ru/decks/deck-3/", desktop)
        self.assertIn("https://hs-manacost.ru/wp-content/uploads/pic.webp", desktop)
        self.assertIn("https://hs-manacost.ru/", desktop)
        for forbidden in (
            "https://hs-manacost.ru/decks/draft-4/",
            "https://hs-manacost.ru/feed/",
            "http://hs-manacost.ru/decks/deck-1/",
            "https://evil.example.com/outside-zone/",
        ):
            self.assertNotIn(forbidden, desktop)
        # Mobile APO purge mirrors the deduplicated desktop batch.
        self.assertEqual(len(desktop), bulk["mobile_batch_count"])
        # Draft post ID 104 must not appear in cloudflare_purged_urls post IDs.
        self.assertEqual([101, 102, 103, 105], bulk["purged_hook_ids"])
        # Async dispatchers ran AFTER fastcgi_finish_request().
        self.assertIn("action_scheduler_dispatch", after)
        self.assertIn("rucss_dispatch", after)

    def test_bulk_term_changes_defer_and_collapse_to_single_domain_and_full_cf_purge(self) -> None:
        terms = self.result["bulk_terms"]
        self.assertEqual([], terms["events_before_shutdown"])
        after = terms["events_after_shutdown"]
        self.assertEqual("fastcgi_finish_request", after[0])
        self.assertEqual(1, after.count("rocket_clean_domain"))
        self.assertEqual(1, after.count("rocket_cf:purge_everything"))
        # Full-zone purge supersedes redundant partial and home purges.
        self.assertFalse(any(isinstance(e, list) and e[0] == "rocket_cf:partial" for e in after))
        self.assertNotIn("rocket_cf:home:", after)

    def test_private_taxonomy_does_not_trigger_domain_clean(self) -> None:
        events = self.result["private_term"]["events"]
        self.assertNotIn("rocket_clean_domain", events)
        self.assertNotIn("rocket_cf:purge_everything", events)

    def test_explicit_purge_and_unauthenticated_requests_stay_synchronous(self) -> None:
        explicit = self.result["explicit_purge"]
        self.assertEqual(["rocket_cf:purge_everything"], explicit["events_sync"])
        self.assertEqual(0, explicit["fastcgi_calls"])

        unauth = self.result["unauthenticated"]
        self.assertEqual(["rocket_cf:home:"], unauth["events_sync"])
        self.assertEqual(0, unauth["fastcgi_calls"])

    def test_zone_metadata_cache_behaviour_and_invalidation(self) -> None:
        cache = self.result["zone_meta_cache"]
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
