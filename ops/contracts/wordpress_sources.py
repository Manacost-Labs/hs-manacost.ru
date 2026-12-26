"""One source manifest for WordPress contract and quality checks."""
from __future__ import annotations

import json
import re
from collections.abc import Iterator
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
EXCLUDED = frozenset({"docs", "test", "tests", "test-fixtures", "vendor", "node_modules"})


def source_roots() -> list[Path]:
    manifest = json.loads((ROOT / "config/wordpress-plugins.json").read_text(encoding="utf-8"))
    roots = [ROOT / "wordpress/mu-plugins"]
    for plugin in manifest["plugins"]:
        if plugin["status"] != "active" or plugin["origin"] not in {"custom", "legacy"}:
            continue
        slug = plugin["slug"]
        if not re.fullmatch(r"[a-zA-Z0-9._-]+", slug) or slug in {".", ".."}:
            raise ValueError(f"Invalid WordPress plugin slug {slug!r}")
        roots.append(ROOT / "wordpress/plugins" / slug)
    return roots


def is_source(path: Path, root: Path, suffixes: tuple[str, ...] = (".php",)) -> bool:
    return (path.suffix in suffixes and path.is_relative_to(root)
            and not EXCLUDED.intersection(path.relative_to(root).parts))


def php_files(roots: list[Path]) -> Iterator[str]:
    for root in roots:
        if not root.is_dir():
            raise FileNotFoundError(f"Missing WordPress source root {root.relative_to(ROOT)}")
        for path in sorted(root.rglob("*.php")):
            if is_source(path, root):
                yield path.relative_to(ROOT).as_posix()
