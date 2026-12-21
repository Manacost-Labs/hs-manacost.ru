"""Keep the standalone reader security suite in every canonical quality gate."""

import json
import os
import subprocess
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[1]


class ReaderFoundationContractTests(unittest.TestCase):
    def test_canonical_check_includes_reader_suite(self):
        plan = subprocess.check_output(
            ["make", "-n", "check"], cwd=ROOT, text=True,
            env={"PATH": os.environ["PATH"], "GITHUB_ACTIONS": "true"},
        )
        self.assertIn("node --test services/reader/test/*.test.js", plan.splitlines())

    def test_every_quality_gate_provisions_node_before_running(self):
        workflow = (ROOT / ".github/workflows/quality.yml").read_text()
        for job, command in (("check", "Check repository"),
                             ("reader-package", "node --test services/reader/test/*.test.js")):
            steps = workflow.split(f"\n  {job}:\n", 1)[1].split("\n\n  ", 1)[0]
            before, found, _ = steps.partition(command)
            self.assertTrue(found, job)
            self.assertIn("actions/setup-node@", before)
            self.assertIn("node-version: '22.22.2'", before)

    def test_reader_has_explicit_security_owner(self):
        rules = json.loads((ROOT / "config/change-impact-map.json").read_text())["rules"]
        reader = next(rule for rule in rules if "services/reader/**" in rule["patterns"])
        self.assertTrue(reader["classified"])
        self.assertEqual(reader["risk"], "high")
        self.assertIn("make reader-test", reader["checks"])
