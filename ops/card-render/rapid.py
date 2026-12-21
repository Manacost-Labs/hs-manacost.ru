"""Prepare and verify a single immutable render job on the editorial server."""

import hashlib
import json
import re
import tarfile
from pathlib import Path

OB = Path.home() / "openbot-colab"
PATCH = OB / "cards17/priority"
FULL = Path("/data/hs-cards-stage/ob6162/full")
HERE = Path(__file__).resolve().parent
STATS = {
    "cost": "48",
    "attack": "47",
    "health": "45",
    "armor": "292",
    "durability": "187",
}
SIZES = {
    "normal.webp": (1200, 1819),
    "normal_512.webp": (512, 776),
    "normal_256.webp": (256, 388),
}


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def catalog():
    with tarfile.open(OB / "code.tgz") as t:
        book = json.load(t.extractfile("data/cards.json"))
    book.update(json.loads((PATCH / "updated.json").read_bytes()))
    return book


def plan(book, changes, article=False):
    require(isinstance(changes, list) and 1 <= len(changes) <= 500, "batch size")
    names = {}
    for cid, card in book.items():
        names.setdefault((card.get("name_en") or "").strip().casefold(), []).append(cid)
    result = {}
    for row in changes:
        require(
            isinstance(row, dict)
            and not row.keys()
            - STATS.keys()
            - {
                "base",
                "definition",
                "name_en",
                "id",
                "text_en",
                "text_ru",
                "name_ru",
                "highlight",
            },
            "unknown field",
        )
        cid = row.get("id")
        if "definition" in row:
            new = row["definition"]
            require(
                isinstance(new, dict)
                and cid not in book
                and new.get("id") == cid
                and type(new.get("dbf")) is int
                and new["dbf"] > 0
                and isinstance(new.get("tags"), dict)
                and all(k.isdigit() and type(v) is int for k, v in new["tags"].items())
                and all(
                    isinstance(new.get(k), str)
                    for k in ("name_ru", "name_en", "text_ru")
                ),
                "invalid definition",
            )
            if "portrait_png" in new:
                from worker import portrait_image

                portrait_image(new["portrait_png"])
            book = {**book, cid: new}
            names.setdefault(new["name_en"].strip().casefold(), []).append(cid)
        name = row.get("name_en", "").strip().casefold()
        if cid is None:
            options = names.get(name, [])
            require(
                name and len(options) == 1, f"specify id for {name}: {options[:10]}"
            )
            cid = options[0]
        require(
            isinstance(cid, str)
            and re.fullmatch("[a-zA-Z0-9_]{2,40}", cid)
            and cid in book
            and cid not in result,
            f"unknown or duplicate id {cid}",
        )
        card = dict(book[cid], tags=book[cid]["tags"].copy())
        require(
            card["id"] == cid and (not name or cid in names.get(name, [])), "identity"
        )
        require(
            article
            or not (cid.startswith(("BG", "TB_Bacon")) or card["tags"].get("1440")),
            "BG article only",
        )
        require("text_en" not in row or "text_ru" in row, "Russian translation needed")
        for key in ("text_ru", "text_en", "name_ru"):
            if key in row:
                require(isinstance(row[key], str) and len(row[key]) <= 2048, key)
                card[key] = row[key]
        require(card.get("name_ru", "").strip(), "missing ruRU name")
        if "text_ru" in row:
            card["text_builder"] = 0
        for key in STATS.keys() & row.keys():
            require(type(row[key]) is int and 0 <= row[key] <= 999, key)
            card["tags"][STATS[key]] = row[key]
        if "highlight" in row:
            require(
                article
                and isinstance(row["highlight"], dict)
                and all(
                    k in ("name", "cost", "attack", "health", "text", "tier")
                    and v in ("changed", "buff", "nerf")
                    for k, v in row["highlight"].items()
                ),
                "invalid highlight",
            )
        result[cid] = card
    return result


