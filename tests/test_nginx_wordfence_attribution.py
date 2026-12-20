"""Offline contracts for the privacy-bounded 5xx attribution log."""
import json
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
ATTRIBUTION = ROOT / "ops/nginx/wordfence-503-attribution-http.conf"
RESOURCE = ROOT / "ops/nginx/resources/31-wordfence-503-attribution.conf"
PLAUSIBLE_RESOURCE = ROOT / "ops/nginx/resources/plausible-first-party.conf"
NGINX = shutil.which("nginx") or ("/usr/sbin/nginx" if Path("/usr/sbin/nginx").is_file() else None)


def connect_when_listening(client: socket.socket, socket_path: Path, deadline: float, process: subprocess.Popen) -> None:
    """nginx creates its socket file before it listens; under a loaded `make -j` a connect can land in between."""
    while True:
        try:
            client.connect(str(socket_path))
            return
        except (ConnectionRefusedError, FileNotFoundError):
            if time.monotonic() >= deadline or process.poll() is not None:
                raise
            time.sleep(0.01)


class ConnectWhenListeningTests(unittest.TestCase):
    def test_waits_for_a_socket_that_exists_before_it_listens(self) -> None:
        import threading

        with tempfile.TemporaryDirectory() as temporary:
            socket_path = Path(temporary) / "late.sock"
            server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            server.bind(str(socket_path))  # The file exists, but nothing listens yet.
            timer = threading.Timer(0.2, server.listen)
            timer.start()
            process = subprocess.Popen(["sleep", "5"])
            try:
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    connect_when_listening(client, socket_path, time.monotonic() + 2, process)
            finally:
                timer.join()
                process.kill()
                process.wait()
                server.close()

    def test_gives_up_at_the_deadline(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            socket_path = Path(temporary) / "never.sock"
            server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            server.bind(str(socket_path))
            process = subprocess.Popen(["sleep", "5"])
            try:
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    with self.assertRaises(ConnectionRefusedError):
                        connect_when_listening(client, socket_path, time.monotonic() + 0.2, process)
            finally:
                process.kill()
                process.wait()
                server.close()


class WordfenceAttributionNginxTests(unittest.TestCase):
    def test_http_context_configuration_is_privacy_bounded(self) -> None:
        config = ATTRIBUTION.read_text(encoding="utf-8")

        self.assertIn("map $status $hs_manacost_5xx_loggable", config)
        self.assertIn("~^5 1;", config)
        self.assertIn('map "$status:$host" $hs_manacost_5xx_attribution_enabled', config)
        self.assertIn(r"~^5\d\d:hs-manacost\.ru$ 1;", config)
        self.assertIn("map $upstream_http_retry_after $hs_manacost_retry_after_present", config)
        self.assertIn('"retry_after_present":$hs_manacost_retry_after_present', config)
        self.assertIn('"endpoint":"$hs_manacost_5xx_endpoint"', config)
        self.assertIn('"owner":"$hs_manacost_5xx_owner"', config)

        log_format = config.split("log_format hs_manacost_5xx_attribution", 1)[1]
        for forbidden in (
            "$remote_addr",
            "$realip_remote_addr",
            "$request",
            "$request_uri",
            "$args",
            "$http_referer",
            "$http_user_agent",
        ):
            self.assertNotIn(forbidden, log_format)

    def test_only_endpoint_classes_are_logged(self) -> None:
        config = ATTRIBUTION.read_text(encoding="utf-8")

        self.assertIn("map $request_uri $hs_manacost_5xx_endpoint", config)
        self.assertIn(r"~^/wp-login\.php(?:\?|$) login;", config)
        self.assertIn(r"~^/wp-admin(?:/|\?|$) admin;", config)
        self.assertIn(r"~^/wp-json(?:/|\?|$) rest;", config)
        self.assertIn(r"~^/mca(?:/|\?|$) analytics;", config)
        self.assertIn(r"~^/views/hit(?:\?|$) views;", config)
        self.assertIn(r"~^/wp-(?:content|includes)(?:/|\?|$) media;", config)
        self.assertIn("default page;", config)

    def test_only_bounded_owner_classes_are_logged(self) -> None:
        config = ATTRIBUTION.read_text(encoding="utf-8")

        self.assertIn("map $request_uri $hs_manacost_5xx_owner_hint", config)
        self.assertIn("map \"$hs_manacost_5xx_owner_hint:$upstream_status\" $hs_manacost_5xx_owner", config)
        for owner in ("wordpress", "plausible", "views", "media_fallback", "nginx"):
            self.assertIn(owner, config)
        self.assertIn(r"~^/wp-content/(?:uploads|uploads-webpc)(?:/|\?|$) media_fallback;", config)

    def test_plausible_locations_keep_their_log_and_add_sanitized_attribution(self) -> None:
        config = PLAUSIBLE_RESOURCE.read_text(encoding="utf-8")
        canonical = (
            "access_log /var/www/httpd-logs/hs-manacost.ru.plausible.access.log "
            "combined if=$hs_manacost_plausible_ru_loggable;"
        )
        mirror = (
            "access_log /var/www/httpd-logs/hs-manacost.com.plausible.access.log "
            "combined if=$hs_manacost_plausible_com_loggable;"
        )
        attribution = (
            "access_log /var/www/httpd-logs/hs-manacost.ru.5xx-attribution.log "
            "hs_manacost_5xx_attribution if=$hs_manacost_5xx_attribution_enabled;"
        )

        self.assertEqual(2, config.count(canonical))
        self.assertEqual(2, config.count(mirror))
        self.assertEqual(2, config.count(attribution))
        self.assertNotIn("hs-manacost.ru.access.log", config)

    def test_plausible_host_logs_are_split_before_reconciliation(self) -> None:
        config = ATTRIBUTION.read_text(encoding="utf-8")

        self.assertIn("map $host $hs_manacost_plausible_ru_loggable", config)
        self.assertIn("map $host $hs_manacost_plausible_com_loggable", config)
        self.assertIn(r"~^(?:www\.)?hs-manacost\.ru$ 1;", config)
        self.assertIn(r"~^(?:www\.)?hs-manacost\.com$ 1;", config)

    def test_shared_resource_only_attaches_to_the_canonical_host(self) -> None:
        resource = RESOURCE.read_text(encoding="utf-8")
        directive = (
            "access_log /var/www/httpd-logs/hs-manacost.ru.5xx-attribution.log "
            "hs_manacost_5xx_attribution if=$hs_manacost_5xx_attribution_enabled;"
        )

        self.assertEqual(directive, resource.strip())

    def test_retired_host_cannot_forward_requests_to_wordpress(self):
        for filename in ("staging.conf", "retired-test-edge.conf"):
            config = (ROOT / "ops/nginx" / filename).read_text()
            self.assertEqual(2, config.count("server_name test.hs-manacost.ru;"))
            self.assertEqual(2, config.count("return 410;"))
            self.assertIn("ssl_reject_handshake on;", config)
            self.assertNotRegex(config, r"fastcgi_pass|proxy_pass|include |root /|access_log ")

    def test_rollback_removes_only_targets_created_by_the_release(self) -> None:
        runbook = (ROOT / "docs/operations/wordfence-503-attribution.md").read_text(encoding="utf-8")

        self.assertIn("whether each target exists", runbook)
        self.assertIn("rollback must remove the file that this release created", runbook)
        self.assertIn("remove each target that was absent", runbook)
        self.assertIn("before the release", runbook)
        self.assertIn("plausible-first-party.conf", runbook)
        self.assertIn("first restores the pre-change Plausible location resource", runbook)

    @unittest.skipUnless(NGINX, "nginx is unavailable")
    def test_http_context_file_passes_nginx_syntax_check(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            config = directory / "nginx.conf"
            plausible = directory / "plausible-first-party.conf"
            plausible.write_text(
                PLAUSIBLE_RESOURCE.read_text(encoding="utf-8")
                .replace("/var/www/httpd-logs/hs-manacost.ru.plausible.access.log", "/dev/null")
                .replace("/var/www/httpd-logs/hs-manacost.com.plausible.access.log", "/dev/null")
                .replace("/var/www/httpd-logs/hs-manacost.ru.5xx-attribution.log", "/dev/null"),
                encoding="utf-8",
            )
            config.write_text(
                f"pid {directory / 'nginx.pid'};\n"
                "events {}\n"
                "http {\n"
                f"  include {ATTRIBUTION};\n"
                "  server {\n"
                "    listen 127.0.0.1:18882;\n"
                "    access_log /dev/null hs_manacost_5xx_attribution if=$hs_manacost_5xx_loggable;\n"
                f"    include {plausible};\n"
                "    return 204;\n"
                "  }\n"
                "}\n",
                encoding="utf-8",
            )
            result = subprocess.run(
                [NGINX, "-t", "-p", str(directory), "-c", str(config)],
                capture_output=True,
                text=True,
                timeout=10,
            )

        self.assertEqual(0, result.returncode, result.stderr)

    @unittest.skipUnless(NGINX, "nginx is unavailable")
    def test_5xx_only_log_emits_the_bounded_attribution_shape(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            socket_path = directory / "nginx.sock"
            log_path = directory / "attribution.log"
            config = directory / "nginx.conf"
            config.write_text(
                f"pid {directory / 'nginx.pid'};\n"
                f"error_log {directory / 'error.log'} notice;\n"
                "events {}\n"
                "http {\n"
                f"  include {ATTRIBUTION};\n"
                "  server {\n"
                f"    listen unix:{socket_path};\n"
                "    server_name hs-manacost.ru;\n"
                f"    access_log {log_path} hs_manacost_5xx_attribution if=$hs_manacost_5xx_attribution_enabled;\n"
                "    location = /healthy { return 200; }\n"
                "    location = /blocked { return 503; }\n"
                "  }\n"
                "}\n",
                encoding="utf-8",
            )
            process = subprocess.Popen(
                [NGINX, "-g", "daemon off;", "-p", str(directory), "-c", str(config)],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
            )
            try:
                deadline = time.monotonic() + 2
                while not socket_path.exists() and time.monotonic() < deadline:
                    if process.poll() is not None:
                        self.fail("candidate nginx exited before opening its socket")
                    time.sleep(0.01)
                self.assertTrue(socket_path.exists(), "candidate nginx did not open its socket")

                def request(path: str) -> bytes:
                    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                        connect_when_listening(client, socket_path, deadline, process)
                        client.sendall(
                            f"GET {path} HTTP/1.1\r\nHost: hs-manacost.ru\r\nConnection: close\r\n\r\n".encode()
                        )
                        chunks = []
                        while chunk := client.recv(4096):
                            chunks.append(chunk)
                        return b"".join(chunks)

                self.assertIn(b" 200 ", request("/healthy"))
                if log_path.exists():
                    self.assertEqual("", log_path.read_text(encoding="utf-8"))

                self.assertIn(b" 503 ", request("/blocked"))
                deadline = time.monotonic() + 1
                lines = []
                while time.monotonic() < deadline:
                    lines = log_path.read_text(encoding="utf-8").splitlines() if log_path.exists() else []
                    if lines:
                        break
                    time.sleep(0.01)
            finally:
                process.terminate()
                process.wait(timeout=5)

        self.assertEqual(1, len(lines))
        entry = json.loads(lines[0])
        self.assertEqual(
            {"time", "status", "endpoint", "owner", "upstream_status", "retry_after_present"},
            set(entry),
        )
        self.assertRegex(entry["time"], r"^\d{4}-\d{2}-\d{2}T")
        self.assertEqual(
            {"status": 503, "endpoint": "page", "owner": "nginx", "upstream_status": "",
             "retry_after_present": 0},
            {key: entry[key] for key in entry if key != "time"},
        )

    @unittest.skipUnless(NGINX, "nginx is unavailable")
    def test_internal_rewrite_keeps_original_rest_endpoint_class(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            socket_path = directory / "nginx.sock"
            log_path = directory / "attribution.log"
            config = directory / "nginx.conf"
            config.write_text(
                f"pid {directory / 'nginx.pid'};\n"
                f"error_log {directory / 'error.log'} notice;\n"
                "events {}\n"
                "http {\n"
                f"  include {ATTRIBUTION};\n"
                "  server {\n"
                f"    listen unix:{socket_path};\n"
                "    server_name hs-manacost.ru;\n"
                f"    access_log {log_path} hs_manacost_5xx_attribution if=$hs_manacost_5xx_attribution_enabled;\n"
                "    location / { rewrite ^ /index.php last; }\n"
                "    location = /index.php { return 503; }\n"
                "  }\n"
                "}\n",
                encoding="utf-8",
            )
            process = subprocess.Popen(
                [NGINX, "-g", "daemon off;", "-p", str(directory), "-c", str(config)],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
            )
            try:
                deadline = time.monotonic() + 2
                while not socket_path.exists() and time.monotonic() < deadline:
                    if process.poll() is not None:
                        self.fail("candidate nginx exited before opening its socket")
                    time.sleep(0.01)
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    connect_when_listening(client, socket_path, deadline, process)
                    client.sendall(
                        b"GET /wp-json/wp/v2/posts?secret=never-log HTTP/1.1\r\n"
                        b"Host: hs-manacost.ru\r\nConnection: close\r\n\r\n"
                    )
                    while client.recv(4096):
                        pass
                deadline = time.monotonic() + 1
                while not log_path.exists() and time.monotonic() < deadline:
                    time.sleep(0.01)
            finally:
                process.terminate()
                process.wait(timeout=5)

            raw = log_path.read_text(encoding="utf-8")
            entry = json.loads(raw)
            self.assertEqual("rest", entry["endpoint"])
            self.assertNotIn("wp-json", raw)
            self.assertNotIn("never-log", raw)

    @unittest.skipUnless(NGINX, "nginx is unavailable")
    def test_shared_plausible_resource_splits_canonical_and_mirror_logs(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            socket_path = directory / "nginx.sock"
            canonical_log = directory / "canonical.log"
            mirror_log = directory / "mirror.log"
            attribution_log = directory / "attribution.log"
            resource = directory / "plausible.conf"
            resource.write_text(
                PLAUSIBLE_RESOURCE.read_text(encoding="utf-8")
                .replace("http://127.0.0.1:8000", "http://127.0.0.1:9")
                .replace("/var/www/httpd-logs/hs-manacost.ru.plausible.access.log", str(canonical_log))
                .replace("/var/www/httpd-logs/hs-manacost.com.plausible.access.log", str(mirror_log))
                .replace("/var/www/httpd-logs/hs-manacost.ru.5xx-attribution.log", str(attribution_log)),
                encoding="utf-8",
            )
            config = directory / "nginx.conf"
            config.write_text(
                f"pid {directory / 'nginx.pid'};\n"
                f"error_log {directory / 'error.log'} notice;\n"
                "events {}\n"
                "http {\n"
                f"  include {ATTRIBUTION};\n"
                "  server {\n"
                f"    listen unix:{socket_path};\n"
                "    server_name hs-manacost.ru hs-manacost.com;\n"
                "    access_log off;\n"
                f"    include {resource};\n"
                "  }\n"
                "}\n",
                encoding="utf-8",
            )
            process = subprocess.Popen(
                [NGINX, "-g", "daemon off;", "-p", str(directory), "-c", str(config)],
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
            )
            try:
                deadline = time.monotonic() + 2
                while not socket_path.exists() and time.monotonic() < deadline:
                    if process.poll() is not None:
                        self.fail("candidate nginx exited before opening its socket")
                    time.sleep(0.01)
                for host in ("hs-manacost.ru", "hs-manacost.com"):
                    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                        connect_when_listening(client, socket_path, deadline, process)
                        client.sendall(
                            f"GET /mca/event HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n\r\n".encode()
                        )
                        while client.recv(4096):
                            pass
            finally:
                process.terminate()
                process.wait(timeout=5)

            self.assertEqual(1, len(canonical_log.read_text(encoding="utf-8").splitlines()))
            self.assertEqual(1, len(mirror_log.read_text(encoding="utf-8").splitlines()))
            entries = attribution_log.read_text(encoding="utf-8").splitlines()
            self.assertEqual(1, len(entries))
            self.assertEqual("plausible", json.loads(entries[0])["owner"])


if __name__ == "__main__":
    unittest.main()
