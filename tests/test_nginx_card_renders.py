"""Run the real card picture cache in front of the real picture origin and a small folder."""
import hashlib
import http.client
import os
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NGINX = shutil.which("nginx") or "/usr/sbin/nginx"
RCLONE = shutil.which("rclone", path=f"/opt/wordpress-s3/bin:{os.environ.get('PATH', os.defpath)}")
CONF = ROOT / "ops/nginx/card-renders"
STAMP = "?v=0123456789ab"


class MountTest(unittest.TestCase):
    def test_waiting_times_fit_each_other(self):
        mount = (CONF / "hs-cards-renders-s3.service").read_text()
        silence, connect, folders, attributes = (
            int(re.search(rf" --{flag} (\d+)s ", mount)[1])
            for flag in ("timeout", "contimeout", "dir-cache-time", "attr-timeout"))
        reader = int(re.search(r"proxy_read_timeout (\d+)s;", (CONF / "location-cache.inc").read_text())[1])
        settle = int(re.search(r"(?m)^SETTLE = (\d+)$", (ROOT / "ops/card-render/release.py").read_text())[1])
        # The storage is asked again, and its folders are read again, before the reader gives up.
        self.assertLess(max(silence, connect) + 2, reader)
        # A new stamp is published only when the server cannot see the previous picture any more.
        self.assertLess(folders + attributes, settle)

    def test_one_page_or_one_search_does_not_stop_the_rest(self):
        # One worker waits for one picture. A search over the disk asks the storage for every folder.
        workers = re.search(r"(?m)^worker_processes (\d+);", (CONF / "origin.conf").read_text())
        self.assertGreaterEqual(int(workers[1]), 32)
        self.assertIn(" --dir-perms 0711 ", (CONF / "hs-cards-renders-s3.service").read_text())

    def test_the_settings_that_ci_cannot_try(self):
        # CI has no rclone, so the next test is skipped there.
        unit = (CONF / "hs-cards-renders-s3.service").read_text()
        for setting in (" --vfs-cache-mode off ", "\nExecStartPre=-/bin/fusermount -uz ", "\nRestart=always\n"):
            self.assertIn(setting, unit)

    @unittest.skipUnless(RCLONE and shutil.which("fusermount"), "rclone or FUSE is not installed")
    def test_the_mount_keeps_no_files_and_returns_after_a_crash(self):
        tmp = tempfile.TemporaryDirectory(prefix="hs-card-mount-")
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name)
        stored, mounted = (root / folder / "A_1/normal_512.webp" for folder in ("storage", "renders-s3"))
        stored.parent.mkdir(parents=True)
        stored.write_bytes(os.urandom(300_000))
        mount = self.mount(root)
        self.assertEqual(mounted.read_bytes(), stored.read_bytes())
        # Other services keep the system disk busy for seconds. Pictures must not wait for it.
        self.assertEqual([file for file in (root / "disk").rglob("*") if file.is_file()], [])
        # Everybody may read a picture by its name, but not walk through all the folders.
        if os.geteuid():
            self.assertRaises(PermissionError, os.listdir, root / "renders-s3")
        mount.kill()
        mount.wait(timeout=10)
        time.sleep(1.5)  # The kernel remembers the folder for 1 s, systemd waits longer.
        self.mount(root)
        self.assertEqual(mounted.read_bytes(), stored.read_bytes())

    def mount(self, root):
        """Run the commands of the unit on a small folder instead of the storage."""
        unit = (CONF / "hs-cards-renders-s3.service").read_text()
        for installed, here in (("/usr/local/sbin/wordpress-s3-rclone", RCLONE), (" --allow-other ", " "),
                                ("ovh:hs-media-ns3010276-par/api.hs-manacost.ru/renders", f"{root}/storage"),
                                ("/srv/hs-cards/", f"{root}/"), ("/var/cache/", f"{root}/disk/")):
            unit = unit.replace(installed, here)
        self.assertNotIn("/srv/", unit, "the test must not touch the real mount")
        commands = re.findall(r"(?m)^Exec(StartPre|Start|Stop)=(-?)(.+)$", unit)
        for _, may_fail, command in (row for row in commands if row[0] == "StartPre"):
            step = subprocess.run(command.split(), capture_output=True, text=True)
            self.assertTrue(may_fail or step.returncode == 0, step.stderr)
        start, stop = (next(row[2].split() for row in commands if row[0] == name) for name in ("Start", "Stop"))
        mount = subprocess.Popen(start, env={"PATH": os.defpath, "HOME": f"{root}/disk"},
                                 stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(self.clean_up, mount, stop, f"{root}/renders-s3")
        for _ in range(600):
            if os.path.ismount(root / "renders-s3"):
                return mount
            if mount.poll() is not None:
                break
            time.sleep(0.05)
        self.fail("the mount did not start")

    @staticmethod
    def clean_up(mount, stop, folder):
        """Leave nothing behind, even if rclone was too slow or the stop command is wrong."""
        subprocess.run(stop, capture_output=True)
        mount.kill()
        mount.wait(timeout=10)
        subprocess.run(["fusermount", "-uz", folder], capture_output=True)


@unittest.skipUnless(Path(NGINX).is_file(), "nginx is not installed")
class CardRendersTest(unittest.TestCase):
    def serve(self, keep="30d"):
        """Start both servers on a temporary folder. The shared nginx keeps files open, so this one does too."""
        tmp = tempfile.TemporaryDirectory(prefix="hs-card-renders-")
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.files, self.port, origin = self.root / "files", self.free_port(), self.free_port()
        front = {}
        for part in ("http", "location"):
            front[part] = (CONF / f"{part}-cache.inc").read_text().replace("127.0.0.1:18197", f"127.0.0.1:{origin}")
            for folder in ("/var/cache/nginx/hs-renders/", "/var/www/httpd-logs/", "/var/log/nginx/"):
                front[part] = front[part].replace(folder, f"{self.root}/")
        self.assertIn("proxy_cache_valid 200 30d;", front["location"])
        configs = {
            "origin": (CONF / "origin.conf").read_text()
            .replace("127.0.0.1:18197", f"127.0.0.1:{origin}").replace("/srv/hs-cards/renders-s3/", f"{self.files}/"),
            "front": f"""
                pid nginx.pid;
                events {{ worker_connections 64; }}
                http {{
                    access_log off;
                    open_file_cache max=100 inactive=60s;
                    open_file_cache_valid 120s;
                    {front["http"]}
                    server {{
                        listen 127.0.0.1:{self.port};
                        {front["location"].replace("proxy_cache_valid 200 30d;", f"proxy_cache_valid 200 {keep};")}
                    }}
                }}""",
        }
        for name, port in (("origin", origin), ("front", self.port)):
            (self.root / name).mkdir()
            (self.root / name / "nginx.conf").write_text(configs[name])
            setattr(self, name, self.start(self.root / name, port))

    def test_every_kind_has_its_zone_and_outlives_the_storage(self):
        self.serve()
        small = ["A_1/normal_256.webp", "A_1/normal_512.webp", "en/A_1/normal_512.webp"]
        large = ["A_1/normal.webp", "en/A_1/golden-0123456789abcdef.webm"]
        for path in small + large:
            self.write(path, path.encode())
            self.expect(path + STAMP, "MISS", path.encode())
        shutil.rmtree(self.files)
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
                self.write(path, picture)
                answer = self.expect(path + query, "BYPASS", picture, **headers)
            self.assertEqual("immutable" in answer["Cache-Control"], query == STAMP)
        status, headers, body = self.get(path + STAMP, Range="bytes=0-1")
        self.assertEqual((status, headers["X-Render-Cache"], body), (206, "BYPASS", b"ne"))
        # Nothing above was kept, not even the missing picture. Another stamp is another picture.
        self.expect(path + STAMP, "MISS", b"new")
        self.write(path, b"newest")
        self.expect(path + STAMP, "HIT", b"new")
        self.expect(path + "?v=ba9876543210", "MISS", b"newest")

    def test_a_wrong_picture_is_gone_as_soon_as_its_file_is_deleted(self):
        self.serve()
        path = "C_3/normal_512.webp"
        self.write(path, b"wrong")
        for state in ("MISS", "HIT", "HIT"):
            self.expect(path + STAMP, state, b"wrong")
        self.write(path, b"right")
        key = hashlib.md5(f"/v1/renders/{path}{STAMP}".encode()).hexdigest()
        (self.root / "small" / key[-1] / key[-3:-1] / key).unlink()
        self.expect(path + STAMP, "MISS", b"right")

    def test_an_old_copy_is_renewed_without_waiting_and_survives_a_silent_storage(self):
        self.serve(keep="1s")
        path = "D_4/normal_512.webp"
        self.write(path, b"before")
        self.expect(path + STAMP, "MISS", b"before")
        self.write(path, b"after")
        time.sleep(2)
        self.expect(path + STAMP, "STALE", b"before")
        for _ in range(100):
            if self.get(path + STAMP)[2] == b"after":
                break
            time.sleep(0.05)
        else:
            self.fail("the copy was not renewed")
        self.origin.terminate()
        self.origin.wait(timeout=10)
        time.sleep(2)
        self.expect(path + STAMP, "STALE", b"after")

    def write(self, path, picture):
        """Replace the picture the way the storage does: at once and as a new file."""
        file = self.files / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.with_suffix(".new").write_bytes(picture)
        file.with_suffix(".new").replace(file)

    def expect(self, address, state, picture, **headers):
        status, answer, body = self.get(address, **headers)
        self.assertEqual((status, answer["X-Render-Cache"], body), (200, state, picture), address)
        return answer

    def get(self, address, **headers):
        client = http.client.HTTPConnection("127.0.0.1", self.port, timeout=15)
        try:
            client.request("GET", f"/v1/renders/{address}", headers=headers)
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
                    return server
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
