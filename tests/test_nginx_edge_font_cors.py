"""Exercise the edge font header policy with both fresh and cached upstream responses."""

import http.client
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest


NGINX = shutil.which('nginx') or '/usr/sbin/nginx'
SNIPPET = Path(__file__).resolve().parents[1] / 'ops/nginx/edge-font-cors.conf'


@unittest.skipUnless(Path(NGINX).is_file(), 'nginx is not installed')
class EdgeFontCorsTest(unittest.TestCase):
    def test_exactly_one_cors_header_on_miss_and_hit(self):
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        with tempfile.TemporaryDirectory(prefix='manacost-edge-font-cors-') as name:
            folder = Path(name)
            config = folder / 'nginx.conf'
            config.write_text(f'''
                daemon off;
                master_process off;
                pid {folder}/nginx.pid;
                error_log {folder}/error.log;
                events {{ worker_connections 32; }}
                http {{
                    access_log off;
                    proxy_cache_path {folder}/cache keys_zone=fonts:1m use_temp_path=off;
                    server {{
                        listen unix:{folder}/origin.sock;
                        location / {{
                            default_type font/woff2;
                            add_header Access-Control-Allow-Origin "*" always;
                            return 200 'font fixture';
                        }}
                    }}
                    server {{
                        listen 127.0.0.1:{port};
                        location ~* \\.(?:woff2?|ttf|otf|eot)$ {{
                            proxy_pass http://unix:{folder}/origin.sock;
                            proxy_cache fonts;
                            proxy_cache_valid 200 1m;
                            include "{SNIPPET}";
                            add_header Cache-Control "public, max-age=31536000, immutable" always;
                            add_header Access-Control-Allow-Origin "*" always;
                            add_header X-Proxy-Cache $upstream_cache_status always;
                        }}
                    }}
                }}
            ''')
            args = [NGINX, '-c', str(config), '-p', name]
            subprocess.run([*args, '-t'], check=True, capture_output=True, text=True)
            server = subprocess.Popen(args, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                for _ in range(50):
                    try:
                        with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                            break
                    except OSError:
                        if server.poll() is not None:
                            break
                        time.sleep(0.02)
                for cache in ('MISS', 'HIT'):
                    with self.subTest(cache=cache):
                        client = http.client.HTTPConnection('127.0.0.1', port, timeout=3)
                        try:
                            client.request('GET', '/fixture.woff2', headers={'Origin': 'https://hs-manacost.ru'})
                            try:
                                response = client.getresponse()
                            except OSError as error:
                                self.fail(f'{error}: {(folder / "error.log").read_text()}')
                            self.assertEqual(response.status, 200)
                            self.assertEqual(response.read(), b'font fixture')
                            self.assertEqual(response.headers.get_all('Access-Control-Allow-Origin'), ['*'])
                            self.assertEqual(response.getheader('X-Proxy-Cache'), cache)
                            self.assertIn('immutable', response.getheader('Cache-Control', ''))
                        finally:
                            client.close()
            finally:
                if server.poll() is None:
                    server.terminate()
                    server.wait(timeout=3)
