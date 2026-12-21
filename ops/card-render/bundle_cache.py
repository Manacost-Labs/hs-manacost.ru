"""Pinned Unity bundles. The dispatcher packs small files, Colab fetches misses."""

import fcntl
import hashlib
import json
import re
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

REV = "4633f40df55a96bce850843e4646b5c3e4cdc30e"
INVENTORY = "1799a3cdc96844865e1b38efd8a22d21a97ec73e2c6a037931e0fd98a2e54e0f"
BASE = (
    "https://huggingface.co/datasets/Zulut/hearthstone-assets/resolve/" + REV + "/OSX/"
)
DATA = Path("/content/hs-assets/OSX")


# Shared frame dependencies observed across the frame404 reference batch.
COMMON = {
    "essential_base_box_global-material-0.unity3d",
    "essential_base_box_global-mesh-0.unity3d",
    "essential_base_box_global-texture-0.unity3d",
    "essential_base_cm_global-prefab-0.unity3d",
    "essential_base_global-content-0.unity3d",
    "essential_base_global-material-0.unity3d",
    "essential_base_global-mesh-0.unity3d",
    "essential_base_global-prefab-0.unity3d",
    "essential_base_global-prefab-1.unity3d",
    "essential_base_global-shader-0.unity3d",
    "essential_base_global-texture-0.unity3d",
    "essential_base_global-texture-1.unity3d",
    "essential_base_global-texture-2.unity3d",
    "essential_base_global-texture-3.unity3d",
    "essential_base_hero_01bn_global-content-0.unity3d",
    "essential_base_kelthuzad_global-content-0.unity3d",
    "essential_base_qualityhigh_box_global-content-0.unity3d",
    "essential_base_qualityhigh_global-content-0.unity3d",
    "essential_base_qualitylow_box_global-content-0.unity3d",
    "essential_base_qualitylow_global-content-0.unity3d",
    "initial_base_global-4bbced1c-texture-3.unity3d",
    "initial_base_global-4bbced1c-texture-4.unity3d",
    "initial_base_global-4bbced1c-texture-5.unity3d",
    "initial_base_global-8411aad9-texture-3.unity3d",
    "initial_base_global-8411aad9-texture-4.unity3d",
    "initial_base_global-910a3655-material-0.unity3d",
}


def inventory(path):
    if not path.exists() or hashlib.sha256(path.read_bytes()).hexdigest() != INVENTORY:
        import requests

        url = f"https://huggingface.co/api/datasets/Zulut/hearthstone-assets/tree/{REV}/OSX?limit=1000"
        entries = {}
        for _ in range(6):
            if not url.startswith(
                "https://huggingface.co/api/datasets/Zulut/hearthstone-assets/tree/"
            ):
                raise ValueError("unexpected inventory page")
            r = requests.get(url, timeout=(5, 15))
            r.raise_for_status()
            for item in r.json():
                entries[item["path"][4:]] = [item["size"], item.get("lfs", item)["oid"]]
            url = r.links.get("next", {}).get("url")
            if not url:
                break
        raw = json.dumps(entries, sort_keys=True).encode()
        if hashlib.sha256(raw).hexdigest() != INVENTORY:
            raise ValueError("unexpected asset revision")
        tmp = path.with_suffix(".tmp")
        tmp.write_bytes(raw)
        tmp.replace(path)
    return json.loads(path.read_bytes())


def valid(raw, record):
    size, oid = record
    if len(raw) != size:
        return False
    if len(oid) == 64:
        return hashlib.sha256(raw).hexdigest() == oid
    return hashlib.sha1(f"blob {size}\0".encode() + raw).hexdigest() == oid


def fetch(root, name, entries):
    if name not in entries:
        return
    if not re.fullmatch(r"[a-zA-Z0-9_-]+[a-zA-Z0-9._-]*", name):
        raise ValueError("bundle name")
    path = root / name
    with (root / (name + ".lock")).open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if path.exists() and valid(path.read_bytes(), entries[name]):
            return
        import requests
        from urllib3.exceptions import HTTPError

        for attempt in range(3):
            delay = 2**attempt
            try:
                with requests.get(
                    BASE + name, timeout=(6, 30), stream=True
                ) as response:
                    if response.status_code == 200:
                        raw = response.raw.read(
                            entries[name][0] + 1, decode_content=True
                        )
                        if valid(raw, entries[name]):
                            tmp = root / (name + ".part")
                            tmp.write_bytes(raw)
                            tmp.replace(path)
                            return
                    elif response.status_code == 429:
                        hint = response.headers.get("Retry-After", "")
                        if hint.isdigit():
                            if int(hint) > 30:
                                break
                            delay = max(delay, int(hint))
                    elif response.status_code < 500:
                        break
            except (requests.RequestException, HTTPError, OSError):
                pass
            if attempt < 2:
                time.sleep(delay)
        raise RuntimeError("bundle unavailable: " + name)


def prefetch(root, names, entries, threads=6):
    with ThreadPoolExecutor(threads) as pool:
        list(pool.map(lambda name: fetch(root, name, entries), sorted(set(names))))


def definitions(index, ids):
    return {
        b
        for b, objects in index.items()
        if b.startswith("carddef_")
        and any(t == "GameObject" and n in ids for _, t, n in objects)
    }


def install(card, ids):
    from hsr import assets

    entries = inventory(Path("/content/inventory.json"))
    original = assets._load_one
    checked = set()

    def load(name):
        if name not in checked:
            try:
                fetch(DATA, name, entries)
            except Exception as error:
                # The engine catches Exception to skip optional decorations.
                # A failed transfer must never become a valid render.
                raise SystemExit("missing required bundle") from error
            checked.add(name)
        return original(name)

    assets._load_one = load
    index = assets.name_index()
    if not ids:
        assets.closure([card.prefab_bundle("Card_Hand_Ally")])
        return
    prefetch(DATA, definitions(index, set(ids)), entries, 4)
    guids = set()
    for cid in ids:
        try:
            guid = card.carddef(cid)["m_PortraitTexturePath"].split(":")[-1]
            if guid:
                guids.add(guid)
        except KeyError:
            continue
    prefetch(
        DATA,
        [b for b, rows in index.items() if any(p in guids for p, _, _ in rows)],
        entries,
        4,
    )
