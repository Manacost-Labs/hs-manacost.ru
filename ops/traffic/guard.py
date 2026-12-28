"""Write the address lists for the protection rules of nginx. A list changes nothing until nginx is reloaded.

Run as root after each agreed change of "refuse" in networks.json:
python3 -B -s -m ops.traffic.guard /etc/nginx/hs-traffic
The rules themselves are in ops/nginx/traffic-networks-http.conf, their switches in mode.conf beside the lists.
"""

import argparse
import ipaddress
import json
import sqlite3
from collections import defaultdict
from pathlib import Path

from .networks import CURATED, REMOTE, TRUSTED, kind
from .report import infrastructure, save

# A wider block in the refused list means broken source data: the largest real one is a /14.
WIDEST = {4: 12, 6: 20}
# From here ChatGPT opens a page for a person who has just asked about it.
CHATGPT = "https://openai.com/chatgpt-user.json"


def routes(db):
    """{asn: [prefixes]} and {asn: kind} for every announced network."""
    prefixes, kinds = defaultdict(list), {}
    for first, last, asn, name, category in db.execute(
            "SELECT start, stop, route.asn, name, category FROM route LEFT JOIN owner USING(asn)"):
        first, last = (ip.ipv4_mapped or ip for ip in map(ipaddress.IPv6Address, (first, last)))
        prefixes[asn].extend(ipaddress.summarize_address_range(first, last))
        kinds[asn] = kind(asn, name, category)
    return prefixes, kinds


def text(table):
    """Lines of an nginx geo block: prefix and value."""
    return "".join(f"{net} {value};\n" for value, nets in table.items() for version in (4, 6)
                   for net in ipaddress.collapse_addresses(n for n in map(ipaddress.ip_network, nets) if n.version == version))


def lists(db, feeds, own):
    prefixes, kinds = routes(db)
    refused = {int(asn): prefixes[int(asn)] for asn in CURATED["refuse"]}
    for asn, nets in refused.items():
        if not nets or any(net.prefixlen < WIDEST[net.version] for net in nets):
            raise SystemExit(f"AS{asn}: no addresses or a block too wide, nothing is written")
    known = list(own)
    for robot in CURATED["robots"]:
        if robot["group"] in TRUSTED:
            published = [feeds.get(url, {}).get("nets") for url in robot.get("ranges", ())]
            announced = [net for asn in robot.get("asn", ()) for net in prefixes[asn]]
            if not all(published) or not (published or announced):
                raise SystemExit(f"{robot['name']}: a list of addresses is missing, nothing is written")
            known += [net for nets in (*published, announced) for net in nets]
    return {"refuse": text(refused), "known": text({1: known}), "chatgpt": text({1: feeds[CHATGPT]["nets"]}),
            "remote": text({asn: nets for asn, nets in prefixes.items() if kinds[asn] in REMOTE})}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("target", type=Path)
    parser.add_argument("--state", type=Path, default=Path("/var/lib/hs-traffic-quality"))
    parser.add_argument("--site", type=Path, default=Path(__file__).resolve().parents[2] / "config/network.json")
    args = parser.parse_args()
    db = sqlite3.connect(f"file:{args.state}/networks.sqlite?mode=ro", uri=True)
    feeds = json.loads((args.state / "robots.json").read_text(encoding="utf-8"))
    for name, content in lists(db, feeds, infrastructure(args.site)).items():
        save(args.target / f"{name}.conf", content, 0o644)
        print(f"{name}.conf: {content.count(chr(10))} prefixes")


if __name__ == "__main__":
    main()
