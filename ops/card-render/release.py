"""Publish only a reviewed, exact normal batch through the hs-cards store and database."""

import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
from copy import deepcopy
from pathlib import Path

from dispatch import ROOT, digest
from rapid import SIZES, STATS, require, verify

REMOTE = "ovh:hs-media-ns3010276-par/api.hs-manacost.ru/renders"
# The storage does not promise that a replaced file is seen at once. Whoever asks for a
# new stamp too early leaves the previous picture under it in the caches for weeks.
SETTLE = 20


def merge(renders, normal):
    old = renders.get("normal", {})
    require(old.get("key", normal["key"]) == normal["key"], "shared normal key")
    return dict(
        renders,
        normal={**old, **normal, "sizes": {**old.get("sizes", {}), **normal["sizes"]}},
    )


def metadata(row, card, change, normal):
    cid = card["id"]
    if row is None:
        base = change.get("base")
        require(
            isinstance(base, dict)
            and base["card_id"] == cid
            and base["dbf"] == card["dbf"]
            and not base.get("battlegrounds"),
            "missing API base",
        )
        row = dict(
            card_id=cid,
            dbf=card["dbf"],
            name_ru=base["name"]["ru"],
            name_en=base["name"]["en"],
            type=base["type"],
            **{"class": base["class"]},
            rarity=base["rarity"],
            set_code=base["set"],
            collectible=base["collectible"],
            races=base["races"],
            mechanics=base.get("mechanics", []),
            formats=base.get("formats", []),
            cost=base.get("cost"),
            attack=base.get("attack"),
            health=base.get("health"),
            is_battlegrounds=False,
            base=base,
            koloda={},
            renders={},
        )
    row = deepcopy(row)
    require(
        row["dbf"] == card["dbf"]
        and not row["is_battlegrounds"]
        and row.get("tavern_tier") is None
        and not row["base"].get("battlegrounds"),
        "wrong card",
    )
    row["renders"] = merge(row["renders"], normal)
    base = row["base"]
    for field in STATS.keys() & change.keys():
        value = change[field]
        base[field] = value
        base.setdefault("tags", {})[field.upper() if field != "attack" else "ATK"] = (
            value
        )
        if field in ("cost", "attack", "health"):
            row[field] = value
        if field == "cost" and "constructed" in row["koloda"]:
            row["koloda"]["constructed"]["mana_cost"] = value
    if "name_ru" in change:
        row["name_ru"] = base["name"]["ru"] = card["name_ru"]
    for lang in ("ru", "en"):
        if "text_" + lang in change:
            base.setdefault("text", {})[lang] = card["text_" + lang]
            for source in row["koloda"].values():
                if isinstance(source, dict) and isinstance(source.get("text"), dict):
                    source["text"][lang] = card["text_" + lang]

    def clean(text):
        text = re.sub(r"^\[x\]", "", text or "")
        return " ".join(re.sub(r"[$#](?=\d)", "", text.replace("_", " ")).split())

    texts = [(base.get("text") or {}).get("ru")]
    for source in row["koloda"].values():
        if (
            isinstance(source, dict)
            and isinstance(source.get("text"), dict)
            and source["text"].get("ru")
        ):
            texts.append(source["text"]["ru"])
    require(
        all(clean(t) == clean(card.get("text_ru")) for t in texts),
        f"stale translation {cid}",
    )
    require(
        all(
            base.get(k) == card["tags"].get(STATS[k], 0)
            or (base.get(k) is None and not card["tags"].get(STATS[k]))
            for k in STATS
        ),
        f"base stats drift {cid}",
    )
    require(
        row["name_ru"] == card["name_ru"]
        and all(
            row.get(k) is None or row[k] == card["tags"].get(STATS[k], 0)
            for k in ("cost", "attack", "health")
        ),
        f"catalog drift {cid}",
    )
    return row


