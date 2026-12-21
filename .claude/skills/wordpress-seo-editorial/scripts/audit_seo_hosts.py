#!/usr/bin/env python3
"""Passively audit rendered SEO host invariants without mutating WordPress."""

from __future__ import annotations

import argparse
import json
import re
import sys
from html.parser import HTMLParser
from pathlib import Path
from typing import Any
from urllib.parse import quote, urlsplit

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "hs-manacost-project/scripts"))
from hs_passive_html import fetch, parse_target
sys.path.pop(0)



PRIMARY_HOST = "hs-manacost.ru"


SOCIAL_PROPERTIES = {"og:title", "og:url", "og:image"}
TITLE_SEPARATORS = {"-", "|", "–", "—", "»", "·", "•", "/"}


class SeoParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.canonicals: list[str] = []
        self.robots: list[str] = []
        self.titles: list[str] = []
        self.schemas: list[str] = []
        self.social: dict[str, str] = {}
        self.images = 0
        self.images_without_alt = 0
        self._title = False
        self._schema = False

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = {name.lower(): value or "" for name, value in reversed(attrs)}
        if tag.lower() == "link" and "canonical" in values.get("rel", "").lower().split():
            self.canonicals.append(values.get("href", ""))
        elif tag.lower() == "meta" and values.get("name", "").lower() in {"robots", "googlebot"}:
            self.robots.append(values.get("content", ""))
        elif tag.lower() == "meta" and values.get("property", "").lower() in SOCIAL_PROPERTIES:
            self.social.setdefault(values["property"].lower(), values.get("content", ""))
        elif tag.lower() == "title":
            self._title = True
            self.titles.append("")
        elif tag.lower() == "script" and values.get("type", "").lower() == "application/ld+json":
            self._schema = True
            self.schemas.append("")
        elif tag.lower() == "img":
            self.images += 1
            if "alt" not in values:
                self.images_without_alt += 1

    def handle_endtag(self, tag: str) -> None:
        if tag.lower() == "title":
            self._title = False
        elif tag.lower() == "script":
            self._schema = False

    def handle_data(self, data: str) -> None:
        if self._title and self.titles:
            self.titles[-1] += data
        if self._schema and self.schemas:
            self.schemas[-1] += data


def normalized_path(path: str) -> str:
    # Preserve reserved escapes such as %2F while comparing UTF-8 slugs.
    encoded = quote(path or "/", safe="/%:@!$&'()*+,;=")
    return re.sub(r"%[a-fA-F0-9]{2}", lambda match: match.group().upper(), encoded)


def audit(role: str, requested_url: str, timeout: float) -> dict[str, Any]:
    status, final_url, headers, body = fetch(requested_url, timeout)
    parser = SeoParser()
    parser.feed(body)
    errors: list[str] = []
    warnings: list[str] = []
    headers = {key.lower(): value for key, value in headers.items()}
    policy = headers.get("x-robots-tag", "").lower()
    general = " ".join(line for line in policy.splitlines() if not re.match(r"^\s*[\w*-]+\s*:", line))
    http_directives = set(re.split(r"[,\s]+", general))
    robots = " ".join(parser.robots + [policy]).lower()
    # An agent-specific ban matters even when written as "googlebot:noindex".
    # Only unscoped HTTP headers above prove protection for every crawler.
    directives = set(re.split(r"[:,\s]+", robots))
    final = urlsplit(final_url)
    if final_url != requested_url:
        errors.append("unexpected redirect, audit the final page directly")

    if status != 200:
        errors.append(f"unexpected HTTP status {status}")
    if len(parser.titles) != 1 or not parser.titles[0].strip():
        errors.append("expected exactly one non-empty title")
    elif parser.titles[0].strip()[:1] in TITLE_SEPARATORS:
        errors.append("title has no page name before the site name")
    if role in {"primary", "mirror"}:
        if len(parser.canonicals) != 1:
            errors.append(f"expected exactly one canonical, found {len(parser.canonicals)}")
        else:
            canonical = urlsplit(parser.canonicals[0])
            if canonical.scheme != "https" or canonical.netloc.lower() != PRIMARY_HOST:
                errors.append(f"canonical must use https://{PRIMARY_HOST}")
            if normalized_path(canonical.path) != normalized_path(final.path) or canonical.fragment or canonical.query:
                errors.append("canonical must match the clean document path")
    elif len(parser.canonicals) > 1:
        errors.append(f"staging must not emit multiple canonicals, found {len(parser.canonicals)}")

    if role in {"primary", "mirror"}:
        missing_social = sorted(SOCIAL_PROPERTIES - {key for key, value in parser.social.items() if value.strip()})
        if missing_social:
            errors.append(f"missing social preview tags: {', '.join(missing_social)}")
        elif role == "primary" and urlsplit(parser.social["og:url"]).hostname != PRIMARY_HOST:
            errors.append(f"og:url must use {PRIMARY_HOST}")

    if role == "primary" and directives.intersection({"noindex", "none"}):
        errors.append("primary unexpectedly contains noindex")
    if role in {"mirror", "staging", "ci"} and "noindex" not in http_directives:
        errors.append(f"{role} requires an HTTP noindex directive")
    if role == "mirror" and directives.intersection({"nofollow", "none"}):
        errors.append("mirror must allow following links")
    if role in {"staging", "ci"} and not {"nofollow", "noarchive"} <= http_directives:
        errors.append("staging must contain nofollow and noarchive")
    if role == "mirror" and headers.get("x-manacost-mirror", "").lower() != "active":
        errors.append("mirror marker header is missing")

    invalid_schema = 0
    for payload in parser.schemas:
        try:
            json.loads(payload)
        except json.JSONDecodeError:
            invalid_schema += 1
    if invalid_schema:
        errors.append(f"invalid JSON-LD blocks: {invalid_schema}")
    if parser.images_without_alt:
        warnings.append(f"images without alt attribute: {parser.images_without_alt}/{parser.images}")

    return {
        "role": role,
        "requested_url": requested_url,
        "final_url": final_url,
        "status": status,
        "canonical": parser.canonicals,
        "social": parser.social,
        "robots": robots.strip(),
        "schema_blocks": len(parser.schemas),
        "errors": errors,
        "warnings": warnings,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--target", action="append", required=True, type=parse_target)
    parser.add_argument("--timeout", type=float, default=15.0)
    args = parser.parse_args()
    results = []
    try:
        results = [audit(role, url, args.timeout) for role, url in args.target]
    except Exception as error:  # Network failures must be reported as audit failures.
        print(json.dumps({"ok": False, "error": str(error)}, ensure_ascii=False, indent=2))
        return 1
    ok = all(not result["errors"] for result in results)
    print(json.dumps({"ok": ok, "results": results}, ensure_ascii=False, indent=2))
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
