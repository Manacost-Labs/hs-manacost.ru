"""Send new traffic warnings to the owner's existing Telegram channel, each at most once a day."""

import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

PANEL = "https://stats.manacost.app/audience-quality"
KEEP = 3 * 86400


def fresh(alarms, sent):
    return [a for a in alarms if a["id"] not in sent]


def message(alarms):
    lines = ["Трафик hs-manacost.ru. Предупреждение само никого не блокирует."]
    lines += [f"\n{a['title']}\n{a['text']}" for a in alarms[:8]]
    if len(alarms) > 8:
        lines.append(f"\nИ ещё {len(alarms) - 8}.")
    return "\n".join([*lines, "", PANEL])[:4000]


def send(token, chat, text):
    body = urllib.parse.urlencode({"chat_id": chat, "text": text, "disable_web_page_preview": "true"}).encode()
    try:
        with urllib.request.urlopen(f"https://api.telegram.org/bot{token}/sendMessage", body, timeout=20) as response:
            response.read()
    except (OSError, urllib.error.URLError) as error:
        # The address holds the token, so the error itself must not reach the journal.
        raise SystemExit(f"Telegram failed: {type(error).__name__}") from None


def main(alarms_path, sent_path, deliver=send):
    now = int(time.time())
    sent = json.loads(sent_path.read_text(encoding="utf-8")) if sent_path.exists() else {}
    alarms = fresh(json.loads(alarms_path.read_text(encoding="utf-8")), sent)
    if not alarms:
        return 0
    token = os.environ.get("NOTIFY_TELEGRAM_BOT_TOKEN") or os.environ["TELEGRAM_BOT_TOKEN"]
    chat = os.environ.get("NOTIFY_TELEGRAM_CHAT_ID") or os.environ["TELEGRAM_CHAT_ID"]
    warnings = [item for item in alarms if item.get("kind") != "digest"]
    parcels = [([item], f"{item['text']}\n\n{PANEL}"[:4000]) for item in alarms if item.get("kind") == "digest"]
    sent = {k: at for k, at in sent.items() if at > now - KEEP}
    for items, text in parcels + ([(warnings, message(warnings))] if warnings else []):
        deliver(token, chat, text)
        # Remembered at once: a failure of the next message must not repeat this one every hour.
        sent |= {item["id"]: now for item in items}
        sent_path.write_text(json.dumps(sent, ensure_ascii=False), encoding="utf-8")
    print(f"Sent {len(alarms)} messages")
    return len(alarms)


if __name__ == "__main__":
    main(Path(sys.argv[1]), Path(sys.argv[2]))
