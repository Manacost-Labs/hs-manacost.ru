"""Exercise the WP-CLI importer against a disposable options table."""
import hashlib
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
PAYLOAD = '[ {"topic":"private fixture"} ]\n'


class DictionaryImportTest(unittest.TestCase):
    def invoke(self, mode="apply", *, data=PAYLOAD, host="site.test", digest=None,
               state=None, receipt="", deny="", race="", error=False):
        args = [mode, host, digest or hashlib.sha256(data.encode()).hexdigest()]
        if mode is None:
            args.pop(0)
        config = dict(state=state, receipt=receipt, deny=deny, race=race)
        result = subprocess.run(
            ["php", "tests/fixtures/indexpilot-import.php", json.dumps(config), *args],
            cwd=ROOT, input=data, capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, int(error), result.stderr)
        self.assertEqual(result.stderr, "")
        output = json.loads(result.stdout)
        self.assertNotIn("private fixture", output["message"])
        if error and not race:
            self.assertEqual(output["state"], state)
            self.assertEqual(output["writes"], 0)
        return output

    def test_preview_and_default_are_read_only(self):
        for mode in ("dry-run", None):
            result = self.invoke(mode)
            self.assertEqual(result["writes"], 0)
            self.assertIsNone(result["state"])
            self.assertIn("absent", result["message"])

    def test_validation_precedes_writes(self):
        for kwargs in (dict(data="[]"), dict(data="bad"), dict(data="[{}]"),
                       dict(data=PAYLOAD + " " * 524288), dict(mode="update"),
                       dict(host="other.test"), dict(digest="0" * 64),
                       dict(deny="unique"), dict(deny="manage_options"), dict(deny="manage_category"),
                       dict(deny="manage_post_tag")):
            with self.subTest(kwargs=list(kwargs)):
                self.invoke(**kwargs, error=True)

    def test_initial_state_repeat_and_rollback(self):
        added = self.invoke()
        self.assertEqual(added["writes"], 1)
        state = added["state"]
        self.assertEqual(state, {
            "current": {"version": 1, "owner": 73, "date": "2026-12-15 12:00:00",
                        "json": '[{"topic":"private fixture"}]'},
            "previous": {"version": 0, "owner": 0, "date": "", "json": "[]"}})
        repeat = self.invoke(state=state)
        self.assertEqual(repeat["writes"], 0)
        self.assertNotIn("receipt=", repeat["message"])
        receipt = added["message"].split("receipt=")[1].strip()
        self.invoke("rollback", state=state, error=True)
        self.invoke("rollback", state=state, receipt="0" * 64, error=True)
        removed = self.invoke("rollback", state=state, receipt=receipt)
        self.assertIsNone(removed["state"])
        self.assertEqual(removed["writes"], 1)
        self.assertEqual(self.invoke("rollback", receipt=receipt)["writes"], 0)

    def test_changed_base_and_concurrent_writes_are_preserved(self):
        added = self.invoke()
        state = added["state"]
        receipt = added["message"].split("receipt=")[1].strip()
        for mode in ("apply", "rollback"):
            result = self.invoke(mode, state=state if mode == "rollback" else None,
                                 receipt=receipt, race=mode, error=True)
            self.assertEqual(result["state"], {"concurrent": True})
        state["current"]["date"] = "2026-12-15 12:00:01"
        self.invoke("rollback", state=state, receipt=receipt, error=True)
        state["current"]["version"] = 2
        for mode in ("dry-run", "apply", "rollback"):
            self.invoke(mode, state=state, receipt=receipt, error=True)
        self.invoke(state=[], error=True)
