"""Refresh the normal WebP index offline from saved API pages or directly with curl."""
import json
import re
import subprocess
import sys
import time
from pathlib import Path

target = Path(__file__).resolve().parents[2] / "wordpress/mu-plugins/hs-card-library/renders.json"
base = "https://api.hs-manacost.ru/v1"
heights = {}


def record_height(variant, digest):
    image = variant["512"]
    height = image["height"]
    if image["width"] != 512 or not isinstance(height, int) or not 1 <= height <= 4096:
        raise ValueError(image)
    if heights.setdefault(digest, height) != height:
        raise ValueError(digest)


index = {}
bg = {}
finishes = {"golden": {}, "signature": {}, "diamond": {}}
page = 1
while True:
    url = f"{base}/cards?has_render=normal&per_page=100&include=renders&page={page}"
    raw = ((Path(sys.argv[1]) / f"{page}.json").read_bytes() if len(sys.argv) > 1
           else subprocess.check_output(["curl", "-fsS", "--retry", "2", url]))
    payload = json.loads(raw)
    for card in payload["data"]:
        key = card["id"]
        if card.get("battlegrounds") or key.startswith("BG"):
            if str(card.get("dbf", "")).isdigit():
                bg[str(card["dbf"])] = key
            for kind in ("normal", "golden"):
                variant = card["renders"].get(kind)
                if not variant:
                    continue
                rid, filename = variant["256"]["url"].split("/")[-2:]
                if kind == "golden" and rid == key:
                    continue
                digest = filename.split("?v=")[-1]
                if not re.fullmatch(r"[a-zA-Z0-9_]{2,40}", rid) or not re.fullmatch("[a-f0-9]{12}", digest):
                    raise ValueError(rid)
                for size, suffix in (("256", "_256"), ("512", "_512"), ("full", "")):
                    if variant[size]["url"] != f"{base}/renders/{rid}/{kind}{suffix}.webp?v={digest}":
                        raise ValueError(rid)
                record_height(variant, digest)
                bg[rid] = ("g" if kind == "golden" else "") + digest
            continue
        normal = card["renders"]["normal"]
        version = normal["full"]["url"].split("?v=")[-1]
        fragment = "#frame404" if normal["256"]["url"].endswith("#frame404") else ""
        if fragment and (key.startswith("TB_Bacon") or card.get("tavern_tier") is not None
                         or any((normal[str(w)]["width"], normal[str(w)]["height"]) != (w, h)
                                for w, h in ((256, 388), (512, 776)))):
            raise ValueError(key)
        if normal["full"]["url"] != f"{base}/renders/{key}/normal.webp?v={version}":
            raise ValueError(key)
        if (key in index or not re.fullmatch(r"[a-zA-Z0-9_]{2,40}", key)
                or not re.fullmatch(r"[0-9a-f]{12}", version)
                or any(normal[size]["url"] != f"{base}/renders/{key}/normal_{size}.webp?v={version}{fragment}"
                       for size in ("256", "512"))):
            raise ValueError(key)
        record_height(normal, version)
        index[key] = version + fragment
        for kind, known in finishes.items():
            variant = card["renders"].get(kind)
            if not variant:
                continue
            digest = variant["512"]["url"].split("?v=")[-1]
            if not re.fullmatch("[a-f0-9]{12}", digest):
                raise ValueError(key)
            for size, suffix in (("256", "_256"), ("512", "_512"), ("full", "")):
                if variant[size]["url"] != f"{base}/renders/{key}/{kind}{suffix}.webp?v={digest}":
                    raise ValueError(key)
            known[key] = digest
    if not payload["pagination"]["has_next"]:
        break
    page += 1
    if len(sys.argv) == 1:
        time.sleep(0.3)
if "CS2_029" not in index or "VAC_446" not in index:
    raise ValueError("Incomplete index")
if "BG21_025_G" not in bg:
    raise ValueError("Incomplete BG index")
if "EDR_856" in index and not all("EDR_856" in finishes[kind] for kind in ("golden", "signature")):
    raise ValueError("Incomplete finishes")
target.with_name("bg-renders.json").write_text(json.dumps(bg, sort_keys=True, indent=2) + "\n")
target.with_name("finish-renders.json").write_text(json.dumps(finishes, sort_keys=True, indent=1) + "\n")
target.write_text(json.dumps(index, indent=2, sort_keys=True) + "\n")
target.with_name("render-heights.json").write_text(json.dumps(heights, sort_keys=True, indent=2) + "\n")