def write_row(conn, row, insert):
    from psycopg.types.json import Jsonb

    fields = [
        "card_id",
        "dbf",
        "name_ru",
        "name_en",
        "type",
        "class",
        "rarity",
        "set_code",
        "collectible",
        "races",
        "mechanics",
        "formats",
        "cost",
        "attack",
        "health",
        "is_battlegrounds",
        "base",
        "koloda",
        "renders",
    ]
    if insert:
        query = (
            "INSERT INTO cards ("
            + ",".join(fields)
            + ") VALUES ("
            + ",".join(["%s"] * len(fields))
            + ")"
        )
    else:
        fields = ["name_ru", "cost", "attack", "health", "base", "koloda", "renders"]
        query = (
            "UPDATE cards SET "
            + ",".join(f + "=%s" for f in fields)
            + ",updated_at=now() WHERE card_id=%s"
        )
        fields.append("card_id")
    values = [
        Jsonb(row[f]) if f in ("base", "koloda", "renders") else row[f] for f in fields
    ]
    require(conn.execute(query, values).rowcount == 1, "write count")


def transfer(src, dst, listing):
    if src == REMOTE:
        # Keep directory ownership with the caller so cleanup after COMMIT can
        # unlink files downloaded by the privileged rclone wrapper.
        for key in listing.read_text().splitlines():
            cid, _, filename = key.partition("/")
            require(
                re.fullmatch("[a-zA-Z0-9_]{2,40}", cid) and filename in SIZES,
                "invalid key",
            )
            (dst / cid).mkdir(exist_ok=True)
    subprocess.run(
        [
            "sudo",
            "-n",
            "/usr/local/sbin/wordpress-s3-rclone",
            "copy",
            src,
            dst,
            "--checksum",
            "--no-traverse",
            "--files-from",
            listing,
            "--transfers",
            "12",
            "--checkers",
            "12",
            "--s3-no-check-bucket",
            "--stats",
            "0",
            "--retries",
            "2",
            "--max-duration",
            "180s",
            "--timeout",
            "30s",
        ],
        check=True,
        timeout=240,
        umask=0o022,
    )
    if dst == REMOTE:
        time.sleep(SETTLE)


def files(root, keys):
    return {f: digest(root / f) for f in keys if (root / f).is_file()}


def reconcile(actual, before, expected):
    require(
        before.keys() <= actual.keys() <= expected.keys()
        and all(value in (before.get(k), expected[k]) for k, value in actual.items()),
        "unknown S3 state, stop for reconciliation",
    )


