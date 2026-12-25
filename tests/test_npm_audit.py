import contextlib
import io
import json
import runpy
import shutil
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "ops/ci/npm-audit.py"
LOCK = {"lockfileVersion": 3, "packages": {
    "": {"name": "service", "version": "1.0.0"},
    "node_modules/a": {"version": "1.0.0"},
    "node_modules/b/node_modules/a": {"version": "2.0.0", "dev": True},
    "node_modules/@scope/c": {"version": "3.0.0-beta.1"},
    "node_modules/alias": {"name": "d", "version": "4.0.0"},
}}
SENT = {"a": ["1.0.0", "2.0.0"], "@scope/c": ["3.0.0-beta.1"], "d": ["4.0.0"]}


def advisory(severity="moderate", **fields):
    return {"id": 1, "url": "https://example.test/1", "title": "t", "severity": severity,
            "vulnerable_versions": "<9", **fields}


class NpmAuditTests(unittest.TestCase):
    """The registry answers from a local server. npm itself is replaced by its exit code."""

    def setUp(self):
        self.asked = []
        self.answer = (200, {})
        self.missing = 0
        case = self

        class Registry(BaseHTTPRequestHandler):
            def do_POST(self):
                case.asked.append(json.loads(self.rfile.read(int(self.headers["Content-Length"]))))
                status, body = case.answer
                body = body if isinstance(body, bytes) else json.dumps(body).encode()
                self.send_response(status)
                self.send_header("Content-Length", str(len(body) + case.missing))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *args):
                pass

        server = HTTPServer(("127.0.0.1", 0), Registry)
        threading.Thread(target=server.serve_forever, args=(0.01,), daemon=True).start()
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        self.audit = runpy.run_path(str(SCRIPT))["audit"]
        self.audit.__globals__["ADVISORIES"] = f"http://127.0.0.1:{server.server_port}/bulk"
        self.service = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.service)
        self.lock(LOCK)

    def lock(self, content):
        text = content if isinstance(content, str) else json.dumps(content)
        (Path(self.service) / "package-lock.json").write_text(text)

    def run_audit(self, npm=0):
        """Return the exit code, the output and what npm was asked, if anything."""
        with mock.patch("subprocess.run", return_value=mock.Mock(returncode=npm)) as run, \
                contextlib.redirect_stdout(io.StringIO()) as output:
            code = self.audit(self.service)
        return code, output.getvalue(), [call.args[0] for call in run.call_args_list]

    def test_asks_about_every_locked_version_and_passes_without_npm(self):
        code, output, npm = self.run_audit(npm=1)
        self.assertEqual((0, []), (code, npm))
        self.assertEqual([SENT], self.asked)
        self.assertIn("no high or critical advisories", output)

    def test_lists_milder_advisories(self):
        self.answer = 200, {"a": [advisory("low"), advisory("info")], "d": [advisory()]}
        code, output, npm = self.run_audit(npm=1)
        self.assertEqual((0, []), (code, npm))
        for line in ("low a https://example.test/1", "info a", "moderate d"):
            self.assertIn(line, output)

    def test_npm_judges_severe_advisories_and_every_doubt(self):
        packages = LOCK["packages"]
        broken = {
            "high": (LOCK, (200, {"a": [advisory()], "d": [advisory("high")]})),
            "critical": (LOCK, (200, {"a": [advisory("critical")]})),
            "new severity": (LOCK, (200, {"a": [advisory("severe")]})),
            "no severity": (LOCK, (200, {"a": [{"id": 1, "url": "u"}]})),
            "severity is not text": (LOCK, (200, {"a": [advisory(["low"])]})),
            "other package": (LOCK, (200, {"x": [advisory()]})),
            "not a list": (LOCK, (200, {"a": "none"})),
            "error object": (LOCK, (200, {"error": "try later"})),
            "list": (LOCK, (200, [])),
            "null": (LOCK, (200, None)),
            "not JSON": (LOCK, (200, b"<html>")),
            "not text": (LOCK, (200, b"\xff\xfe\x00")),
            "server error": (LOCK, (503, {})),
            "refused": (LOCK, (403, {})),
            "old lock file": ({**LOCK, "lockfileVersion": 1}, (200, {})),
            "future lock file": ({**LOCK, "lockfileVersion": 4}, (200, {})),
            "no packages": ({"lockfileVersion": 3}, (200, {})),
            "only the service": ({"lockfileVersion": 3, "packages": {"": {}}}, (200, {})),
            "workspace": ({"lockfileVersion": 3, "packages": {**packages, "packages/x": {"version": "1.0.0"}}}, (200, {})),
            "link": ({"lockfileVersion": 3, "packages": {**packages, "node_modules/x": {"link": True}}}, (200, {})),
            "no version": ({"lockfileVersion": 3, "packages": {**packages, "node_modules/x": {}}}, (200, {})),
            "not a lock file": ("[]", (200, {})),
            "empty lock file": ("", (200, {})),
        }
        for name, (lock, answer) in broken.items():
            self.lock(lock)
            self.answer = answer
            for verdict in (0, 1):
                with self.subTest(name, npm=verdict):
                    code, output, npm = self.run_audit(npm=verdict)
                    self.assertEqual(verdict, code)
                    self.assertEqual([["npm", "audit", "--prefix", self.service, "--package-lock-only",
                                       "--audit-level=high"]], npm)
                    self.assertIn("Asking npm", output)

    def test_npm_judges_when_the_registry_or_the_lock_file_is_missing(self):
        self.missing = 100  # The connection breaks in the middle of the answer.
        self.assertEqual(1, self.run_audit(npm=1)[0])
        self.audit.__globals__["ADVISORIES"] = "http://127.0.0.1:1/bulk"
        self.assertEqual(1, self.run_audit(npm=1)[0])
        (Path(self.service) / "package-lock.json").unlink()
        self.assertEqual(1, self.run_audit(npm=1)[0])

    def test_one_bad_service_fails_the_command(self):
        for codes, expected in (((0, 0), 0), ((1, 0), 1), ((0, 1), 1), ((0, -9), 1), ((-6, 0), 1)):
            with self.subTest(codes), mock.patch("sys.argv", ["npm-audit.py", "one", "two"]), \
                    mock.patch("subprocess.run", side_effect=[mock.Mock(returncode=code) for code in codes]) as run, \
                    contextlib.redirect_stdout(io.StringIO()):
                # Neither directory exists, so both questions go to npm.
                with self.assertRaises(SystemExit) as stop:
                    runpy.run_path(str(SCRIPT), run_name="__main__")
                self.assertEqual((expected, 2), (stop.exception.code, run.call_count))

    def test_the_services_have_lock_files_the_script_understands(self):
        locked = runpy.run_path(str(SCRIPT))["locked_versions"]
        for service, package in (("web-v2", "next"), ("articles-mcp", "hono")):
            self.assertIn(package, locked(ROOT / "services" / service))
            self.assertFalse((ROOT / "services" / service / "npm-shrinkwrap.json").exists(), "npm reads it first")


if __name__ == "__main__":
    unittest.main()
