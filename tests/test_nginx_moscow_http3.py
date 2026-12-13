"""Check the Moscow vhost changes independently of the host's private files."""

from pathlib import Path
import subprocess
import tempfile
import unittest


NGINX = Path(__file__).resolve().parents[1] / "ops/nginx"
STAGING = "test.hs-manacost.ru"
NAMES = {
    STAGING: STAGING,
    "hs-manacost.ru": "hs-manacost.ru www.hs-manacost.ru direct.hs-manacost.ru",
    "hs-manacost.com": "hs-manacost.com www.hs-manacost.com",
}
HTML = (
    "        proxy_cache_valid 404 1m;\n"
    "        proxy_cache_bypass $koloda_skip_cache;\n"
    "        proxy_no_cache $koloda_skip_cache $upstream_http_set_cookie;\n"
)


def vhost(host):
    staging = host == STAGING
    tls = "ssl http2" if staging else "ssl"
    http2 = "" if staging else "    http2 on;\n"
    policy = '    auth_basic "Manacost staging";\n' if staging else ""
    return (
        "server {\n    listen 80;\n    location / { return 301 https://$host; }\n}\n"
        "server {\n"
        f"    listen 443 {tls};\n    listen [::]:443 {tls};\n"
        f"{http2}    server_name {NAMES[host]};\n{policy}"
        "    location / {\n"
        f"{HTML}"
        "        add_header X-Proxy-Region ru-moscow always;\n"
        "        add_header X-Proxy-Cache $upstream_cache_status always;\n"
        "    }\n}\n"
    )


class MoscowHttp3Test(unittest.TestCase):
    def test_listener_precedes_discovery_and_each_phase_is_reversible(self):
        with tempfile.TemporaryDirectory() as work:
            folder = Path(work)
            paths = {host: folder / f"{host}.conf" for host in NAMES}
            for host, path in paths.items():
                path.write_text(vhost(host))

            def apply(name, reverse=False):
                patch = NGINX / f"moscow-http3{name}.patch"
                self.assertTrue(patch.is_file(), patch.name)
                subprocess.run(
                    ["patch", "-p1", "--batch", "-F0", "-R" if reverse else "--forward"],
                    input=patch.read_bytes(), cwd=folder, capture_output=True, check=True,
                )
                return {host: path.read_text() for host, path in paths.items()}

            listeners = apply("")
            for host in NAMES:
                expected = vhost(host).replace(
                    "    server_name ", "    listen 443 quic;\n    http3 on;\n    server_name "
                )
                self.assertEqual(listeners[host], expected)

            advertised = apply("-advertise")
            self.assertEqual(advertised[STAGING], listeners[STAGING])
            for host in ("hs-manacost.ru", "hs-manacost.com"):
                expected = listeners[host].replace(
                    HTML, HTML + """        add_header Alt-Svc 'h3=":443"; ma=60';\n"""
                )
                self.assertEqual(advertised[host], expected)

            self.assertEqual(apply("-advertise", reverse=True), listeners)
            self.assertEqual(apply("", reverse=True), {host: vhost(host) for host in NAMES})
