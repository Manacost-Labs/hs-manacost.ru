#!/usr/bin/env python3
"""Clean-port and SEO gate for a page ported from HearthPulse to hs-manacost.ru.

Checks rendered HTML (a URL or a saved file) for: traces of HearthPulse or the old sites in the
page content and metadata, paywall/login leftovers, the site header and footer, one h1,
title/description length, canonical, robots per host, JSON-LD with a BreadcrumbList,
image alt/size attributes and foreign scripts. Passive: one GET, no cookies, no analytics hits
beyond what the server itself records for a request.

Exit status: 0 pass (warnings allowed), 1 failed checks, 2 usage or fetch error.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from html.parser import HTMLParser
from urllib.parse import urlparse

PRIMARY = "hs-manacost.ru"
HOSTS = {"primary": PRIMARY, "mirror": "hs-manacost.com", "staging": "test.hs-manacost.ru"}

# Visible phrases that mean the page still credits or sells HearthPulse / an upstream source.
# Regular expressions (case-insensitive). Card names such as «Источник Вечности» must not match,
# so the generic word only counts in attribution form («Источник:», «источник данных»).
FORBIDDEN_TERMS = {
    "hearthpulse": r"heart?h?pulse",
    "kolodahearthstone": r"kolodahearthstone|kolodahs\b|tcg-game",
    "источник": r"\bисточник(?:и)?(?:\s+данных)?\s*[:—–-]|\bисточник(?:и|ом)?\s+данных",
    "по данным": r"\bпо\s+данным\b",
    "данные:": r"\bданные\s*:",
    "hsreplay": r"hs\s?replay",
    "hsguru": r"hs\s?guru",
    "firestone": r"\bfirestone\b",
    "vicious syndicate": r"vicious\s+syndicate",
    "по подписке": r"\bпо\s+подписке\b|оформит[ьe]\s+подписку",
    "войти через": r"\bвойд?и(?:те)?\s+через\b",
}
# Link targets that must never appear in content or metadata.
FORBIDDEN_LINK_HOSTS = (
    "hearthpulse.net",
    "kolodahearthstone.ru",
    "kolodahearthstone.com",
    "old.kolodahearthstone.ru",
    "kolodahs.ru",
    "koloda.tcg-game.ru",
    "hsreplay.net",
    "hsguru.com",
    "firestoneapp.com",
    "vicioussyndicate.com",
)
# Script hosts allowed anywhere on the page; inside <main> no external script is allowed.
FORBIDDEN_SCRIPT_HOSTS = ("hearthpulse.net", "kolodahearthstone.ru", "kolodahearthstone.com")
# Attributes whose text a reader sees or a search engine reads.
VISIBLE_ATTRIBUTES = ("alt", "title", "aria-label", "placeholder", "value")
HEADER_MARKERS = ("td-header-wrap", "tdc-header-wrap")
FOOTER_MARKERS = ("td-footer-wrapper", "td-footer-template-wrap", "td-sub-footer-container")
VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"}


@dataclass
class Page:
    title: str = ""
    description: list[str] = field(default_factory=list)
    canonicals: list[str] = field(default_factory=list)
    robots: list[str] = field(default_factory=list)
    og: dict[str, str] = field(default_factory=dict)
    jsonld: list[str] = field(default_factory=list)
    scripts: list[str] = field(default_factory=list)
    main_scripts: list[str] = field(default_factory=list)
    classes: set[str] = field(default_factory=set)
    h1: int = 0
    main_count: int = 0
    main_text: list[str] = field(default_factory=list)
    main_attrs: list[str] = field(default_factory=list)
    main_links: list[str] = field(default_factory=list)
    main_images: list[dict[str, str]] = field(default_factory=list)


class Collector(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.page = Page()
        self.stack: list[str] = []
        self.main_depth: int | None = None
        self.in_title = False
        self.in_jsonld = False
        self.in_script_or_style = False
        self.buffer: list[str] = []

    @property
    def in_main(self) -> bool:
        return self.main_depth is not None

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = {name.lower(): (value or "") for name, value in attrs}
        page = self.page
        page.classes.update(values.get("class", "").split())
        if tag == "title":
            self.in_title = True
        elif tag == "meta":
            name = (values.get("name") or values.get("property") or "").lower()
            content = values.get("content", "")
            if name == "description":
                page.description.append(content)
            elif name in ("robots", "googlebot"):
                page.robots.append(content.lower())
            elif name.startswith(("og:", "twitter:")):
                page.og[name] = content
        elif tag == "link" and "canonical" in values.get("rel", "").lower().split():
            page.canonicals.append(values.get("href", ""))
        elif tag == "script":
            if values.get("type", "").lower() == "application/ld+json":
                self.in_jsonld = True
                self.buffer = []
            else:
                self.in_script_or_style = True
            if values.get("src"):
                page.scripts.append(values["src"])
                if self.in_main:
                    page.main_scripts.append(values["src"])
        elif tag == "style":
            self.in_script_or_style = True
        elif tag == "h1":
            page.h1 += 1

        if tag == "main":
            page.main_count += 1
            if self.main_depth is None:
                self.main_depth = len(self.stack)
        if self.in_main:
            for name in VISIBLE_ATTRIBUTES:
                if values.get(name):
                    page.main_attrs.append(values[name])
            if tag == "a" and values.get("href"):
                page.main_links.append(values["href"])
            if tag == "img":
                page.main_images.append(values)
        if tag not in VOID:
            self.stack.append(tag)

    def handle_startendtag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        self.handle_starttag(tag, attrs)
        if tag not in VOID and self.stack and self.stack[-1] == tag:
            self.stack.pop()

    def handle_endtag(self, tag: str) -> None:
        if tag == "title":
            self.in_title = False
        elif tag == "script":
            if self.in_jsonld:
                self.page.jsonld.append("".join(self.buffer))
            self.in_jsonld = False
            self.in_script_or_style = False
        elif tag == "style":
            self.in_script_or_style = False
        if tag in VOID or tag not in self.stack:
            return
        while self.stack:
            closed = self.stack.pop()
            if closed == tag:
                break
        if self.main_depth is not None and len(self.stack) <= self.main_depth:
            self.main_depth = None

    def handle_data(self, data: str) -> None:
        if self.in_title:
            self.page.title += data
        elif self.in_jsonld:
            self.buffer.append(data)
        elif self.in_main and not self.in_script_or_style:
            self.page.main_text.append(data)


@dataclass
class Report:
    errors: list[str] = field(default_factory=list)
    warnings: list[str] = field(default_factory=list)

    def error(self, message: str) -> None:
        self.errors.append(message)

    def warn(self, message: str) -> None:
        self.warnings.append(message)


def host_of(url: str) -> str:
    return (urlparse(url).hostname or "").lower()


def find_terms(text: str, allowed: set[str]) -> list[str]:
    return [term for term, pattern in FORBIDDEN_TERMS.items()
            if term not in allowed and re.search(pattern, text, re.IGNORECASE)]


def jsonld_types(node: object) -> set[str]:
    found: set[str] = set()
    if isinstance(node, dict):
        kind = node.get("@type")
        if isinstance(kind, str):
            found.add(kind)
        elif isinstance(kind, list):
            found.update(str(item) for item in kind)
        for value in node.values():
            found |= jsonld_types(value)
    elif isinstance(node, list):
        for item in node:
            found |= jsonld_types(item)
    return found


def audit(html: str, *, host: str, expect_canonical: str | None = None, expect_noindex: bool = False,
          allowed_terms: set[str] | None = None, headers: dict[str, str] | None = None) -> Report:
    allowed = {term.lower() for term in (allowed_terms or set())}
    collector = Collector()
    collector.feed(html)
    collector.close()
    page = collector.page
    report = Report()

    # Site shell.
    if not any(marker in page.classes for marker in HEADER_MARKERS):
        report.error("site header (Newspaper td-header-wrap) not found: page must use get_header()")
    if not any(marker in page.classes for marker in FOOTER_MARKERS):
        report.error("site footer (Newspaper td-footer) not found: page must use get_footer()")
    if page.main_count == 0:
        report.error("no <main> content root: wrap the module output in <main id=\"hs-<module>\">")
    elif page.main_count > 1:
        report.error(f"{page.main_count} <main> elements: exactly one content root expected")

    # Clean port: content and metadata.
    content = " ".join(page.main_text + page.main_attrs)
    for term in find_terms(content, allowed):
        report.error(f"forbidden term in page content: {term!r}")
    metadata = " ".join([page.title, *page.description, *page.og.values(), *page.jsonld])
    for term in find_terms(metadata, allowed):
        report.error(f"forbidden term in title/description/OG/schema: {term!r}")
    for link in page.main_links + page.canonicals + [page.og.get("og:url", "")]:
        target = host_of(link)
        if any(target == bad or target.endswith("." + bad) for bad in FORBIDDEN_LINK_HOSTS):
            report.error(f"link to source/old site: {link}")
    for src in page.scripts:
        target = host_of(src)
        if any(target == bad or target.endswith("." + bad) for bad in FORBIDDEN_SCRIPT_HOSTS):
            report.error(f"script from source/old site: {src}")
    for src in page.main_scripts:
        target = host_of(src)
        if target and target not in HOSTS.values():
            report.error(f"external script inside <main>: {src}")

    # Title, description, headings.
    title = " ".join(page.title.split())
    if not title:
        report.error("missing <title>")
    elif not 30 <= len(title) <= 65:
        (report.error if not 20 <= len(title) <= 75 else report.warn)(
            f"title length {len(title)} outside 30-65: {title!r}")
    if len(page.description) != 1:
        report.error(f"expected one meta description, found {len(page.description)}")
    else:
        length = len(page.description[0].strip())
        if not 70 <= length <= 170:
            (report.error if not 50 <= length <= 200 else report.warn)(
                f"description length {length} outside 70-170")
    if page.h1 != 1:
        report.error(f"expected exactly one <h1>, found {page.h1}")

    # Canonical.
    if len(page.canonicals) != 1:
        report.error(f"expected one canonical, found {len(page.canonicals)}")
    else:
        canonical = page.canonicals[0]
        if host_of(canonical) != PRIMARY or not canonical.startswith("https://"):
            report.error(f"canonical must be on https://{PRIMARY}: {canonical}")
        if expect_canonical and canonical != expect_canonical:
            report.error(f"canonical {canonical} != expected {expect_canonical}")
        if urlparse(canonical).query:
            report.error(f"canonical carries a query string: {canonical}")

    # Robots per host.
    directives: set[str] = set()
    for value in page.robots + [(headers or {}).get("x-robots-tag", "").lower()]:
        directives.update(part.strip() for part in value.split(",") if part.strip())
    if host == "primary":
        if "noindex" in directives and not expect_noindex:
            report.error("primary page is noindex (pass --expect-noindex for an empty or filtered state)")
        if expect_noindex and "noindex" not in directives:
            report.error("expected noindex on this state")
    elif host == "mirror":
        if "noindex" not in directives:
            report.error("mirror must be noindex")
    elif host == "staging":
        if not {"noindex", "nofollow"} <= directives:
            report.error("staging must be noindex, nofollow")

    # Structured data.
    types: set[str] = set()
    for raw in page.jsonld:
        try:
            types |= jsonld_types(json.loads(raw))
        except json.JSONDecodeError as exc:
            report.error(f"invalid JSON-LD: {exc}")
    if "BreadcrumbList" not in types:
        # The noindex mirror may drop schema; the indexable host must carry it.
        (report.warn if host == "mirror" else report.error)("JSON-LD has no BreadcrumbList")
    for banned in ("Review", "AggregateRating", "Product"):
        if banned in types:
            report.warn(f"JSON-LD contains {banned}: make sure it is visible on the page")

    # Social.
    for key in ("og:title", "og:description", "og:image", "og:url"):
        if not page.og.get(key):
            report.warn(f"missing {key}")

    # Images in content.
    for image in page.main_images:
        src = image.get("src") or image.get("data-src") or ""
        if "alt" not in image:
            report.error(f"image without alt: {src}")
        if not (image.get("width") and image.get("height")) and "aspect-ratio" not in image.get("style", ""):
            report.warn(f"image without width/height (CLS risk): {src}")
        if any(host_of(src).endswith(bad) for bad in ("hearthpulse.net",)):
            report.error(f"image served from source site: {src}")

    return report


def fetch(url: str, timeout: int) -> tuple[str, dict[str, str]]:
    request = urllib.request.Request(url, headers={"User-Agent": "manacost-port-audit/1.0", "Accept": "text/html"})
    with urllib.request.urlopen(request, timeout=timeout) as response:  # noqa: S310 - explicit http(s) URL from the operator
        charset = response.headers.get_content_charset() or "utf-8"
        headers = {key.lower(): value for key, value in response.headers.items()}
        return response.read().decode(charset, errors="replace"), headers


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--url", help="page URL (http/https)")
    source.add_argument("--file", help="saved HTML of the rendered page")
    parser.add_argument("--host", choices=sorted(HOSTS), help="host policy; derived from --url when omitted")
    parser.add_argument("--expect-canonical", help="exact canonical URL")
    parser.add_argument("--expect-noindex", action="store_true", help="state that must be noindex (empty/filtered)")
    parser.add_argument("--allow-term", action="append", default=[],
                        help="owner-approved exception for one forbidden term (record it in the PR)")
    parser.add_argument("--timeout", type=int, default=20)
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args(argv)

    headers: dict[str, str] = {}
    host = args.host
    if args.url:
        if urlparse(args.url).scheme not in ("http", "https"):
            parser.error("--url must be http or https")
        try:
            html, headers = fetch(args.url, args.timeout)
        except (urllib.error.URLError, TimeoutError) as exc:
            print(f"fetch failed: {exc}", file=sys.stderr)
            return 2
        if host is None:
            host = next((name for name, value in HOSTS.items() if value == host_of(args.url)), None)
    else:
        with open(args.file, encoding="utf-8", errors="replace") as handle:
            html = handle.read()
    if host is None:
        parser.error("--host is required for this source")

    report = audit(html, host=host, expect_canonical=args.expect_canonical, expect_noindex=args.expect_noindex,
                   allowed_terms=set(args.allow_term), headers=headers)
    if args.json:
        print(json.dumps({"host": host, "errors": report.errors, "warnings": report.warnings}, ensure_ascii=False, indent=2))
    else:
        for message in report.errors:
            print(f"FAIL {message}")
        for message in report.warnings:
            print(f"WARN {message}")
        print(f"{'PASS' if not report.errors else 'FAIL'}: {len(report.errors)} errors, {len(report.warnings)} warnings ({host})")
    return 1 if report.errors else 0


if __name__ == "__main__":
    sys.exit(main())
