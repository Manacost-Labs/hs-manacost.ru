"""Run the real card picture cache in front of the real picture origin and a small folder."""
import http.client
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
CONF = Path(__file__).resolve().parents[1] / "ops/nginx/card-renders"
STAMP = "?v=0123456789ab"


class CardRendersTest(unittest.TestCase):
    def test_storage_is_asked_again_before_the_reader_gives_up(self):
        mount = (CONF / "hs-cards-renders-s3.service").read_text()
        silence, connect = (int(re.search(rf" --{flag} (\d+)s ", mount)[1]) for flag in ("timeout", "contimeout"))
        reader = int(re.search(r"proxy_read_timeout (\d+)s;", (CONF / "location-cache.inc").read_text())[1])
        # Reading the folder list again takes up to two seconds.
        self.assertLess(max(silence, connect) + 2, reader)

    @unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
    def test_what_is_kept_and_what_is_not(self):
        tmp = tempfile.TemporaryDirectory(prefix="hs-card-renders-")
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name)
        self.files, self.port = root / "files", self.free_port()
        origin = self.free_port()
        (root / "origin").mkdir()
        (root / "origin/nginx.conf").write_text(
            (CONF / "origin.conf").read_text()
            .replace("127.0.0.1:18197", f"127.0.0.1:{origin}")
            .replace("/srv/hs-cards/renders-s3/", f"{self.files}/"))
        front = {part: (CONF / f"{part}-cache.inc").read_text()
                 .replace("/var/cache/nginx/hs-renders/", f"{root}/")
                 .replace("/var/www/httpd-logs/", f"{root}/").replace("/var/log/nginx/", f"{root}/")
                 .replace("127.0.0.1:18197", f"127.0.0.1:{origin}") for part in ("http", "location")}
        (root / "front").mkdir()
        (root / "front/nginx.conf").write_text(f"""
            pid nginx.pid;
            events {{ worker_connections 64; }}
            http {{
                access_log off;
                {front["http"]}
                server {{ listen 127.0.0.1:{self.port}; {front["location"]} }}
            }}""")
        for part, port in (("origin", origin), ("front", self.port)):
            self.start(root / part, port)
        self.kinds_have_their_own_zone_and_outlive_the_storage(root)
        self.only_a_stamped_answer_is_kept()
        log = (root / "hs-render-timing.log").read_text()
        self.assertRegex(log, r"status=200 .* cache=HIT zone=hs_render_small skip=0 .* uri=/v1/renders/en/A_1/normal_512\.webp\n")

    def kinds_have_their_own_zone_and_outlive_the_storage(self, root):
        small = ["A_1/normal_256.webp", "A_1/normal_512.webp", "en/A_1/normal_512.webp"]
        large = ["A_1/normal.webp", "en/A_1/golden-0123456789abcdef.webm"]
        for path in small + large:
            self.write(path, path.encode())
            status, headers, body = self.get(path + STAMP)
            self.assertEqual((status, headers["X-Render-Cache"], body), (200, "MISS", path.encode()))
        shutil.rmtree(self.files)
        for path in small + large:
            status, headers, body = self.get(path + STAMP)
            self.assertEqual((status, headers["X-Render-Cache"], body), (200, "HIT", path.encode()), path)
            self.assertEqual(headers["Cache-Control"], "public, max-age=2592000, immutable")
            self.assertEqual(headers["Access-Control-Allow-Origin"], "*")
            self.assertEqual(headers["Content-Type"], "video/webm" if path.endswith("webm") else "image/webp")
        for zone, paths in (("small", small), ("large", large)):
            self.assertEqual(sum(p.is_file() for p in (root / zone).rglob("*")), len(paths), zone)

    def only_a_stamped_answer_is_kept(self):
        path = "B_2/normal_512.webp"
        self.assertEqual(self.get(path + STAMP)[0], 404)
        for query in ("", "?v=", "?v=0123", STAMP + "&x=1", STAMP + "0"):
            for picture in (b"old", b"new"):
                self.write(path, picture)
                status, headers, body = self.get(path + query)
                self.assertEqual((status, headers["X-Render-Cache"], body), (200, "BYPASS", picture), query)
        status, headers, body = self.get(path + STAMP, Range="bytes=0-1")
        self.assertEqual((status, headers["X-Render-Cache"], body), (206, "BYPASS", b"ne"))
        # The missing picture was not remembered, and another stamp is another picture.
        self.assertEqual(self.get(path + STAMP)[2], b"new")
        self.write(path, b"newest")
        self.assertEqual(self.get(path + STAMP)[2], b"new")
        self.assertEqual(self.get(path + "?v=ba9876543210")[2], b"newest")

    def write(self, path, picture):
        file = self.files / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(picture)

    def get(self, path, **headers):
        client = http.client.HTTPConnection("127.0.0.1", self.port, timeout=15)
        try:
            client.request("GET", f"/v1/renders/{path}", headers=headers)
            answer = client.getresponse()
            return answer.status, answer.headers, answer.read()
        finally:
            client.close()

    def start(self, folder, port):
        args = [NGINX, "-e", "stderr", "-p", f"{folder}/", "-c", str(folder / "nginx.conf")]
        check = subprocess.run([*args, "-t"], capture_output=True, text=True)
        self.assertEqual(check.returncode, 0, check.stderr)
        server = subprocess.Popen([*args, "-g", "daemon off;"], stderr=subprocess.DEVNULL)
        self.addCleanup(lambda: (server.terminate(), server.wait(timeout=10)))
        for _ in range(200):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                    return
            except OSError:
                if server.poll() is not None:
                    break
                time.sleep(0.02)
        self.fail(f"{folder.name} did not start")

    @staticmethod
    def free_port():
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            return sock.getsockname()[1]


if __name__ == "__main__":
    unittest.main()
