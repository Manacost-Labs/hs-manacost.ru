"""Stage one verified patch in a clean T3 worktree. No external writes or fetches."""
import argparse
import json
import re
from datetime import date
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2] / "wordpress/mu-plugins/hs-expansions"
VERSION = re.compile(r"[0-9]{1,3}\.[0-9]{1,3}(?:\.[0-9]{1,3})?")
API = re.compile(r"api:[a-zA-Z0-9_]+:g?[a-f0-9]{12}(?:#frame404)?")


def prepare(root, version, number, published, cover, cards, expected, arena=""):
    """Fail closed on missing cards, mismatched snapshots or unshipped pictures."""
    if not VERSION.fullmatch(version) or not re.fullmatch(r"[0-9]{7,9}", number):
        raise ValueError("invalid version or source")
    if date.fromisoformat(published).isoformat() != published:
        raise ValueError("invalid date")
    folder = root / "patches"
    index = folder / "index.json"
    catalog = json.loads(index.read_text())
    target = folder / (version + ".json")
    if version in catalog or target.exists() or published < max(p["date"] for p in catalog.values()):
        raise ValueError("existing or out of order patch")
    if not re.fullmatch(r"(?:patches/tiles|art|mini)/[\w.-]+\.(?:jpg|webp|png)", cover):
        raise ValueError("invalid cover")
    from PIL import Image
    with Image.open(root / cover) as image:
        dimensions = list(image.size)
        image.verify()
    ids = set()
    modes = {"arena"} if arena else set()
    for change in cards:
        key, mode = change["id"], change["mode"]
        if not re.fullmatch(r"[a-zA-Z0-9_]+", key) or key in ids or mode not in ("hs", "bg", "arena"):
            raise ValueError("invalid or duplicate card")
        ids.add(key)
        modes.add(mode)
        if not isinstance(change["tribes"], list) or (mode == "hs" and not isinstance(change["classes"], list)):
            raise ValueError("missing filters")
        if mode == "hs" and type(change["standard"]) is not bool:
            raise ValueError("missing format")
        sides = [change["before"], change["after"]]
        if sides[0] == sides[1]:
            raise ValueError("unchanged card")
        for side in sides:
            if side is None:
                continue
            for face in [side] + ([side["gold"]] if "gold" in side else []):
                render = face["render"]
                if not face["name"].strip():
                    raise ValueError("missing translation")
                if API.fullmatch(render):
                    continue
                if not re.fullmatch(r"[a-f0-9]{16}", render):
                    raise ValueError("invalid render")
                with Image.open(folder / "cards" / (render + ".webp")) as image:
                    if image.format != "WEBP" or image.width < 300:
                        raise ValueError("invalid WebP")
                    image.load()
    if not ids or sorted(ids) != sorted(expected):
        raise ValueError("card IDs differ from verified patch notes")
    entry = dict(date=published, url="https://hearthstone.blizzard.com/en-us/news/" + number,
                 article="", modes=sorted(modes), summary="", arena=arena, count=len(ids),
                 cover=[cover, *dimensions])
    snapshot = json.dumps(cards, ensure_ascii=False, separators=(",", ":"), allow_nan=False)
    new_index = json.dumps({version: entry, **catalog}, ensure_ascii=False, indent=2)
    with target.open("x") as stream:
        stream.write(snapshot + "\n")
    temporary = index.with_suffix(".json.new")
    with temporary.open("x") as stream:
        stream.write(new_index + "\n")
    temporary.replace(index)
    return "/patches/" + version + "/"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    print(prepare(ROOT, **json.loads(parser.parse_args().manifest.read_text())))
