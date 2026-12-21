"""Shared target and transport policy for the two project HTML audits."""

import argparse
import math
import posixpath
from urllib.parse import unquote, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

ORIGINS = {"primary": "hs-manacost.ru", "mirror": "hs-manacost.com"}
MAX_HTML_BYTES = 5_000_000


def parse_target(value: str) -> tuple[str, str]:
    role, separator, url = value.partition("=")
    try:
        target = urlsplit(url)
        port = target.port
    except ValueError as exc:
        raise argparse.ArgumentTypeError("invalid host or port") from exc
    if role in ORIGINS:
        valid = target.scheme == "https" and target.netloc.lower() == ORIGINS[role]
    else:
        valid = (
            role in {"ci", "staging"} and target.scheme in {"http", "https"}
            and target.hostname in {"127.0.0.1", "::1", "localhost"}
            and target.username is None and port != 0
        )
    path = posixpath.normpath(unquote(target.path)).strip("/").lower()
    if not separator or not valid or target.query or target.fragment or "\\" in url or any(
        c.isspace() or not c.isprintable() for c in url
    ):
        raise argparse.ArgumentTypeError("expected a clean primary/mirror HTTPS URL or loopback CI page")
    if path.split("/")[0] in {"ad-go", "reklama-otchet", "views", "mca", "mcv", "wp-admin", "wp-cron.php", "wp-login.php"}:
        raise argparse.ArgumentTypeError("use a public HTML page, never a private report, action, click or tracker")
    return role, url


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fetch(url: str, timeout: float) -> tuple[int, str, dict[str, str], str]:
    if not math.isfinite(timeout) or timeout <= 0:
        raise ValueError("timeout must be positive and finite")
    request = Request(url, headers={"User-Agent": "hs-manacost-html-audit/1.0"})
    with build_opener(NoRedirect).open(request, timeout=timeout) as response:
        body = response.read(MAX_HTML_BYTES + 1)
        if len(body) > MAX_HTML_BYTES:
            raise ValueError("HTML too large for a complete audit")
        headers = dict(response.headers.items())
        headers["X-Robots-Tag"] = "\n".join(response.headers.get_all("X-Robots-Tag", []))
        return response.status, response.geturl(), headers, body.decode("utf-8", errors="replace")
