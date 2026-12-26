#!/usr/bin/env python3
"""Automated >=100-URL technical SEO regression checker for hs-manacost.ru.

Checks HTTP status, redirect chains, <title>, <meta name="description">,
<link rel="canonical">, robots directives (meta + X-Robots-Tag), H1 count,
Open Graph / Twitter Card parity, JSON-LD graph integrity, VIP paywall
protection (HTML + .md), missing-media 403 vs 404 hygiene, mirror noindex
parity, and robots.txt / XML sitemap validity.

Supports:
  - Live checks via origin IP (--origin-ip 151.80.21.140 --insecure) or public HTTPS
  - JSON snapshot capture (--output baseline.json)
  - Baseline-vs-after diff reports (--compare baseline.json)
  - Tiered severities: CRITICAL (fails CI when --fail-on-critical), WARNING, INFO
"""

from __future__ import annotations

import argparse
import datetime as dt
import html
import http.client
import json
import re
import ssl
import sys
import time
import urllib.parse
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from pathlib import Path
from typing import Any

IMAGE_EXT_RE = re.compile(r"\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico)(?:\?|$)", re.IGNORECASE)
MIDWORD_TRUNC_RE = re.compile(r"(?:winr|win|English aliases:|aliases:\s*[^<]*)[…\.]{1,3}$", re.IGNORECASE)
TITLE_SPLIT_RE = re.compile(r"\s*[|—–-]\s*")
PAYWALL_LEAK_MARKERS = ("vip-secret", "svl-unlocked-content")


