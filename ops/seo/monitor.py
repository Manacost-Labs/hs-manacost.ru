#!/usr/bin/env python3
"""Read public HTML, RSS and XML only. Run daily or weekly with a shared checkpoint."""

import argparse
import hashlib
import http.client
import json
import re
import sys
import time
import xml.etree.ElementTree as ET
from email.utils import parsedate_to_datetime
from pathlib import Path
from urllib.parse import quote, unquote, urljoin, urlsplit
from urllib.robotparser import RobotFileParser

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / ".agents/skills/wordpress-seo-editorial/scripts"))
from audit_seo_hosts import PRIMARY_HOST, SeoParser

SITE = "https://" + PRIMARY_HOST
AGENT = "ManacostSEOCheckBot/1.0"
ROOT = "/sitemap.xml"
MAX_BYTES = 5_000_000
MAX_PATHS = 100_000


def internal(value, base="/"):
    """Keep only clean public permalinks. Never use discovered authorities for transport."""
    if not value or len(value) > 1024 or any(c in value for c in "\\\r\n\t"):
        return None
    try:
        url = urlsplit(urljoin(SITE + base, value))
        path = unquote(url.path, errors="strict")
    except ValueError:
        return None
    if url.scheme != "https" or url.netloc != PRIMARY_HOST or "//" in path:
        return None
    if not re.fullmatch(r"/[\w/«»—№\u200e-]*(?:\.html?|\.xml|\.txt)?|/patches/\d+(?:\.\d+)+/", path):
        return None
    if re.search(r"/(?:wp-[^/]*|logout|login|register|admin|cart|checkout|my-account|xmlrpc)(?:/|$)", path, re.I):
        return None
    if url.query:
        games = path == "/battleground/games/" and re.fullmatch(r"(hero|type)=[a-zA-Z0-9_-]+", url.query)
        deck = re.fullmatch(r"/deck-archetype/[\w-]+/", path) and re.fullmatch(r"hs_mode=(standart|volnyj|tavern)", url.query)
        if not (games or deck):
            return None
    # Keep the canonical casing of WordPress percent-encoded slugs.
    encoded = re.sub(r"%[A-F0-9]{2}", lambda m: m.group().lower(), quote(path))
    return encoded + ("?" + url.query if url.query else "")


def fetch(path):
    if internal(SITE + path) != path:
        raise ValueError("invalid checkpoint path")
    conn = http.client.HTTPSConnection(PRIMARY_HOST, timeout=12)
    try:
        conn.request("GET", path, headers={"User-Agent": AGENT})
        response = conn.getresponse()
        headers = {key.lower(): value for key, value in response.getheaders()}
        body = response.read(MAX_BYTES + 1) if response.status == 200 else b""
        if len(body) > MAX_BYTES:
            raise ValueError("oversized response")
        return response.status, headers, body.decode("utf-8-sig", "replace")
    finally:
        conn.close()


class Page(SeoParser):
    def __init__(self):
        super().__init__()
        self.descriptions = []
        self.links = []
        self.in_head = True

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag == "body":
            self.in_head = False
        if self.in_head:
            super().handle_starttag(tag, attrs)
            if tag == "meta" and (values.get("name") or "").lower() == "description":
                self.descriptions.append(values.get("content") or "")
        rel = (values.get("rel") or "").lower().split()
        if tag == "a" and values.get("href") and not {"nofollow", "sponsored"} & set(rel):
            self.links.append(values["href"])


def inspect_page(row, body, headers, fingerprints):
    page = Page()
    page.feed(body)
    page.close()
    if page.canonicals != [row["url"]]:
        row["issues"].append("canonical")
    robots = " ".join(page.robots + [headers.get("x-robots-tag", "")])
    if re.search(r"\b(noindex|none)\b", robots, re.I):
        row["issues"].append("noindex")
    if re.search(r"\bnofollow\b", robots, re.I):
        row["issues"].append("nofollow")
    for field, values in (("title", page.titles), ("description", page.descriptions)):
        if len(values) != 1 or not values[0].strip():
            row["issues"].append(field)
            continue
        normalized = " ".join(values[0].casefold().split())
        key = field + hashlib.sha256(normalized.encode()).hexdigest()
        first = fingerprints.setdefault(key, row["url"])
        if first != row["url"]:
            row["issues"].append("duplicate_" + field)
            row.setdefault("duplicates", {})[field] = first
    return page.links


def discover(kind, body):
    if "<!DOCTYPE" in body.upper():
        raise ValueError("unexpected doctype")
    root = ET.fromstring(body)
    if kind == "feed":
        return "page", [node.text for node in root.findall("./channel/item/link")][:20]
    name = root.tag.split("}")[-1]
    if name not in ("sitemapindex", "urlset"):
        raise ValueError("unexpected root")
    child = "sitemap" if name == "sitemapindex" else "url"
    return ("map" if child == "sitemap" else "page"), [
        item.findtext("{*}loc") for item in root.findall("{*}" + child)
    ]


def retry_delay(value):
    try:
        return max(60, int(value) if value.isdecimal() else parsedate_to_datetime(value).timestamp() - time.time())
    except (ValueError, TypeError, OverflowError):
        return 300


