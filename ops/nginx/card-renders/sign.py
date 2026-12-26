"""Sign requests for card pictures, so that nginx can read them straight from the storage.

nginx names a picture and gets back the headers of a signed S3 request. The secret key stays in
this process, which has no network. It signs only reading and only card pictures.
"""

import hashlib
import hmac
import json
import os
import re
import socket
import socketserver
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler
from pathlib import Path

HOST = "s3.eu-west-par.io.cloud.ovh.net"
REGION = "eu-west-par"
FOLDER = "/hs-media-ns3010276-par/api.hs-manacost.ru/renders/"
# As in origin.conf. None of these characters needs escaping in a signed address.
ASKED = re.compile(r"/(GET|HEAD)/((?:[a-z0-9]+/)?[A-Za-z0-9_]+/[a-z0-9_-]+\.web[pm])")


def signature(key, method, path, moment):
    """AWS Signature Version 4 of a request without a body. origin.conf sends the same headers."""
    day = moment[:8]
    headers = {
        "host": HOST,
        "x-amz-content-sha256": "UNSIGNED-PAYLOAD",
        "x-amz-date": moment,
    }
    names = ";".join(headers)
    lines = "".join(f"{name}:{value}\n" for name, value in headers.items())
    request = f"{method}\n{path}\n\n{lines}\n{names}\nUNSIGNED-PAYLOAD"
    scope = f"{day}/{REGION}/s3/aws4_request"
    text = f"AWS4-HMAC-SHA256\n{moment}\n{scope}\n{hashlib.sha256(request.encode()).hexdigest()}"
    secret = f"AWS4{key['secret_key']}".encode()
    for part in (day, REGION, "s3", "aws4_request"):
        secret = hmac.digest(secret, part.encode(), "sha256")
    signed = hmac.digest(secret, text.encode(), "sha256").hex()
    return (
        f"AWS4-HMAC-SHA256 Credential={key['access_key']}/{scope}, "
        f"SignedHeaders={names}, Signature={signed}"
    )


class Signer(BaseHTTPRequestHandler):
    def do_GET(self):
        asked = ASKED.fullmatch(self.path)
        if not asked:
            self.send_error(403)
            return
        method, picture = asked.groups()
        moment = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        self.send_response(204)
        self.send_header(
            "X-Signature", signature(self.server.key, method, FOLDER + picture, moment)
        )
        self.send_header("X-Signed-At", moment)
        self.end_headers()

    def log_message(self, *_):
        """nginx logs every failure, and there is nothing to say about the rest."""


class Server(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True

    def __init__(self, key):
        super().__init__(None, Signer, bind_and_activate=False)
        self.socket.close()
        # systemd opened this one, see hs-render-signer.socket.
        self.socket = socket.socket(fileno=0)
        self.key = key


if __name__ == "__main__":
    credentials = Path(os.environ["CREDENTIALS_DIRECTORY"]) / "storage"
    Server(json.loads(credentials.read_text())).serve_forever()