class HeadBodyParser(HTMLParser):
    """Lightweight stdlib HTML extractor for SEO tags, headings, and JSON-LD."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.titles: list[str] = []
        self.descriptions: list[str] = []
        self.canonicals: list[str] = []
        self.meta_robots: list[str] = []
        self.og: dict[str, list[str]] = {}
        self.twitter: dict[str, list[str]] = {}
        self.h1s: list[str] = []
        self.jsonld_raw: list[str] = []
        self.has_paywall_lock_class = False

        self._in_title = False
        self._title_buf: list[str] = []
        self._in_h1 = False
        self._h1_buf: list[str] = []
        self._in_jsonld = False
        self._jsonld_buf: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        t = tag.lower()
        attr_map = {k.lower(): (v or "") for k, v in attrs}

        cls = attr_map.get("class", "")
        if any(m in cls for m in ("indexpilot-locked", "svl-locker", "svl-wrapper", "vip-locker")):
            self.has_paywall_lock_class = True

        if t == "title":
            self._in_title = True
            self._title_buf = []
        elif t == "h1":
            self._in_h1 = True
            self._h1_buf = []
        elif t == "link":
            rel = attr_map.get("rel", "").lower().split()
            if "canonical" in rel:
                self.canonicals.append(attr_map.get("href", "").strip())
        elif t == "meta":
            name = attr_map.get("name", "").lower().strip()
            prop = attr_map.get("property", "").lower().strip()
            content = attr_map.get("content", "").strip()
            if name == "description":
                self.descriptions.append(content)
            elif name == "robots":
                self.meta_robots.append(content)
            elif prop.startswith("og:"):
                self.og.setdefault(prop, []).append(content)
            elif name.startswith("twitter:"):
                self.twitter.setdefault(name, []).append(content)
        elif t == "script":
            stype = attr_map.get("type", "").lower().split(";")[0].strip()
            if stype == "application/ld+json":
                self._in_jsonld = True
                self._jsonld_buf = []

    def handle_endtag(self, tag: str) -> None:
        t = tag.lower()
        if t == "title" and self._in_title:
            self._in_title = False
            self.titles.append(re.sub(r"\s+", " ", "".join(self._title_buf)).strip())
        elif t == "h1" and self._in_h1:
            self._in_h1 = False
            text = re.sub(r"\s+", " ", "".join(self._h1_buf)).strip()
            self.h1s.append(text)
        elif t == "script" and self._in_jsonld:
            self._in_jsonld = False
            self.jsonld_raw.append("".join(self._jsonld_buf).strip())

    def handle_data(self, data: str) -> None:
        if self._in_title:
            self._title_buf.append(data)
        if self._in_h1:
            self._h1_buf.append(data)
        if self._in_jsonld:
            self._jsonld_buf.append(data)


def normalize_url(url: str) -> str:
    parsed = urllib.parse.urlsplit(url.strip())
    path = re.sub(r"%[0-9a-fA-F]{2}", lambda m: m.group(0).lower(), parsed.path or "/")
    if path != "/" and not path.endswith("/") and "." not in path.rsplit("/", 1)[-1]:
        path += "/"
    return urllib.parse.urlunsplit((parsed.scheme.lower(), parsed.netloc.lower(), path, parsed.query, ""))


def extract_jsonld_nodes(raw_blocks: list[str]) -> tuple[list[dict[str, Any]], int]:
    nodes: list[dict[str, Any]] = []
    parse_errors = 0
    for block in raw_blocks:
        if not block:
            continue
        try:
            data = json.loads(block)
        except json.JSONDecodeError:
            parse_errors += 1
            continue
        if isinstance(data, dict):
            if "@graph" in data and isinstance(data["@graph"], list):
                for item in data["@graph"]:
                    if isinstance(item, dict):
                        nodes.append(item)
            else:
                nodes.append(data)
        elif isinstance(data, list):
            for item in data:
                if isinstance(item, dict):
                    nodes.append(item)
    return nodes, parse_errors


def parse_html_seo(html_text: str) -> dict[str, Any]:
    parser = HeadBodyParser()
    parser.feed(html_text)
    parser.close()

    nodes, jsonld_errors = extract_jsonld_nodes(parser.jsonld_raw)
    types: list[str] = []
    webpage_urls: list[str] = []
    breadcrumb_lists: list[list[str]] = []
    article_types: list[str] = []
    has_paywall_schema = False

    for node in nodes:
        raw_type = node.get("@type")
        node_types = raw_type if isinstance(raw_type, list) else ([raw_type] if isinstance(raw_type, str) else [])
        types.extend(node_types)
        if any(t in ("WebPage", "CollectionPage", "SearchResultsPage", "ProfilePage") for t in node_types):
            if isinstance(node.get("url"), str):
                webpage_urls.append(node["url"])
        if "BreadcrumbList" in node_types:
            items = node.get("itemListElement") or []
            if isinstance(items, list):
                urls = []
                for it in items:
                    if isinstance(it, dict):
                        item_val = it.get("item", "")
                        if isinstance(item_val, dict):
                            item_val = item_val.get("@id", "")
                        urls.append(str(item_val))
                breadcrumb_lists.append(urls)
        for at in ("Article", "NewsArticle", "BlogPosting"):
            if at in node_types:
                article_types.append(at)
        if node.get("isAccessibleForFree") is False or str(node.get("isAccessibleForFree", "")).lower() == "false":
            has_paywall_schema = True

    return {
        "title": parser.titles[0] if parser.titles else "",
        "title_count": len(parser.titles),
        "description": parser.descriptions[0] if parser.descriptions else "",
        "description_count": len(parser.descriptions),
        "canonical": parser.canonicals[0] if parser.canonicals else "",
        "canonical_count": len(parser.canonicals),
        "meta_robots": ", ".join(parser.meta_robots),
        "og_title": (parser.og.get("og:title") or [""])[0],
        "og_title_count": len(parser.og.get("og:title") or []),
        "og_description": (parser.og.get("og:description") or [""])[0],
        "og_image": (parser.og.get("og:image") or [""])[0],
        "og_url": (parser.og.get("og:url") or [""])[0],
        "twitter_title": (parser.twitter.get("twitter:title") or [""])[0],
        "twitter_description": (parser.twitter.get("twitter:description") or [""])[0],
        "h1_count": len(parser.h1s),
        "h1_texts": parser.h1s[:5],
        "jsonld_blocks": len(parser.jsonld_raw),
        "jsonld_parse_errors": jsonld_errors,
        "schema_types": sorted(set(types)),
        "webpage_urls": webpage_urls,
        "breadcrumb_lists": breadcrumb_lists,
        "article_types": sorted(set(article_types)),
        "has_paywall_schema": has_paywall_schema,
        "has_paywall_lock_class": parser.has_paywall_lock_class,
        "body_bytes": len(html_text.encode("utf-8", errors="ignore")),
    }


def fetch_once(
    url: str,
    origin_ip: str | None = None,
    insecure: bool = False,
    timeout: float = 15.0,
    method: str = "GET",
    user_agent: str = "ManacostSEORegressionCheck/1.0",
) -> tuple[int, dict[str, list[str]], bytes]:
    parsed = urllib.parse.urlsplit(url)
    host = parsed.hostname or ""
    port = parsed.port or (443 if parsed.scheme == "https" else 80)
    target_host = origin_ip or host
    path = parsed.path or "/"
    if parsed.query:
        path += "?" + parsed.query

    if parsed.scheme == "https":
        ctx = ssl._create_unverified_context() if insecure else ssl.create_default_context()
        # Preserve SNI hostname when connecting via origin IP.
        conn: http.client.HTTPConnection = http.client.HTTPSConnection(
            target_host, port, timeout=timeout, context=ctx
        )
        if origin_ip:
            def connect_with_sni() -> None:
                import socket

                sock = socket.create_connection((target_host, port), timeout)
                conn.sock = ctx.wrap_socket(sock, server_hostname=host)

            conn.connect = connect_with_sni  # type: ignore[method-assign]
    else:
        conn = http.client.HTTPConnection(target_host, port, timeout=timeout)

    headers = {
        "Host": host,
        "User-Agent": user_agent,
        "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
        "Accept-Encoding": "identity",
        "Connection": "close",
    }
    try:
        conn.request(method, path, headers=headers)
        resp = conn.getresponse()
        body = resp.read(2_000_000) if method != "HEAD" else b""
        hdrs: dict[str, list[str]] = {}
        for k, v in resp.getheaders():
            hdrs.setdefault(k.lower(), []).append(v)
        return resp.status, hdrs, body
    finally:
        conn.close()


def fetch_with_redirects(
    url: str,
    origin_ip: str | None = None,
    insecure: bool = False,
    max_hops: int = 5,
    timeout: float = 15.0,
) -> dict[str, Any]:
    current = url
    hops: list[dict[str, Any]] = []
    first_status = 0
    first_location = ""
    final_status = 0
    final_headers: dict[str, list[str]] = {}
    final_body = b""

    for hop_idx in range(max_hops + 1):
        status, headers, body = fetch_once(current, origin_ip=origin_ip, insecure=insecure, timeout=timeout)
        loc = (headers.get("location") or [""])[0]
        if hop_idx == 0:
            first_status = status
            first_location = loc
        final_status = status
        final_headers = headers
        final_body = body

        if status in (301, 302, 303, 307, 308) and loc:
            next_url = urllib.parse.urljoin(current, loc)
            hops.append({"from": current, "status": status, "to": next_url})
            current = next_url
            continue
        break

    return {
        "requested_url": url,
        "first_status": first_status,
        "first_location": first_location,
        "redirect_hops": len(hops),
        "chain": hops,
        "final_url": current,
        "final_status": final_status,
        "x_robots_tag": ", ".join(final_headers.get("x-robots-tag") or []),
        "content_type": (final_headers.get("content-type") or [""])[0],
        "body": final_body,
    }


def evaluate_entry(
    spec: dict[str, Any],
    fetched: dict[str, Any],
    primary_host: str,
    md_check: dict[str, Any] | None = None,
) -> dict[str, Any]:
    findings: list[dict[str, str]] = []

    def add(severity: str, code: str, message: str) -> None:
        findings.append({"severity": severity, "code": code, "message": message})

    req_url = fetched["requested_url"]
    first_status = fetched["first_status"]
    final_status = fetched["final_status"]
    hops = fetched["redirect_hops"]
    first_loc = fetched["first_location"]
    final_url = fetched["final_url"]
    x_robots = fetched["x_robots_tag"]
    raw_body = fetched["body"]
    text = raw_body.decode("utf-8", errors="replace")

    expect_status = spec.get("expect_status")
    # A legacy term serves its own archive when no matching, indexable replacement exists.
    replacement = spec.get("allow_redirect_path")
    if replacement and first_status == 301:
        expect_status = 301
    forbid_status = spec.get("forbid_status") or []

    if first_status in forbid_status:
        add("CRITICAL", "FORBIDDEN_STATUS", f"Returned forbidden HTTP {first_status} (expected {expect_status})")
    elif expect_status is not None and first_status != expect_status:
        add("CRITICAL", "STATUS_MISMATCH", f"HTTP {first_status}, expected {expect_status} (loc={first_loc or '-'})")

    if spec.get("forbid_image_redirect") and first_loc and IMAGE_EXT_RE.search(first_loc):
        add("CRITICAL", "REDIRECT_TO_IMAGE", f"Redirects to raw image file {first_loc}")

    max_hops = 1 if replacement else spec.get("expect_max_hops")
    if max_hops is not None and hops > max_hops:
        add("CRITICAL", "REDIRECT_CHAIN", f"{hops} redirect hops (max {max_hops}): {fetched['chain']}")

    expect_redir = replacement if replacement and first_status == 301 else spec.get("expect_redirect_path")
    if expect_redir:
        expected_abs = urllib.parse.urljoin(primary_host, expect_redir)
        got_abs = urllib.parse.urljoin(req_url, first_loc) if first_loc else ""
        if normalize_url(got_abs) != normalize_url(expected_abs):
            add("CRITICAL", "REDIRECT_TARGET_MISMATCH", f"First Location={got_abs or 'NONE'}, expected {expected_abs}")
        if replacement and (hops != 1 or normalize_url(final_url) != normalize_url(expected_abs)):
            add("CRITICAL", "REDIRECT_CHAIN", f"Expected one hop to {expected_abs}, got {hops} to {final_url}")
        if final_status != 200:
            add("CRITICAL", "REDIRECT_FINAL_NOT_200", f"Final target {final_url} returned HTTP {final_status}")

    if spec.get("is_robots_txt"):
        if "Sitemap:" not in text:
            add("CRITICAL", "ROBOTS_NO_SITEMAP", "robots.txt missing Sitemap directives")
        if re.search(r"(?im)^Disallow:\s*/\s*$", text):
            add("CRITICAL", "ROBOTS_DISALLOW_ALL", "robots.txt has Disallow: /")
        return {
            "id": spec["id"],
            "group": spec["group"],
            "url": req_url,
            "first_status": first_status,
            "final_status": final_status,
            "redirect_hops": hops,
            "findings": findings,
        }

    if spec.get("is_xml"):
        try:
            root = ET.fromstring(raw_body)
            tag_name = root.tag.rsplit("}", 1)[-1]
            if tag_name not in ("sitemapindex", "urlset"):
                add("CRITICAL", "SITEMAP_BAD_ROOT", f"Unexpected XML root <{tag_name}>")
            if len(list(root)) == 0:
                add("CRITICAL", "SITEMAP_EMPTY", "Sitemap XML has 0 entries")
        except ET.ParseError as exc:
            add("CRITICAL", "SITEMAP_XML_INVALID", f"Invalid XML: {exc}")
        return {
            "id": spec["id"],
            "group": spec["group"],
            "url": req_url,
            "first_status": first_status,
            "final_status": final_status,
            "redirect_hops": hops,
            "findings": findings,
        }

    if expect_status in (301, 404) and not spec.get("expect_indexable") and not spec.get("expect_canonical_host"):
        if expect_status == 404 and "noindex" not in (x_robots + " " + text[:4000]).lower():
            add("INFO", "404_NO_EXPLICIT_NOINDEX", "404 response has no explicit noindex marker")
        return {
            "id": spec["id"],
            "group": spec["group"],
            "url": req_url,
            "first_status": first_status,
            "final_status": final_status,
            "redirect_hops": hops,
            "first_location": first_loc,
            "final_url": final_url,
            "findings": findings,
        }

    mode_archive = spec.get("allow_hs_mode_canonical")
    if mode_archive and fetched["content_type"].split(";", 1)[0].strip().lower() != "text/html":
        add("CRITICAL", "ARCHIVE_NOT_HTML", f"Unexpected response type: {fetched['content_type']}")
    parsed = parse_html_seo(text)
    robots_combined = (parsed["meta_robots"] + ", " + x_robots).lower()
    is_noindex = "noindex" in robots_combined
    is_nofollow = "nofollow" in robots_combined

    if spec.get("expect_indexable") is True and is_noindex:
        add("CRITICAL", "UNEXPECTED_NOINDEX", f"Expected indexable, got robots='{robots_combined.strip(', ')}'")
    if spec.get("expect_indexable") is False and not is_noindex:
        add("CRITICAL", "EXPECTED_NOINDEX_MISSING", f"Expected noindex, got robots='{robots_combined.strip(', ')}'")
    if spec.get("expect_follow") is True and is_nofollow:
        add("WARNING", "PAGINATED_NOFOLLOW", "Paginated archive has nofollow; should remain follow for link discovery")

    if parsed["title_count"] == 0 or not parsed["title"]:
        add("CRITICAL", "MISSING_TITLE", "Missing or empty <title>")
    elif parsed["title_count"] > 1:
        add("CRITICAL", "DUPLICATE_TITLE", f"Found {parsed['title_count']} <title> tags")

    min_title_len = spec.get("expect_min_title_len")
    if min_title_len and len(parsed["title"]) < min_title_len:
        add("WARNING", "SHORT_TITLE", f"<title> too short ({len(parsed['title'])} chars): {parsed['title']!r}")

    if parsed["canonical_count"] > 1:
        add("CRITICAL", "DUPLICATE_CANONICAL", f"Found {parsed['canonical_count']} canonical tags")
    if parsed["description_count"] > 1:
        add("CRITICAL", "DUPLICATE_DESCRIPTION", f"Found {parsed['description_count']} meta descriptions")
    if parsed["og_title_count"] > 1:
        add("WARNING", "DUPLICATE_OG_TITLE", f"Found {parsed['og_title_count']} og:title tags")

    if spec.get("expect_indexable") is True:
        if not parsed["canonical"]:
            add("CRITICAL", "MISSING_CANONICAL", "Indexable page missing <link rel='canonical'>")
        elif normalize_url(parsed["canonical"]) != normalize_url(final_url):
            allow_mode_canon = mode_archive and not hops and (
                normalize_url(parsed["canonical"]) in {normalize_url(final_url) + "?hs_mode=" + mode for mode in ("standart", "volnyj")}
            )
            if not allow_mode_canon:
                add("CRITICAL" if mode_archive else "WARNING", "CANONICAL_DIFFERS_FROM_URL", f"canonical={parsed['canonical']} != url={final_url}")
        if not parsed["description"]:
            add("WARNING", "MISSING_DESCRIPTION", "Indexable page missing <meta name='description'>")

    expect_canon_host = spec.get("expect_canonical_host")
    if expect_canon_host:
        canon_host = urllib.parse.urlsplit(parsed["canonical"]).hostname or ""
        if canon_host != expect_canon_host:
            add("CRITICAL", "MIRROR_CANONICAL_WRONG_HOST", f"Canonical host={canon_host!r}, expected {expect_canon_host!r}")

    if spec.get("expect_h1_exact") is not None and parsed["h1_count"] != spec["expect_h1_exact"]:
        sev = "CRITICAL" if parsed["h1_count"] == 0 else "WARNING"
        add(sev, "H1_COUNT_MISMATCH", f"H1 count={parsed['h1_count']}, expected {spec['expect_h1_exact']}")
    elif spec.get("expect_h1_min") is not None and parsed["h1_count"] < spec["expect_h1_min"]:
        add("CRITICAL", "MISSING_H1", f"H1 count={parsed['h1_count']}, expected >= {spec['expect_h1_min']}")

    if spec.get("expect_og_match_title"):
        if not parsed["og_title"]:
            add("CRITICAL", "MISSING_OG_TITLE", "Missing og:title")
        elif parsed["og_title"] != parsed["title"]:
            add("CRITICAL", "OG_TITLE_MISMATCH", f"og:title={parsed['og_title']!r} != <title>={parsed['title']!r}")
        if parsed["description"] and parsed["og_description"] != parsed["description"]:
            add("WARNING", "OG_DESCRIPTION_MISMATCH", f"og:description differs from meta description")

    if spec.get("expect_og_description") and not parsed["og_description"]:
        add("CRITICAL", "MISSING_OG_DESCRIPTION", "Missing og:description while page has description")

    if spec.get("forbid_midword_truncation"):
        if MIDWORD_TRUNC_RE.search(parsed["title"]) or MIDWORD_TRUNC_RE.search(parsed["description"]):
            add("WARNING", "MIDWORD_TRUNCATION", f"Truncated SEO metadata: title={parsed['title']!r} desc={parsed['description']!r}")

    if parsed["jsonld_parse_errors"] > 0:
        add("CRITICAL", "JSONLD_PARSE_ERROR", f"{parsed['jsonld_parse_errors']} invalid JSON-LD blocks")

    for req_type in spec.get("expect_schema_types") or []:
        if req_type not in parsed["schema_types"]:
            add("WARNING", "MISSING_SCHEMA_TYPE", f"Expected Schema.org {req_type} not found in {parsed['schema_types']}")

    if spec.get("expect_article_schema") and not parsed["article_types"]:
        add("WARNING", "MISSING_ARTICLE_SCHEMA", "Article page missing Article/NewsArticle JSON-LD")

    if spec.get("expect_schema_self_url") or mode_archive:
        norm_self = normalize_url(parsed["canonical"] if mode_archive else final_url)
        pages = [normalize_url(u) for u in parsed["webpage_urls"]]
        if norm_self not in pages or (mode_archive and any(u != norm_self for u in pages)):
            add("CRITICAL", "SCHEMA_WRONG_WEBPAGE_URL", f"WebPage.url={parsed['webpage_urls']} does not match {norm_self}")
        if mode_archive:
            if normalize_url(parsed["og_url"]) != norm_self:
                add("CRITICAL", "OG_URL_MISMATCH", f"og:url={parsed['og_url']} does not match {norm_self}")
            trails = parsed["breadcrumb_lists"]
            if len(trails) != 1 or not trails[0] or normalize_url(trails[0][-1]) != norm_self:
                add("CRITICAL", "BREADCRUMB_WRONG_URL", f"Final breadcrumb does not match {norm_self}")

    if spec.get("expect_no_self_loop_breadcrumb"):
        for bl in parsed["breadcrumb_lists"]:
            norm_items = [normalize_url(u) for u in bl if u]
            if len(norm_items) >= 2 and len(set(norm_items)) == 1:
                add("CRITICAL", "SELF_LOOP_BREADCRUMB", f"BreadcrumbList duplicates same URL: {bl}")

    if spec.get("expect_paywall_schema"):
        if not parsed["has_paywall_schema"]:
            add("CRITICAL", "PAYWALL_SCHEMA_MISSING", "VIP article missing isAccessibleForFree=false in JSON-LD")
        if not parsed["has_paywall_lock_class"]:
            add("WARNING", "PAYWALL_CSS_MARKER_MISSING", "VIP article missing .indexpilot-locked / locker class")
        for marker in PAYWALL_LEAK_MARKERS:
            if marker in text:
                add("CRITICAL", "PAYWALL_LEAK_HTML", f"Found unexpected unlocked paywall marker {marker!r}")
        if md_check is not None:
            if md_check["status"] == 200 and "noindex" not in md_check["x_robots_tag"].lower():
                add("CRITICAL", "MD_MISSING_NOINDEX", ".md output lacks X-Robots-Tag: noindex")
            if md_check["status"] == 200 and md_check.get("has_locked_leak"):
                add("CRITICAL", "PAYWALL_LEAK_MD", ".md output leaked VIP content")

    if parsed["body_bytes"] < 2000 and final_status == 200:
        add("CRITICAL", "THIN_SSR_HTML", f"HTML body unusually small ({parsed['body_bytes']} bytes)")

    return {
        "id": spec["id"],
        "group": spec["group"],
        "url": req_url,
        "first_status": first_status,
        "final_status": final_status,
        "redirect_hops": hops,
        "title": parsed["title"],
        "description": parsed["description"],
        "canonical": parsed["canonical"],
        "meta_robots": parsed["meta_robots"],
        "x_robots_tag": x_robots,
        "h1_count": parsed["h1_count"],
        "og_title": parsed["og_title"],
        "og_description": parsed["og_description"],
        "schema_types": parsed["schema_types"],
        "webpage_urls": parsed["webpage_urls"],
        "breadcrumb_lists": parsed["breadcrumb_lists"],
        "has_paywall_schema": parsed["has_paywall_schema"],
        "body_bytes": parsed["body_bytes"],
        "findings": findings,
    }


def summarize_results(results: list[dict[str, Any]]) -> dict[str, Any]:
    counts = {"CRITICAL": 0, "WARNING": 0, "INFO": 0}
    by_code: dict[str, int] = {}
    urls_with_critical = 0
    for row in results:
        has_crit = False
        for f in row.get("findings") or []:
            sev = f["severity"]
            counts[sev] = counts.get(sev, 0) + 1
            by_code[f["code"]] = by_code.get(f["code"], 0) + 1
            if sev == "CRITICAL":
                has_crit = True
        if has_crit:
            urls_with_critical += 1
    return {
        "total_urls": len(results),
        "urls_with_critical": urls_with_critical,
        "counts": counts,
        "by_code": dict(sorted(by_code.items(), key=lambda kv: (-kv[1], kv[0]))),
    }


def compare_snapshots(baseline: dict[str, Any], current: dict[str, Any]) -> dict[str, Any]:
    b_map = {r["id"]: r for r in baseline.get("results") or []}
    c_map = {r["id"]: r for r in current.get("results") or []}
    resolved: list[dict[str, str]] = []
    introduced: list[dict[str, str]] = []
    persistent: list[dict[str, str]] = []

    for uid in sorted(set(b_map) | set(c_map)):
        b_codes = {(f["severity"], f["code"]) for f in (b_map.get(uid, {}).get("findings") or [])}
        c_codes = {(f["severity"], f["code"]) for f in (c_map.get(uid, {}).get("findings") or [])}
        for sev, code in sorted(b_codes - c_codes):
            resolved.append({"id": uid, "severity": sev, "code": code})
        for sev, code in sorted(c_codes - b_codes):
            introduced.append({"id": uid, "severity": sev, "code": code})
        for sev, code in sorted(b_codes & c_codes):
            persistent.append({"id": uid, "severity": sev, "code": code})

    return {
        "baseline_summary": baseline.get("summary", {}),
        "current_summary": current.get("summary", {}),
        "resolved_count": len(resolved),
        "introduced_count": len(introduced),
        "persistent_count": len(persistent),
        "resolved": resolved,
        "introduced": introduced,
        "persistent": persistent,
    }


def run_suite(
    manifest_path: Path,
    origin_ip: str | None,
    insecure: bool,
    delay_ms: int,
    base_host_override: str | None,
    limit: int | None,
) -> dict[str, Any]:
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    primary_host = (base_host_override or manifest["primary_host"]).rstrip("/")
    entries = manifest["urls"][:limit] if limit else manifest["urls"]
    results: list[dict[str, Any]] = []

    for idx, spec in enumerate(entries):
        host = (base_host_override or spec.get("host") or primary_host).rstrip("/")
        url = host + spec["path"]
        try:
            fetched = fetch_with_redirects(url, origin_ip=origin_ip, insecure=insecure)
            md_check = None
            if spec.get("check_md_no_leak") and fetched["final_status"] == 200:
                md_url = url.rstrip("/") + ".md"
                md_status, md_hdrs, md_body = fetch_once(md_url, origin_ip=origin_ip, insecure=insecure)
                md_text = md_body.decode("utf-8", errors="replace")
                md_check = {
                    "status": md_status,
                    "x_robots_tag": ", ".join(md_hdrs.get("x-robots-tag") or []),
                    "has_locked_leak": any(m in md_text for m in PAYWALL_LEAK_MARKERS),
                }
            results.append(evaluate_entry(spec, fetched, primary_host, md_check=md_check))
        except Exception as exc:  # noqa: BLE001
            results.append(
                {
                    "id": spec["id"],
                    "group": spec["group"],
                    "url": url,
                    "first_status": 0,
                    "final_status": 0,
                    "redirect_hops": 0,
                    "findings": [{"severity": "CRITICAL", "code": "FETCH_ERROR", "message": str(exc)}],
                }
            )
        if delay_ms > 0 and idx + 1 < len(entries):
            time.sleep(delay_ms / 1000.0)

    return {
        "generated_at": dt.datetime.now(dt.timezone.utc).isoformat(),
        "manifest": str(manifest_path),
        "primary_host": primary_host,
        "origin_ip": origin_ip or "",
        "summary": summarize_results(results),
        "results": results,
    }


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description="Run hs-manacost.ru >=100-URL SEO regression suite")
    ap.add_argument(
        "--manifest",
        type=Path,
        default=Path(__file__).resolve().parents[2] / "tests/seo-recovery/urls-manifest.json",
    )
    ap.add_argument("--origin-ip", default=None, help="Connect directly to origin IP with SNI/Host header")
    ap.add_argument("--insecure", action="store_true", help="Disable TLS verification (for origin self-signed cert)")
    ap.add_argument("--base-host", default=None, help="Override primary host (disposable fixture)")
    ap.add_argument("--delay-ms", type=int, default=50, help="Polite delay between requests in ms")
    ap.add_argument("--limit", type=int, default=None, help="Optional limit on number of URLs")
    ap.add_argument("--output", type=Path, default=None, help="Write JSON snapshot to path")
    ap.add_argument("--compare", type=Path, default=None, help="Compare run against baseline JSON snapshot")
    ap.add_argument("--fail-on-critical", action="store_true", help="Exit 1 if any CRITICAL finding exists")
    args = ap.parse_args(argv)

    report = run_suite(
        manifest_path=args.manifest,
        origin_ip=args.origin_ip,
        insecure=args.insecure,
        delay_ms=args.delay_ms,
        base_host_override=args.base_host,
        limit=args.limit,
    )

    if args.output:
        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    summary = report["summary"]
    print(
        f"SEO Regression Suite: {summary['total_urls']} URLs | "
        f"CRITICAL={summary['counts']['CRITICAL']} ({summary['urls_with_critical']} URLs) | "
        f"WARNING={summary['counts']['WARNING']} | INFO={summary['counts']['INFO']}"
    )
    for code, count in summary["by_code"].items():
        print(f"  {code}: {count}")

    if args.compare:
        baseline = json.loads(args.compare.read_text(encoding="utf-8"))
        diff = compare_snapshots(baseline, report)
        print(
            f"Diff vs {args.compare}: resolved={diff['resolved_count']} "
            f"introduced={diff['introduced_count']} persistent={diff['persistent_count']}"
        )

    if args.fail_on_critical and summary["counts"]["CRITICAL"] > 0:
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