def verify(root, cards, article=False):
    versions = {}
    for cid in cards:
        for name in ["article.webp"] if article else SIZES:
            path = root / cid / name
            require(
                path.is_file()
                and not path.is_symlink()
                and 0 < path.stat().st_size <= 16000000,
                str(path),
            )
            from PIL import Image

            with Image.open(path, formats=["WEBP"]) as im:
                require(
                    im.mode == "RGBA"
                    and not im.is_animated
                    and (
                        im.width == 448 and 300 <= im.height <= 1200
                        if article
                        else im.size == SIZES[name]
                    ),
                    str(path),
                )
                alpha = im.getchannel("A")
                require(alpha.getextrema() == (0, 255), "empty or opaque")
                if name == "normal_512.webp":
                    line = (
                        alpha.crop((0, 582, 512, 583))
                        .point(lambda a: 255 if a >= 128 else 0)
                        .getbbox()
                    )
                    require(line and 403 <= line[2] - line[0] <= 405, f"frame {cid}")
            if name == "normal.webp":
                versions[cid] = hashlib.sha1(path.read_bytes()).hexdigest()[:12]
    return versions


def indexes(index, heights, versions):
    index, heights = index.copy(), heights.copy()
    for cid, version in versions.items():
        require(
            re.fullmatch("[0-9a-f]{12}", version)
            and heights.setdefault(version, 776) == 776,
            "invalid version",
        )
        index[cid] = version + "#frame404"
    return index, heights


def tooltip(data, cards):
    by_id, by_name = data["by_id"], data["by_name"]
    for cid, card in cards.items():
        name = card["name_ru"]
        image = f"https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/{cid}.png"
        entry = by_id.get(
            cid,
            {
                "img": image,
                "rarity": {2: "common", 3: "rare", 4: "epic", 5: "legendary"}.get(
                    card["tags"].get("203"), "common"
                ),
            },
        )
        require(entry["img"].endswith("/" + cid + ".png"), f"tooltip conflict {cid}")
        alias = str(card["dbf"])
        require(by_id.get(alias, entry)["img"] == entry["img"], f"alias conflict {cid}")
        if entry.get("name") != name:
            for form, item in list(by_name.items()):
                if item["img"] == entry["img"]:
                    del by_name[form]
        entry = dict(entry, name=name)
        by_id[cid] = by_id[alias] = entry
        by_name.setdefault(name.lower(), entry)


def unpack(archive, target, cards, article):
    import tempfile
    import zipfile

    expected = {
        cid + "/" + f for cid in cards for f in (["article.webp"] if article else SIZES)
    }
    with (
        tempfile.TemporaryDirectory(dir=target.parent) as tmp,
        zipfile.ZipFile(archive) as z,
    ):
        root = Path(tmp) / "files"
        for info in z.infolist():
            require(
                info.filename in expected and 0 < info.file_size <= 16000000,
                "archive member",
            )
            expected.remove(info.filename)
            path = root / info.filename
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(z.read(info))
        require(not expected, "incomplete batch")
        versions = verify(root, cards, article)
        root.rename(target)
        return versions


def stage(job, cards, versions):
    wp = HERE.parents[1] / "wordpress"
    lib = wp / "mu-plugins/hs-card-library"
    dictionary = wp / "plugins/hs-tooltip/hs_dictionary.json"
    files = [lib / "renders.json", lib / "render-heights.json"]
    index, heights = indexes(*(json.loads(p.read_bytes()) for p in files), versions)
    out = job / "wordpress"
    out.mkdir(exist_ok=True)
    for path, data in zip(files, [index, heights]):
        (out / path.name).write_text(json.dumps(data, indent=2, sort_keys=True) + "\n")
    data = json.loads(dictionary.read_bytes())
    tooltip(data, cards)
    (out / dictionary.name).write_text(
        json.dumps(data, ensure_ascii=False, separators=(",", ":")).replace("/", "\\/")
    )
    release = {}
    for cid, version in versions.items():
        sizes = {
            ("full" if w == 1200 else str(w)): {"file": f, "width": w, "height": h}
            for f, (w, h) in SIZES.items()
        }
        release[cid] = {"key": cid, "v": version, "frame404": version, "sizes": sizes}
    (job / "release.json").write_text(json.dumps(release, sort_keys=True))
