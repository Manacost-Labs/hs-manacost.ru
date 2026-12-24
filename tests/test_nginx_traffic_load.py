"""The load log records only dynamic answers and never the value of a header."""
import http.client
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

from ops.traffic import collect

NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
ROOT = Path(__file__).resolve().parents[1] / "ops/nginx"
CHROME = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36"


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class LoadLogTest(unittest.TestCase):
    def test_only_dynamic_answers_reach_the_log_and_the_collector_reads_them(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "file.css").write_text("a{}")
            resource = (ROOT / "resources/06-traffic-load.conf").read_text().replace("/var/www/httpd-logs", tmp)
            self.assertIn(f"access_log {tmp}/hs-manacost.ru.load.log", resource)
            with socket.socket() as sock:
                sock.bind(("127.0.0.1", 0))
                port = sock.getsockname()[1]
            (root / "nginx.conf").write_text(f"""
daemon off; master_process off; error_log {root}/error.log; pid {root}/pid;
events {{ worker_connections 64; }}
http {{
    access_log off;
    include {ROOT}/traffic-load-http.conf;
    server {{ listen unix:{root}/php; return 200 ok; }}
    server {{
        listen 127.0.0.1:{port};
        root {root};
        {resource}
        location / {{ proxy_pass http://unix:{root}/php; }}
        location = /file.css {{ }}
    }}
}}
""")
            command = [NGINX, "-p", tmp, "-c", str(root / "nginx.conf")]
            check = subprocess.run([*command, "-t"], capture_output=True, text=True)
            self.assertEqual(check.returncode, 0, check.stderr)
            server = subprocess.Popen(command, stderr=subprocess.DEVNULL)
            try:
                full = {"User-Agent": CHROME, "Accept-Language": "ru-secret", "Sec-Fetch-Site": "none", "Sec-CH-UA": "brand"}
                for path, headers in (("/", full), ("/", {"User-Agent": CHROME}), ("/file.css", full)):
                    self.request(port, path, headers)
            finally:
                server.terminate()  # Stopping nginx flushes the buffered log.
                server.wait(timeout=5)
            text = (root / "hs-manacost.ru.load.log").read_text()
            now = time.time()
            with patch.object(collect, "LOGS", root):
                found = collect.dynamic(int(now) - 60, int(now) + 60)
        rows = [line.split("\t") for line in text.splitlines()]
        self.assertEqual([row[4] for row in rows], ["111", "000"])
        self.assertNotIn("secret", text)
        client = found["127.0.0.1", CHROME]
        self.assertEqual((client["count"], client["odd"]), (2, 1))

    @staticmethod
    def request(port, path, headers):
        deadline = time.monotonic() + 5
        while True:
            connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            try:
                connection.request("GET", path, headers=headers)
                connection.getresponse().read()
                return
            except ConnectionRefusedError:
                if time.monotonic() > deadline:
                    raise
                time.sleep(0.02)
            finally:
                connection.close()


if __name__ == "__main__":
    unittest.main()
