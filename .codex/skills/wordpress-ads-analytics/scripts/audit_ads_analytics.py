#!/usr/bin/env python3
"""Passively inspect banner and Plausible markup without sending events."""

from __future__ import annotations

import argparse
import json
import sys
from html.parser import HTMLParser
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "hs-manacost-project/scripts"))
from hs_passive_html import fetch, parse_target
sys.path.pop(0)



PLAYEROK_BANNER = "/site-media/primary-mark/"
PLAYEROK_TARGET = "https://bit.ly/hsmanacostru1811"
# HS_Ad_Slots_Partners::BUILTIN_IDS['header_1'] points to the same campaign.
PLAYEROK_COUNTER = "/ad-go/1000000001/"
OBSOLETE_BANNER = "/wp-content/uploads/2026/03/heartstone_sajt.png.webp"


class MeasurementParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.trackers: list[dict[str, str]] = []
        self.images: list[tuple[str, str]] = []
        self.href = ""
        self.umami = 0

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        # Like a browser, keep the first occurrence of a duplicate attribute.
        values = {name.lower(): value or "" for name, value in reversed(attrs)}
        if tag == "script" and urlsplit(values.get("src", "")).path == "/mcv/script.js":
            self.umami += 1
        elif tag.lower() == "script" and ("plausible" in values.get("src", "") or values.get("data-domain")):
            self.trackers.append(values)
        elif tag.lower() == "img" and values.get("src"):
            self.images.append((values["src"], self.href))
        elif tag == "a":
            self.href = values.get("href", "")

    def handle_endtag(self, tag: str) -> None:
        if tag == "a":
            self.href = ""


def expected_urls(value: str, page_url: str) -> set[str]:
    """Accept an exact HTTPS URL or the two same-origin forms of a root path."""
    if not value or "\\" in value or "#" in value or any(c.isspace() or not c.isprintable() for c in value):
        raise ValueError("invalid banner or target URL")
    if value.startswith("/") and not value.startswith("//"):
        page = urlsplit(page_url)
        return {value, f"{page.scheme}://{page.netloc}{value}"}
    url = urlsplit(value)
    if url.scheme != "https" or not url.hostname or url.netloc.lower() != url.hostname:
        raise ValueError("expected an HTTPS URL without credentials or port, or a root-relative path")
    return {value}


def is_obsolete(src: str, forbidden: str) -> bool:
    # Obsolete artwork must also be caught on a mirror or CDN with a cache buster.
    try:
        if forbidden.startswith("/"):
            src = urlsplit(src)._replace(scheme="", netloc="").geturl()
    except ValueError:
        return False
    return src == forbidden or src.partition("?")[0].partition("#")[0] == forbidden


def audit(
    role: str,
    requested_url: str,
    expected_banner: str = PLAYEROK_BANNER,
    forbidden_banner: str = OBSOLETE_BANNER,
    timeout: float = 15.0,
    expected_target: str | None = None,
) -> dict[str, Any]:
    banners = expected_urls(expected_banner, requested_url)
    targets = expected_urls(PLAYEROK_TARGET if expected_target is None else expected_target, requested_url)
    if expected_target is None and expected_banner == PLAYEROK_BANNER:
        targets.update(expected_urls(PLAYEROK_COUNTER, requested_url))
    if forbidden_banner:
        expected_urls(forbidden_banner, requested_url)
    status, final_url, headers, body = fetch(requested_url, timeout)
    parser = MeasurementParser()
    parser.feed(body)
    errors: list[str] = []

    if status != 200:
        errors.append(f"unexpected HTTP status {status}")
    links = [href for src, href in parser.images if src in banners]
    playerok_links = [href for href in links if href in targets]
    if len(links) != 1:
        errors.append(f"expected one banner, found {len(links)}: {expected_banner}")
    elif not playerok_links:
        errors.append("banner target is missing or does not match the expected campaign")
    if forbidden_banner and any(is_obsolete(src, forbidden_banner) for src, _ in parser.images):
        errors.append(f"obsolete banner is present: {forbidden_banner}")

    if parser.umami > (1 if role == "primary" else 0):
        errors.append("unexpected Umami tracker count for this host")
    if role in {"ci", "staging"}:
        if parser.trackers:
            errors.append("isolated CI must not load a live Plausible tracker")
    else:
        if len(parser.trackers) != 1:
            errors.append(f"expected one Plausible tracker, found {len(parser.trackers)}")
        elif parser.trackers[0].get("data-domain") != "hs-manacost.ru":
            errors.append("Plausible data-domain must remain hs-manacost.ru")

    return {
        "role": role,
        "requested_url": requested_url,
        "final_url": final_url,
        "status": status,
        "cache": {
            name: headers.get(name, "")
            for name in ("Age", "Cache-Control", "CF-Cache-Status", "X-Cache", "X-Proxy-Region")
            if headers.get(name)
        },
        "umami_count": parser.umami,
        "tracker_count": len(parser.trackers),
        "playerok_links": playerok_links,
        "errors": errors,
        "warnings": [],
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--target", action="append", required=True, type=parse_target)
    parser.add_argument("--expected-banner", default=PLAYEROK_BANNER)
    parser.add_argument("--expected-target", help="Exact campaign href, replacing both built-in targets")
    parser.add_argument("--forbidden-banner", default=OBSOLETE_BANNER)
    parser.add_argument("--timeout", type=float, default=15.0)
    args = parser.parse_args()
    try:
        results = [
            audit(role, url, args.expected_banner, args.forbidden_banner, args.timeout, args.expected_target)
            for role, url in args.target
        ]
    except Exception as error:  # Network failures must be reported as audit failures.
        print(json.dumps({"ok": False, "error": str(error)}, ensure_ascii=False, indent=2))
        return 1
    ok = all(not result["errors"] for result in results)
    print(json.dumps({"ok": ok, "results": results}, ensure_ascii=False, indent=2))
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