def scan(mode, state, limit):
    weekly = mode == "weekly"
    if time.time() < state.get("resume_at", 0):
        return [{"url": state["limited_url"], "kind": "backoff", "status": None, "issues": ["backoff"]}]
    state.pop("resume_at", None)
    state.pop("limited_url", None)
    cycle = state.setdefault("weekly", {}) if weekly else {}
    pending = cycle.setdefault("pending", {})
    targets = cycle.setdefault("targets", {})
    seen = set(cycle.get("seen", []))
    fingerprints = cycle.setdefault("metadata", {})
    robots = RobotFileParser()
    rows = []
    deadline = time.monotonic() + 1500

    def enqueue(path, kind, source):
        if path not in seen and path not in pending and path not in targets:
            if len(seen) + len(pending) + len(targets) >= MAX_PATHS:
                raise ValueError("cycle capacity")
            queue = targets if kind == "link" else pending
            queue[path] = [kind, source]

    post_maps, checked_maps, mapped = set(), set(), set()
    for index in range(limit):
        # Reserve one request in four for non-sitemap links, even on large sites.
        queue = targets if targets and (not pending or index % 4 == 0) else pending
        delay = max(3, robots.crawl_delay(AGENT) or 0)
        if index and (not queue or delay >= deadline - time.monotonic()):
            break
        path = next(iter(queue)) if index else "/robots.txt"
        kind, source = queue[path] if index else ("robots", None)
        row = {"url": SITE + path, "status": None, "issues": [], "kind": kind}
        if source:
            row["source"] = SITE + source
        rows.append(row)
        if index and not robots.can_fetch(AGENT, SITE + path):
            row["issues"].append("disallowed")
            del queue[path]
            seen.add(path)
            continue
        if index:
            time.sleep(delay)
        try:
            status, headers, body = fetch(path)
            row["status"] = status
            if status == 429:
                row["issues"].append("rate_limited")
                state["limited_url"] = row["url"]
                state["resume_at"] = time.time() + retry_delay(headers.get("retry-after", ""))
                break
            if index:
                del queue[path]
                seen.add(path)
            if status != 200:
                row["issues"].append("http_status")
                if not index:
                    break
                continue
            if kind == "robots":
                robots.parse(body.splitlines())
                if not robots.can_fetch(AGENT, SITE + "/"):
                    row["issues"].append("robots_block")
                    break
                if (robots.crawl_delay(AGENT) or 0) >= 1500:
                    row["issues"].append("crawl_delay_exceeds_budget")
                    break
                maps = robots.site_maps() or []
                if SITE + ROOT not in maps:
                    row["issues"].append("missing_sitemap")
                enqueue(ROOT, "map", path)
                if not weekly:
                    enqueue("/feed/", "feed", path)
                child, links = "map", maps
            elif kind in ("map", "feed"):
                child, links = discover(kind, body)
                row["entries"] = len(links)
                if not links:
                    row["issues"].append("empty_" + kind)
                if not weekly and kind == "map":
                    locations = {internal(link) for link in links}
                    if child == "map":
                        post_maps.update(loc for loc in locations if loc and re.fullmatch(r"/sitemap-pt-post-[0-9]+\.xml", loc))
                        if path == ROOT and not post_maps:
                            row["issues"].append("missing_post_maps")
                        for loc in sorted(post_maps):
                            enqueue(loc, "map", path)
                    elif path in post_maps:
                        checked_maps.add(path)
                        mapped.update(locations)
                    if None in locations:
                        row["issues"].append("invalid_location")
                    continue
            elif kind == "page":
                links = inspect_page(row, body, headers, fingerprints)
                child = "link"
                if not weekly:
                    continue
            else:
                continue  # Internal link targets need only a status, never a recursive crawl.
            for link in links:
                target = internal(link, path)
                if not target or (child == "map" and not target.endswith(".xml")):
                    if child != "link" and "invalid_location" not in row["issues"]:
                        row["issues"].append("invalid_location")
                    continue
                if child == "link" and target.endswith((".xml", ".txt")):
                    continue
                enqueue(target, child, path)
        except (OSError, http.client.HTTPException):
            row["issues"].append("network")
            break
        except (ValueError, ET.ParseError, AssertionError):
            row["issues"].append("invalid_" + kind)
            if path in queue:
                del queue[path]
                seen.add(path)
            if not index:
                break
    if not weekly and post_maps:
        if checked_maps != post_maps or pending:
            rows[0]["issues"].append("incomplete_daily_scan")
        elif mapped:
            for row in rows:
                if row["kind"] == "page" and row["status"] == 200 and not row["issues"] and internal(row["url"]) not in mapped:
                    row["issues"].append("missing_from_sitemap")
    cycle["seen"] = sorted(seen)
    if weekly and not pending and not targets:
        state.pop("weekly", None)
    return rows


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=["daily", "weekly"])
    parser.add_argument("--state", type=Path, required=True)
    parser.add_argument("--report", type=Path, required=True)
    args = parser.parse_args()
    state = json.loads(args.state.read_text()) if args.state.exists() else {}
    rows = scan(args.mode, state, 240 if args.mode == "weekly" else 64)
    summary = {"mode": args.mode, "checked_at": time.time(), "rows": len(rows),
               "failed": sum(bool(row["issues"]) for row in rows),
               "weekly_pending": sum(len(state.get("weekly", {}).get(k, {})) for k in ("pending", "targets")),
               "resume_at": state.get("resume_at")}
    args.state.write_text(json.dumps(state))
    args.report.write_text(json.dumps({**summary, "results": rows}, indent=2))
    print(json.dumps(summary))
    return int(bool(summary["failed"] or not rows))


if __name__ == "__main__":
    sys.exit(main())
