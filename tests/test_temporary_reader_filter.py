"""Exercise the opt-in incident configuration without a TCP listener or WordPress."""
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

SOURCE = Path(__file__).resolve().parents[1] / "ops/nginx/temporary-reader-filter"
NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
CLIENT = ("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 "
          "(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36")


@unittest.skipUnless(Path(NGINX).is_file(), "nginx not installed")
class TemporaryReaderFilterTest(unittest.TestCase):
    def test_only_matching_guest_filter_requests_share_the_limit(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            endpoint = root / "test.sock"
            (root / "ok").write_text("ok")
            (root / "nginx.conf").write_text(f"""
                daemon off;
                master_process off;
                pid {root}/pid;
                error_log stderr crit;
                events {{ worker_connections 32; }}
                http {{
                    access_log off;
                    include "{SOURCE}/http.conf";
                    server {{
                        listen unix:{endpoint};
                        include "{SOURCE}/server.conf";
                        location / {{ root {root}; try_files /ok =404; }}
                    }}
                }}
            """)
            proc = subprocess.Popen([NGINX, "-e", "stderr", "-p", directory, "-c", str(root / "nginx.conf")])
            try:
                deadline = time.monotonic() + 3
                while not endpoint.exists() and proc.poll() is None and time.monotonic() < deadline:
                    time.sleep(0.02)

                def status(path="/library/?class=x", host="hs-manacost.ru", agent=CLIENT, extra="", method="GET"):
                    with socket.socket(socket.AF_UNIX) as client:
                        client.settimeout(2)
                        client.connect(str(endpoint))
                        client.sendall((f"{method} {path} HTTP/1.0\r\nHost: {host}\r\n"
                                        f"User-Agent: {agent}\r\n{extra}\r\n").encode())
                        return int(client.makefile("rb").readline().split()[1])

                self.assertEqual(status(), 200)
                self.assertIn(429, [status() for _ in range(10)])
                self.assertIn(429, [status("/meta/x/?a=z&rank=1") for _ in range(3)])
                for case in [dict(path="/library/"), dict(path="/library/?q=x"), dict(path="/?class=x"),
                             dict(host="hs-manacost.com"), dict(agent=CLIENT.lower()), dict(method="HEAD"),
                             dict(extra="Referer: https://hs-manacost.ru/\r\n"),
                             dict(extra="Cookie: wordpress_logged_in_mock=yes\r\n")]:
                    self.assertEqual(status(**case), 200, case)
            finally:
                proc.terminate()
                proc.wait(timeout=3)