def publish(conn, job, approval, copy=transfer):
    require(digest(job / "plan.json") == job.name, "job drift")
    plan = json.loads((job / "plan.json").read_bytes())
    cards = plan["cards"]
    require(
        not plan["article"]
        and 0 < len(cards) <= 100
        and len(plan["changes"]) == len(cards),
        "scope",
    )
    require(
        all(
            re.fullmatch("[a-zA-Z0-9_]{2,40}", cid)
            and not cid.startswith(("BG", "TB_Bacon"))
            and card["id"] == cid
            for cid, card in cards.items()
        ),
        "identity",
    )
    keys = [cid + "/" + f for cid in cards for f in SIZES]
    new = job / "files"
    versions = verify(new, cards)
    expected = files(new, keys)
    require(
        expected == json.loads((job / "verified.json").read_bytes()),
        "unverified or changed batch",
    )
    conn.execute("SET LOCAL lock_timeout='5s'")
    conn.execute("SET LOCAL statement_timeout='30s'")
    require(
        conn.execute("SELECT pg_try_advisory_xact_lock(17122026)").fetchone()[0], "busy"
    )
    require(
        not any(job.parent.glob("*/backup-*/uncertain")),
        "unsettled transfer in publication queue",
    )
    rows = dict(
        conn.execute(
            """SELECT card_id,to_jsonb(cards) FROM cards WHERE card_id=ANY(%s)
          OR renders->'normal'->>'key'=ANY(%s) ORDER BY card_id FOR UPDATE""",
            (list(cards), list(cards)),
        )
    )
    require(rows.keys() <= cards.keys(), "alias")
    after = {}
    previous = set()
    for (cid, card), change in zip(cards.items(), plan["changes"]):
        old = rows.get(cid, {}).get("renders", {}).get("normal")
        if old:
            previous.add(cid)
        v = versions[cid]
        sizes = {
            ("full" if w == 1200 else str(w)): {"file": f, "width": w, "height": h}
            for f, (w, h) in SIZES.items()
        }
        after[cid] = metadata(
            rows.get(cid),
            card,
            change,
            {"key": cid, "v": v, "frame404": v, "sizes": sizes},
        )
    proof = hashlib.sha256(
        json.dumps([job.name, rows, expected], sort_keys=True).encode()
    ).hexdigest()
    print(
        "cards",
        len(cards),
        "inserts",
        len(cards) - len(rows),
        "review",
        proof,
        flush=True,
    )
    if not approval:
        return proof
    require(approval == proof, "stale approval")
    with tempfile.TemporaryDirectory(dir=job) as tmp:
        tmp = Path(tmp)
        listing = tmp / "keys"
        listing.write_text("".join(k + "\n" for k in keys))
        old = tmp / "old"
        old.mkdir()
        copy(REMOTE, old, listing)
        actual = files(old, keys)
        backup = job / ("backup-" + proof)
        if backup.exists():
            require(
                not (backup / "uncertain").exists(),
                "confirm transfer stopped and reconcile S3 before retry",
            )
            saved = json.loads((backup / "journal.json").read_bytes())
            before = saved["before"]
            require(
                saved["rows"] == rows
                and saved["expected"] == expected
                and saved["after"] == after,
                "journal drift",
            )
            reconcile(actual, before, expected)
        else:
            before = actual
            require(
                before.keys() == {cid + "/" + f for cid in previous for f in SIZES},
                "unexpected object set",
            )
            for cid in previous:
                require(
                    hashlib.sha1((old / cid / "normal.webp").read_bytes()).hexdigest()[
                        :12
                    ]
                    == rows[cid]["renders"]["normal"]["v"],
                    "object drift",
                )
            if rows == after and before == expected:
                print("already current")
                return proof
            journal = tmp / "snapshot"
            journal.mkdir()
            old.rename(journal / "files")
            (journal / "journal.json").write_text(
                json.dumps(
                    {
                        "rows": rows,
                        "before": before,
                        "expected": expected,
                        "after": after,
                    }
                )
            )
            journal.rename(backup)
        require(files(backup / "files", keys) == before, "backup drift")
        for cid, row in after.items():
            write_row(conn, row, cid not in rows)
        marker = backup / "uncertain"
        marker.touch(exist_ok=False)
        try:
            copy(new, REMOTE, listing)
            check = tmp / "check"
            check.mkdir()
            copy(REMOTE, check, listing)
            require(files(check, keys) == expected, "S3 verification")
        except (subprocess.TimeoutExpired, KeyboardInterrupt):
            # sudo may have left an active transfer. Do not race it with a restore.
            raise
        except Exception:
            if before:
                listing.write_text("".join(f + "\n" for f in before))
                copy(backup / "files", REMOTE, listing)
                restored = tmp / "restored"
                restored.mkdir()
                copy(REMOTE, restored, listing)
                require(files(restored, before) == before, "restore failed")
            marker.unlink()
            raise
        marker.unlink()
        # A lost COMMIT response is ambiguous. Never undo visible objects blindly.
        # Replaying this job reads committed rows and the exact durable journal.
        conn.commit()
        print("verified objects", len(expected), "backup", backup, flush=True)


if __name__ == "__main__":
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    parser.add_argument("key")
    parser.add_argument("--approve")
    args = parser.parse_args()
    require(re.fullmatch("[0-9a-f]{64}", args.key), "job key")
    sys.path.insert(0, "/srv/hs-cards/jobs")
    from common import db

    with db() as connection:
        publish(connection, ROOT / args.key, args.approve)
