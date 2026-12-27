"""Run the real card picture chain in front of a small storage: cache, origin and signer."""
import hashlib
import http.client
import importlib.util
import json
import re
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from contextlib import suppress
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
CONF = ROOT / "ops/nginx/card-renders"
STAMP = "?v=0123456789ab"
KEY = {"access_key": "reader", "secret_key": "not-a-secret"}
TAG, CHANGED = '"tag"', "Sat, 26 Dec 2026 12:00:00 GMT"

spec = importlib.util.spec_from_file_location("card_render_sign", CONF / "sign.py")
sign = importlib.util.module_from_spec(spec)
spec.loader.exec_module(sign)


class Client(http.client.HTTPConnection):
    """Speaks to a socket file: a free port may be taken before nginx opens it."""

    def __init__(self, path):
        super().__init__("api.hs-manacost.ru", timeout=15)
        self.path = path

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX)
        self.sock.settimeout(self.timeout)
        self.sock.connect(self.path)


class Door(BaseHTTPRequestHandler):
    """One address of the storage. It checks the signature like S3 and may misbehave."""
    protocol_version = "HTTP/1.1"

    def do_GET(self):
        self.server.asked.append(dict(self.headers))
        name = self.path.removeprefix(sign.FOLDER)
        mood = self.server.moods.get(name, self.server.mood)
        picture = self.server.pictures.get(name)
        if mood in ("silent", "closed"):
            self.server.over.wait(30 if mood == "silent" else 0)
            self.close_connection = True
        elif isinstance(mood, int):
            self.answer(mood, b"<Error><Code>Trouble</Code></Error>", Location="https://example.org/")
        elif not self.signed():
            self.answer(403, b"<Error><Code>SignatureDoesNotMatch</Code></Error>")
        elif picture is None:
            self.answer(404, b"<Error><Code>NoSuchKey</Code></Error>")
        elif self.headers["If-None-Match"] == TAG or self.headers["If-Modified-Since"] == CHANGED:
            self.answer(304, b"")
        elif part := re.fullmatch(r"bytes=(\d+)-(\d+)", self.headers.get("Range", "")):
            start, end = map(int, part.groups())  # like S3 without a look at If-Range
            self.answer(206, picture[start:end + 1], **{"Content-Range": f"bytes {start}-{end}/{len(picture)}"})
        else:
            self.answer(200, picture, cut=mood == "cut")

    do_HEAD = do_GET

    def signed(self):
        moment = self.headers["X-Amz-Date"]
        signed_at = datetime.strptime(moment + "+0000", "%Y%m%dT%H%M%SZ%z").timestamp()
        return (self.headers["Host"] == sign.HOST and abs(time.time() - signed_at) < 60
                and self.headers["X-Amz-Content-Sha256"] == "UNSIGNED-PAYLOAD"
                and self.headers["Authorization"] == sign.signature(KEY, self.command, self.path, moment))

    def answer(self, status, body, cut=False, **headers):
        self.send_response(status)
        kind = "video/webm" if self.path.endswith("webm") else "image/webp"
        for name, value in {"Content-Type": "application/xml" if status >= 400 else kind, "ETag": TAG,
                            "Last-Modified": CHANGED, "Content-Length": len(body), "X-Amz-Request-Id": "tx1",
                            "X-Amz-Id-2": "tx1", "X-Amz-Version-Id": "1", "X-Amz-Meta-Mtime": "1", **headers}.items():
            self.send_header(name, str(value))
        self.end_headers()
        if self.command == "GET":
            self.wfile.write(body[:len(body) // 2] if cut else body)
        self.close_connection = self.close_connection or cut

    def log_message(self, *_):
        pass


class Storage(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self, certificate, shared):
        super().__init__(("127.0.0.1", 0), Door)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(certificate)
        context.sni_callback = lambda _, name, __: None if name == sign.HOST else ssl.ALERT_DESCRIPTION_UNRECOGNIZED_NAME
        self.socket = context.wrap_socket(self.socket, server_side=True, do_handshake_on_connect=False)
        self.mood = "good"
        self.pictures, self.moods, self.asked, self.over = shared
        threading.Thread(target=self.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True).start()

    def handle_error(self, *_):
        """A closed connection is a part of the tests."""


class SignerTest(unittest.TestCase):
    def test_the_signature_is_the_one_curl_makes(self):
        # curl 7.88.1 --aws-sigv4 aws:amz:eu-west-par:s3 made this one for the same key, name and moment.
        self.assertEqual(
            sign.signature(KEY, "GET", sign.FOLDER + "en/A_1/normal_512.webp", "20261226T134625Z"),
            "AWS4-HMAC-SHA256 Credential=reader/20261226/eu-west-par/s3/aws4_request, "
            "SignedHeaders=host;x-amz-content-sha256;x-amz-date, "
            "Signature=239141c14c033726107aa449ab7bb313e9d84aaf980af6995eb6f02d6fc72266")

    def test_all_tries_fit_into_the_time_of_the_reader(self):
        origin = (CONF / "origin.conf").read_text()
        silence, tries = (int(re.search(rf"{name} (\d+)", origin)[1])
                          for name in ("proxy_read_timeout", "proxy_next_upstream_tries"))
        reader = re.search(r"proxy_read_timeout (\d+)s;", (CONF / "location-cache.inc").read_text())
        self.assertGreater(tries, 1)
        self.assertLess(silence * tries, int(reader[1]))

    def test_the_signer_never_loses_its_socket(self):
        origin, service, door = ((CONF / name).read_text() for name in (
            "origin.conf", "hs-render-signer.service", "hs-render-signer.socket"))
        # Without this line systemd restarts the socket alone, and the next signer has none.
        self.assertIn("\nRequires=hs-render-signer.socket\n", service)
        self.assertIn(f"server unix:{re.search('ListenStream=(.+)', door)[1]} ", origin)


@unittest.skipUnless(Path(NGINX).is_file() and shutil.which("openssl"), "nginx or openssl is not installed")
class CardRendersTest(unittest.TestCase):
    def test_nginx_takes_the_file_as_it_is_installed(self):
        # The chain below has other addresses in it. Only this test sees the installed ones.
        with tempfile.TemporaryDirectory(prefix="hs-card-") as folder:
            self.check([NGINX, "-e", "stderr", "-p", f"{folder}/", "-c", str(CONF / "origin.conf")])

    def serve(self, keep="30d", trusted=None):
        """Start the whole chain on a temporary folder. The shared nginx keeps files open, so this one does too."""
        tmp = tempfile.TemporaryDirectory(prefix="hs-card-")
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        certificate = self.root / "storage.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256", "-nodes",
                        "-days", "2", "-subj", "/CN=storage", "-addext", f"subjectAltName=DNS:{sign.HOST}",
                        "-keyout", certificate, "-out", self.root / "storage.crt"], check=True, capture_output=True)
        with certificate.open("a") as both:
            both.write((self.root / "storage.crt").read_text())
        self.pictures, self.moods, self.asked, over = shared = {}, {}, [], threading.Event()
        self.doors = [Storage(certificate, shared) for _ in range(3)]
        for door in self.doors:
            self.addCleanup(lambda door=door: (door.shutdown(), door.server_close()))
        self.addCleanup(over.set)
        self.start_signer()
        front = {}
        for part in ("http", "location"):
            front[part] = (CONF / f"{part}-cache.inc").read_text()
            front[part] = front[part].replace("127.0.0.1:18197", f"unix:{self.root}/origin.sock")
            for folder in ("/var/cache/nginx/hs-renders/", "/var/www/httpd-logs/", "/var/log/nginx/"):
                front[part] = front[part].replace(folder, f"{self.root}/")
        self.assertIn("proxy_cache_valid 200 30d;", front["location"])
        back = (CONF / "origin.conf").read_text()
        for installed, here in (
                ("127.0.0.1:18197", f"unix:{self.root}/origin.sock"),
                (f"server {sign.HOST}:443 resolve max_fails=0;",
                 " ".join(f"server 127.0.0.1:{door.server_port} max_fails=0;" for door in self.doors)),
                ("/etc/ssl/certs/ca-certificates.crt", trusted or f"{self.root}/storage.crt"),
                ("/run/hs-render-signer.sock", f"{self.root}/signer.sock"),
                ("syslog:server=unix:/dev/log,nohostname", f"{self.root}/refused.log"),
                ("proxy_read_timeout 3s;", "proxy_read_timeout 1s;")):
            self.assertIn(installed, back)
            back = back.replace(installed, here)
        configs = {
            "origin": back,
            "front": f"""
                pid nginx.pid;
                events {{ worker_connections 64; }}
                http {{
                    access_log off;
                    open_file_cache max=100 inactive=60s;
                    open_file_cache_valid 120s;
                    {front["http"]}
                    server {{
                        listen unix:{self.root}/front.sock;
                        {front["location"].replace("proxy_cache_valid 200 30d;", f"proxy_cache_valid 200 {keep};")}
                    }}
                }}""",
        }
        for name, config in configs.items():
            (self.root / name).mkdir()
            (self.root / name / "nginx.conf").write_text(config)
            self.start(self.root / name)

    def start_signer(self):
        """Hand over the key and the open socket the way systemd does."""
        (self.root / "storage").write_text(json.dumps(KEY))
        with socket.socket(socket.AF_UNIX) as door:
            door.bind(f"{self.root}/signer.sock")
            door.listen(64)
            self.signer = subprocess.Popen([sys.executable, "-I", CONF / "sign.py"], stdin=door,
                                           env={"CREDENTIALS_DIRECTORY": str(self.root)})
        self.addCleanup(self.stop, self.signer)

    def test_every_kind_has_its_zone_and_outlives_the_storage(self):
        self.serve()
        small = ["A_1/normal_256.webp", "A_1/normal_512.webp", "en/A_1/normal_512.webp"]
        large = ["A_1/normal.webp", "en/A_1/golden-0123456789abcdef.webm"]
        for path in small + large:
            self.pictures[path] = path.encode()
            self.expect(path + STAMP, "MISS", path.encode())
        self.pictures.clear()
        for path in small + large:
            headers = self.expect(path + STAMP, "HIT", path.encode())
            self.assertEqual(headers["Cache-Control"], "public, max-age=2592000, immutable")
            self.assertEqual(headers["Access-Control-Allow-Origin"], "*")
            self.assertEqual(headers["Content-Type"], "video/webm" if path.endswith("webm") else "image/webp")
        for zone, paths in (("small", small), ("large", large)):
            self.assertEqual(sum(p.is_file() for p in (self.root / zone).rglob("*")), len(paths), zone)
        self.assertRegex((self.root / "hs-render-timing.log").read_text(),
                         r"(?m)^ts=\S+ status=200 .* cache=HIT zone=hs_render_small skip=0 bytes=22 length=22 "
                         r"uri=/v1/renders/en/A_1/normal_512\.webp$")

    def test_only_a_stamped_answer_is_kept(self):
        self.serve()
        path = "B_2/normal_512.webp"
        self.assertEqual(self.get(path + STAMP)[0], 404)
        for query, headers in (("", {}), ("?v=", {}), ("?v=0123", {}), (STAMP + "&x=1", {}), (STAMP + "0", {}),
                               (STAMP, {"Authorization": "Basic eDp4"})):
            for picture in (b"old", b"new"):
                self.pictures[path] = picture
                answer = self.expect(path + query, "BYPASS", picture, **headers)
            self.assertEqual("immutable" in answer["Cache-Control"], query == STAMP)
        status, headers, body = self.get(path + STAMP, Range="bytes=0-1")
        self.assertEqual((status, headers["X-Render-Cache"], body), (206, "BYPASS", b"ne"))
        # The rest of a new picture must not be glued to the beginning of the old one.
        status, _, body = self.get(path + STAMP, Range="bytes=2-2", **{"If-Range": '"old"'})
        self.assertEqual((status, body), (200, b"new"))
        # Nothing above was kept, not even the missing picture. Another stamp is another picture.
        self.expect(path + STAMP, "MISS", b"new")
        self.pictures[path] = b"newest"
        self.expect(path + STAMP, "HIT", b"new")
        self.expect(path + "?v=ba9876543210", "MISS", b"newest")

    def test_a_wrong_picture_is_gone_as_soon_as_its_file_is_deleted(self):
        self.serve()
        path = "C_3/normal_512.webp"
        self.pictures[path] = b"wrong"
        for state in ("MISS", "HIT", "HIT"):
            self.expect(path + STAMP, state, b"wrong")
        self.pictures[path] = b"right"
        key = hashlib.md5(f"/v1/renders/{path}{STAMP}".encode()).hexdigest()
        (self.root / "small" / key[-1] / key[-3:-1] / key).unlink()
        self.expect(path + STAMP, "MISS", b"right")

    def test_an_old_copy_is_renewed_without_waiting_and_survives_a_silent_storage(self):
        self.serve(keep="1s")
        path = "D_4/normal_512.webp"
        self.pictures[path] = b"before"
        self.expect(path + STAMP, "MISS", b"before")
        self.pictures[path] = b"after"
        time.sleep(2)
        self.expect(path + STAMP, "STALE", b"before")
        self.until(lambda: self.get(path + STAMP)[2] == b"after")
        self.moods[path] = "silent"
        time.sleep(2)
        self.expect(path + STAMP, "STALE", b"after")

    def test_a_silent_picture_does_not_stop_the_others(self):
        # In December 2026 one silent connection stopped every new picture of the site.
        self.serve()

        def wait(path):
            with suppress(OSError, http.client.HTTPException):
                self.get(path + STAMP)

        waiting = []
        for number in range(20):
            path = f"E_{number}/normal.webp"
            self.moods[path] = "silent"
            waiting.append(threading.Thread(target=wait, args=(path,), daemon=True))
            waiting[-1].start()
        self.until(lambda: len(self.asked) >= len(waiting))
        for number in range(6):
            path = f"F_{number}/normal.webp"
            self.pictures[path] = b"picture"
            self.expect(path + STAMP, "MISS", b"picture")
        self.assertTrue(all(reader.is_alive() for reader in waiting))

    def test_a_bad_address_of_the_storage_costs_no_picture(self):
        self.serve()
        for mood in (503, "silent", "closed"):
            for door in self.doors[:2]:
                door.mood = mood
                if mood == "closed":
                    door.shutdown()
                    door.server_close()
            for number in range(3):
                path = f"{mood}_{number}/normal.webp"
                self.pictures[path] = path.encode()
                self.expect(path + STAMP, "MISS", path.encode())

    def test_a_cut_picture_is_never_kept(self):
        self.serve()
        path, picture = "G_7/normal.webp", b"picture" * 50_000
        self.pictures[path] = picture
        for door in self.doors:
            door.mood = "cut"
        with self.assertRaises(http.client.HTTPException):  # half of a picture or nothing at all
            self.get(path + STAMP)
        for door in self.doors:
            door.mood = "good"
        self.expect(path + STAMP, "MISS", picture)
        self.expect(path + STAMP, "HIT", picture)

    def test_the_storage_learns_nothing_about_the_reader(self):
        self.serve()
        path = "H_8/normal.webp"
        self.pictures[path] = b"picture"
        answer = self.expect(path, "BYPASS", b"picture", body=b"a=b", Cookie="a=b", Authorization="Basic eDp4",
                             Referer="https://hs-manacost.ru/", **{"User-Agent": "reader", "X-Forwarded-For": "192.0.2.1"})
        self.assertEqual({name.lower() for name in self.asked.pop()},
                         {"host", "authorization", "x-amz-date", "x-amz-content-sha256"})
        self.assertEqual([name for name in answer if name.lower().startswith("x-amz")], [])

    def test_the_reader_hears_nothing_from_the_storage_but_pictures(self):
        self.serve()
        path = "J_10/normal.webp"
        self.pictures[path] = b"picture"
        # A redirect, a lost key or a busy storage is our own trouble. Nobody may remember it.
        ours = dict.fromkeys((*range(300, 304), 307, 308, 400, 401, 403, *range(409, 413), 429, *range(500, 504)), 502)
        for said, heard in {404: 404, 416: 416, **ours}.items():
            self.moods[path] = said
            status, headers, body = self.get(path + STAMP)
            self.assertEqual((status, headers["Location"], headers["Cache-Control"], b"Trouble" in body),
                             (heard, None, None, False), said)
        # What the storage said is only in the journal.
        for said in ("403", "503, 503, 503"):
            self.until(lambda said=said: f"refused: {said} /v1/renders/{path}\n" in (self.root / "refused.log").read_text())
        self.moods.clear()
        for known in ({"If-None-Match": TAG}, {"If-Modified-Since": CHANGED}):
            self.assertEqual(self.get(path, door="origin", **known)[0], 304)
        status, headers, body = self.get(path, method="HEAD", door="origin")
        self.assertEqual((status, headers["Content-Length"], body), (200, "7", b""))
        self.stop(self.signer)
        self.assertEqual(self.get(path)[0], 502)

    def test_a_stranger_in_place_of_the_storage_gets_no_request(self):
        self.serve(trusted="/etc/ssl/certs/ca-certificates.crt")
        self.pictures["I_9/normal.webp"] = b"picture"
        self.assertEqual(self.get("I_9/normal.webp")[0], 502)
        self.assertEqual(self.asked, [])

    def test_only_reading_of_card_pictures_is_signed(self):
        self.serve()
        # Whoever comes and says nothing must not hold up the others.
        mute = socket.socket(socket.AF_UNIX)
        self.addCleanup(mute.close)
        mute.connect(f"{self.root}/signer.sock")
        for asked, signed in (("/GET/A_1/normal.webp", True), ("/HEAD/en/A_1/golden-0a.webm", True),
                              ("/PUT/A_1/normal.webp", False), ("/DELETE/A_1/normal.webp", False),
                              ("/GET/../normal.webp", False), ("/GET/en/../../backup/normal.webp", False),
                              ("/GET/A_1/", False), ("/GET/A_1/height.txt", False), ("/GET/A_1/a.webp?acl", False)):
            with socket.socket(socket.AF_UNIX) as link:
                link.settimeout(10)
                link.connect(f"{self.root}/signer.sock")
                link.sendall(f"GET {asked} HTTP/1.0\r\n\r\n".encode())
                answer = link.makefile("rb").read()
            self.assertEqual((b" 204 " in answer.split(b"\r\n")[0], b"Signature=" in answer), (signed, signed), asked)
        for address in ("../normal.webp", "A_1/height.txt", "A_1/", "a/b/A_1/normal.webp"):
            self.assertEqual(self.get(address)[0], 404, address)
        self.assertEqual(self.get("A_1/normal.webp", method="POST")[0], 405)
        self.assertEqual(self.asked, [])

    def expect(self, address, state, picture, **headers):
        status, answer, body = self.get(address, **headers)
        self.assertEqual((status, answer["X-Render-Cache"], body), (200, state, picture), address)
        return answer

    def get(self, address, method="GET", door="front", body=None, **headers):
        client = Client(f"{self.root}/{door}.sock")
        try:
            client.request(method, f"/v1/renders/{address}", body, headers)
            answer = client.getresponse()
            return answer.status, answer.headers, answer.read()
        finally:
            client.close()

    def start(self, folder):
        args = [NGINX, "-e", "stderr", "-p", f"{folder}/", "-c", str(folder / "nginx.conf")]
        self.check(args)
        self.addCleanup(self.stop, subprocess.Popen([*args, "-g", "daemon off;"], stderr=subprocess.DEVNULL))
        # It writes its number there as soon as it can be asked.
        self.until(lambda: (folder / "nginx.pid").stat().st_size)

    def check(self, args):
        done = subprocess.run([*args, "-t"], check=False, capture_output=True, text=True)
        self.assertEqual(done.returncode, 0, done.stderr)

    def stop(self, process):
        process.terminate()
        process.wait(timeout=10)

    def until(self, done):
        for _ in range(500):
            if done():
                return
            time.sleep(0.02)
        self.fail("waited 10 s in vain")


if __name__ == "__main__":
    unittest.main()
