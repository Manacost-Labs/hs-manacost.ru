"""Regional route controller of the origin. No network calls."""
import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import threading
import unittest
from unittest import mock


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "ops/monitoring/edge-multi-site-monitor.py"
SPEC = importlib.util.spec_from_file_location("edge_multi_site_monitor", SOURCE)
monitor = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(monitor)

MANACOST = "hs-manacost.ru"


def report(broken=(), codes=None):
    """Build a run where every (edge, site) pair in `broken` lost its page."""
    reports = {}
    for edge, cfg in monitor.EDGES.items():
        sites = {}
        for site in monitor.sites_of(edge):
            sites[site] = {"ok": (edge, site) not in broken,
                           "local_nginx": {"http_code": (codes or {}).get(edge, 200)}}
        reports[edge] = {
            "pool_group": cfg["pool_group"], "sites": sites,
            "ok": all(s["ok"] for s in sites.values()),
            "fail_reasons": [f"{s}:dynamic:0" for e, s in broken if e == edge]}
    return reports


class RouteControllerTest(unittest.TestCase):
    def run_cycles(self, *cycles, state=None):
        """Feed runs one after another and apply each decision to the state."""
        state = state or {"edges": {}}
        history = []
        for reports in cycles:
            monitor.count_runs(state, reports)
            actions = monitor.decide(state, reports)
            for edge, on, reason in actions:
                state["edges"][edge].update(quarantined=on, quarantine_reason=reason)
            history.append(actions)
        return history, state

    def test_controller_watches_the_live_moscow_node(self):
        self.assertEqual(monitor.EDGES["moscow"]["ip"], "91.198.220.213")
        self.assertEqual(monitor.sites_of("moscow"), (MANACOST,))
        relay = (ROOT / "ops/nginx/timeweb/relay.conf").read_text()
        self.assertIn(f"-f {monitor.EDGES['moscow']['quarantine_file']})", relay)

    def test_sick_novosibirsk_leaves_after_two_runs(self):
        sick = report({("novosibirsk", MANACOST)})
        history, _ = self.run_cycles(sick, sick)
        self.assertEqual(history, [[], [("novosibirsk", True, MANACOST + ":dynamic:0")]])

    def test_sites_moscow_does_not_serve_never_move_readers(self):
        other = report({("novosibirsk", "kolodahearthstone.com"), ("novosibirsk", "hearthpulse.net")})
        history, _ = self.run_cycles(*[other] * 5)
        self.assertEqual(history, [[]] * 5)

    def test_russia_never_loses_both_nodes(self):
        both = report({("novosibirsk", MANACOST), ("moscow", MANACOST)})
        history, _ = self.run_cycles(*[both] * 5)
        self.assertEqual(history, [[]] * 5)

        sick = report({("novosibirsk", MANACOST)})
        _, state = self.run_cycles(sick, sick)
        only_moscow = report({("moscow", MANACOST)}, {"novosibirsk": 503})
        history, state = self.run_cycles(*[only_moscow] * 5, state=state)
        self.assertEqual(history, [[]] * 5)
        self.assertFalse(state["edges"]["moscow"]["quarantined"])

    def test_one_lucky_run_does_not_bring_the_node_back(self):
        sick = report({("novosibirsk", MANACOST)}, {"novosibirsk": 503})
        clean = report(codes={"novosibirsk": 503})
        _, state = self.run_cycles(sick, sick)
        runs = [clean] * (monitor.CLEAN_RUNS - 1)
        history, state = self.run_cycles(*runs, sick, *runs, state=state)
        self.assertEqual([a for actions in history for a in actions], [])
        history, _ = self.run_cycles(clean, state=state)
        self.assertEqual(history, [[("novosibirsk", False, "")]])

    def test_lost_quarantine_file_is_put_back(self):
        sick = report({("novosibirsk", MANACOST)})
        _, state = self.run_cycles(sick, sick)
        history, _ = self.run_cycles(sick, state=state)
        self.assertEqual(history, [[("novosibirsk", True, MANACOST + ":dynamic:0")]])

    def test_moscow_quarantine_is_a_local_file(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "quarantine"
            edge = {**monitor.EDGES["moscow"], "quarantine_file": str(path)}
            with mock.patch.dict(monitor.EDGES, moscow=edge), \
                    mock.patch.object(monitor.subprocess, "run", side_effect=AssertionError):
                self.assertTrue(monitor.set_quarantine("moscow", True, "a'b\nc"))
                self.assertEqual(path.read_text(), "ab c\n")
                self.assertTrue(monitor.set_quarantine("moscow", False))
                self.assertFalse(path.exists())
                self.assertTrue(monitor.set_quarantine("moscow", False))

    def test_quarantine_never_follows_a_link(self):
        with tempfile.TemporaryDirectory() as tmp:
            target, link = Path(tmp) / "target", Path(tmp) / "quarantine"
            target.write_text("precious")
            link.symlink_to(target)
            with mock.patch.dict(monitor.EDGES, moscow={**monitor.EDGES["moscow"], "quarantine_file": str(link)}):
                self.assertFalse(monitor.set_quarantine("moscow", True, "x"))
            self.assertEqual(target.read_text(), "precious")

    def test_updated_asset_blames_neither_node(self):
        state = {"edges": {}, "assets": {MANACOST: ["old"]}}
        with mock.patch.object(monitor, "origin_sha256", lambda site: "new"):
            monitor.learn_assets(state)
        self.assertEqual(state["assets"][MANACOST], ["new", "old"])
        with mock.patch.object(monitor, "origin_sha256", lambda site: None):
            monitor.learn_assets(state)
        self.assertEqual(state["assets"][MANACOST], ["new", "old"])
        seen = {}

        def probe(host, ip, path, verify_sha256=(), **options):
            seen.setdefault((ip, host), set()).update(verify_sha256)
            return {"ok": True, "http_code": 200}

        with mock.patch.object(monitor, "curl_probe", probe):
            monitor.probe_edges(state, "1", True)
        for node in ("moscow", "novosibirsk"):
            self.assertEqual(seen[monitor.EDGES[node]["ip"], MANACOST], {"new", "old"})

    def test_damaged_state_starts_from_scratch(self):
        with tempfile.TemporaryDirectory() as tmp, \
                mock.patch.object(monitor, "STATE_PATH", Path(tmp) / "state.json"):
            empty = {"edges": {}, "assets": {}}
            self.assertEqual(monitor.load_state(), empty)
            for text in ("", "[]", '{"edges": null}', '{"edges": {"moscow": 1}}', '{"assets": {"x": "y"}}'):
                monitor.STATE_PATH.write_text(text)
                self.assertEqual(monitor.load_state(), empty, text)
            monitor.STATE_PATH.write_text('{"edges": {"moscow": {"quarantined": true}}}')
            self.assertTrue(monitor.load_state()["edges"]["moscow"]["quarantined"])

    def test_stuck_ssh_is_a_failure_not_a_crash(self):
        stuck = subprocess.TimeoutExpired("ssh", 1)
        with mock.patch.object(monitor.subprocess, "run", side_effect=stuck):
            self.assertFalse(monitor.set_quarantine("novosibirsk", True, "x"))

    def test_log_tells_when_the_node_could_not_be_reached(self):
        reports = {edge: {"pool_group": cfg["pool_group"], "ok": edge != "novosibirsk", "fail_reasons": [],
                          "sites": {MANACOST: {"ok": edge != "novosibirsk", "local_nginx": {"http_code": 0}}}}
                   for edge, cfg in monitor.EDGES.items()}
        with tempfile.TemporaryDirectory() as tmp, \
                mock.patch.object(monitor, "STATE_PATH", Path(tmp) / "state.json"), \
                mock.patch.object(monitor, "LOG_PATH", Path(tmp) / "log"), \
                mock.patch.object(monitor, "origin_is_healthy_locally", lambda: True), \
                mock.patch.object(monitor, "origin_sha256", lambda site: None), \
                mock.patch.object(monitor, "probe_edges", lambda *args: reports), \
                mock.patch.object(monitor, "set_quarantine", lambda *args: False), \
                mock.patch.object(monitor.sys, "argv", ["monitor"]):
            for _ in range(monitor.FAIL_RUNS):
                monitor.main()
            last = json.loads(monitor.LOG_PATH.read_text().splitlines()[-1])
            self.assertEqual([(a["edge"], a["applied"]) for a in last["actions"]], [("novosibirsk", False)])
            self.assertFalse(monitor.load_state()["edges"]["novosibirsk"]["quarantined"])
            with mock.patch.object(monitor, "set_quarantine", lambda *args: True):
                monitor.main()
            last = json.loads(monitor.LOG_PATH.read_text().splitlines()[-1])
            self.assertTrue(last["actions"][0]["applied"])

    def test_all_pairs_are_checked_at_once(self):
        pairs = sum(len(monitor.sites_of(edge)) for edge in monitor.EDGES)
        barrier = threading.Barrier(pairs, timeout=5)

        def probe(host, ip, path, **options):
            if path == monitor.SITES[host]["local_path"]:
                barrier.wait()
            ok = not (ip == monitor.EDGES["novosibirsk"]["ip"] and "_probe=" in path)
            return {"ok": ok, "http_code": 200 if ok else 0}

        with mock.patch.object(monitor, "curl_probe", probe):
            reports = monitor.probe_edges({"edges": {}}, "1", True)
            self.assertTrue(reports["moscow"]["ok"])
            self.assertFalse(reports["novosibirsk"]["ok"])
            self.assertIn(MANACOST + ":dynamic:0", reports["novosibirsk"]["fail_reasons"])
            # A sleeping origin must not blame the nodes for dynamic pages.
            self.assertTrue(monitor.probe_edges({"edges": {}}, "1", False)["novosibirsk"]["ok"])


if __name__ == "__main__":
    unittest.main()
