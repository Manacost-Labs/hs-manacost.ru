"""Rebuild from cached Russian HearthstoneJSON cards.json snapshots, one per build.
Usage: python3 tests/expansions/build-patches.py .artifacts/data
Input files: <build>.json from https://api.hearthstonejson.com/v1/<build>/ruRU/cards.json
The curated manifest assigns the final available snapshot to each release.
260747 is the reference for the public API index. Generated render-jobs.json
is input for the Manacost Colab renderer. Publish complete, transparent WebPs
named <job key>.webp in patches/cards/ before updating the index.
"""
import hashlib
import json
import re
import sys
from pathlib import Path

OUT = Path(__file__).resolve().parents[2] / "wordpress/mu-plugins/hs-expansions/patches"


def snapshot(folder, build):
    rows = json.loads((folder / f'{build}.json').read_text())
    by_dbf = {row['dbfId']: row for row in rows}
    cards = {}
    for row in rows:
        key = row['id']
        if not re.fullmatch('[a-zA-Z0-9_]+', key) or not row.get('name'):
            continue
        if row.get('battlegroundsNormalDbfId'):
            continue
        if row.get('isBattlegroundsPoolMinion') or row.get('isBattlegroundsPoolSpell') or row.get('battlegroundsTimewarpCard'):
            mode = 'bg'
        elif row.get('collectible') and row.get('set') != 'HERO_SKINS' and row['type'] in ('MINION', 'WEAPON', 'SPELL', 'HERO', 'LOCATION'):
            mode = 'hs'
        else:
            continue
        face = fields(row, mode)
        gold = by_dbf.get(row.get('battlegroundsPremiumDbfId')) if mode == 'bg' else None
        if gold:
            face['gold'] = fields(gold, mode)
        cards[mode, key] = face
    if len(cards) < 3000:
        raise ValueError(f'Incomplete snapshot {build}')
    return cards, {row["id"]: row for row in rows}, by_dbf


def initial_text(raw):
    # Some HSJSON builds concatenate the active and exhausted states after a counter.
    raw = re.split(r'(?<=</i>)\d+(?=[А-ЯЁ<\[])', raw.split('@')[0], maxsplit=1)[0]
    # A bare zero can also introduce a second copy with a different ending.
    # Require the opening phrase to repeat so ordinary numbers survive.
    first, separator, _ = raw.partition('0' + raw[:16])
    if separator and first.rstrip().endswith(('.', '!', '?', ')')):
        return first
    return raw


def clean_text(raw):
    """Keep initial state only. Unknown in-game values must never become invented stats."""
    raw = re.sub(r'<[^>]+>|\[x\]|[#$&]', '', initial_text(raw))
    raw = re.sub(r'\[d\]\s*', '', raw)
    raw = re.sub(r'\(Еще \{\d+\}!\)', '', raw)
    raw = re.sub(r'\{\d+\}', '…', raw)

    def form(match):
        options = match[1].split(',')
        numbers = re.findall(r'\d+|…', raw[:match.start()])
        if not numbers or numbers[-1] == '…' or len(options) != 3:
            return options[-1].strip()
        n = int(numbers[-1])
        if 11 <= n % 100 <= 14:
            return options[2].strip()
        return options[0 if n % 10 == 1 else 1 if 2 <= n % 10 <= 4 else 2].strip()

    return ' '.join(re.sub(r'\|4\(([^()]*)\)', form, raw).split())


def fields(row, mode):
    text = clean_text(row.get('text', ''))
    keys = ['attack', 'health', 'durability', 'techLevel' if mode == 'bg' else 'cost']
    if mode == 'bg' and (row.get('battlegroundsTimewarpCard') or row.get('isBattlegroundsPoolSpell')):
        keys.append('cost')
    return dict(name=row['name'], text=text, **{k: row[k] for k in keys if k in row})


def changes(before, after, legacy_ids=()):
    result = []
    for mode, key in sorted(before.keys() | after.keys()):
        old, new = before.get((mode, key)), after.get((mode, key))
        # Keep published embeds even if state cleanup erased the only difference.
        if old != new or key in legacy_ids:
            result.append(dict(id=key, mode=mode, before=old, after=new))
    result.sort(key=lambda c: (not (c['before'] and c['after']), c['mode'], (c['after'] or c['before'])['name']))
    return result


RENDER_TAGS = {'techLevel': '1440', 'attack': '47', 'health': '45', 'cost': '48', 'durability': '187', 'armor': '292'}


def render_data(row):
    return dict(id=row['id'], name_ru=row['name'], text_ru=row.get('text', ''),
                tags={tag: row[key] for key, tag in RENDER_TAGS.items() if key in row})


def highlights(old, new):
    colors = {}
    if not old:
        return colors
    for field in ('techLevel', 'attack', 'health', 'cost', 'durability', 'text', 'name'):
        if field not in new or new[field] == old.get(field):
            continue
        if isinstance(new[field], str) or field not in old:
            color = 'title' if field == 'name' else 'changed'
        else:
            color = 'buff' if (new[field] < old[field]) == (field in ('cost', 'techLevel')) else 'nerf'
        colors[{'techLevel': 'tier', 'durability': 'health'}.get(field, field)] = color
    return colors


# Russian CardDefs template expansions, keyed by the exact historical input.
# Values come from SCRIPT_DATA_NUM_n of that build and the base tokens.
RESOLVED = json.loads(Path(__file__).with_name('render-text.json').read_text())


# Content-addressed Colab corrections. Avoid serving cached images from
# before the white text and location frame fixes under their old URLs.
FIXES = json.loads(Path(__file__).with_name('render-fixes.json').read_text())


def assign_renders(cards, before, after, current, index, jobs):
    # Work on copies so the next patch still compares the original snapshots.
    for change in cards:
        original = change['before']
        for side, (_, rows, by_dbf) in [('before', before), ('after', after)]:
            if not change[side]:
                continue
            if side == 'after' and change[side] == original:
                change[side] = change['before']
                continue
            change[side] = dict(change[side])
            for golden in (False, True):
                face = change[side]
                row = rows[change['id']]
                old = original if side == 'after' else None
                if golden:
                    if not face.get('gold'):
                        continue
                    face['gold'] = dict(face['gold'])
                    face = face['gold']
                    old = old and old.get('gold')
                    row = by_dbf[row['battlegroundsPremiumDbfId']]
                data = render_data(row)
                glow = highlights(old, face)
                cid = row['id']
                if not glow and cid in index and cid in current and data == render_data(current[cid]):
                    face['render'] = 'api:' + cid + ':' + index[cid]
                else:
                    spec = [data, int(golden), glow]
                    key = hashlib.sha256(json.dumps(spec, sort_keys=True).encode()).hexdigest()[:16]
                    # Keep game formatting, but discard in-match progress states.
                    data['text_ru'] = initial_text(RESOLVED.get(key, data['text_ru']))
                    if re.search(r'\{\d+\}', data['text_ru']):
                        raise ValueError(f'Unresolved card text: {cid}')
                    key = FIXES.get(key, key)
                    jobs[key] = spec
                    face['render'] = key


# Wording, progress counters and template-only differences reviewed against
# the English CardDefs and patch notes. Keep existing article embeds working.
WORDING = json.loads(Path(__file__).with_name('wording.json').read_text())
STANDARD = {'CORE', 'EVENT', 'EMERALD_DREAM', 'THE_LOST_CITY', 'TIME_TRAVEL',
            'CATACLYSM', 'ESCAPEFROM_VIOLET_HOLD', 'BE'}
ROTATED = {'WHIZBANGS_WORKSHOP', 'ISLAND_VACATION', 'SPACE'}


def filters(change, before, after, version):
    rows = [snapshot[1][change['id']] for side, snapshot in [('before', before), ('after', after)] if change[side]]
    if change['mode'] == 'hs':
        sets = STANDARD | ROTATED if int(version.split('.')[0]) < 35 else STANDARD
        change['standard'] = any(row['set'] in sets for row in rows)
        change['classes'] = sorted({key.lower() for row in rows for key in row.get('classes') or [row['cardClass']]})
    races = {race.lower() for row in rows if row['type'] == 'MINION'
             for race in row.get('races') or [row.get('race', 'NONE')]}
    change['tribes'] = sorted('mech' if key == 'mechanical' else key for key in races)
    if any(row.get('battlegroundsTimewarpCard') and row['type'] == 'MINION' for row in rows):
        change['timewarp'] = True


def build_archive(folder):
    before = snapshot(folder, 233025)
    catalog, jobs, index, legacy = {}, {}, {}, {}
    for filename in ('renders.json', 'bg-renders.json'):
        index.update(json.loads((OUT.parents[1] / 'hs-card-library' / filename).read_text()))
    current = snapshot(folder, 260747)[1]
    OUT.mkdir(exist_ok=True)
    for line in Path(__file__).with_name('releases.txt').read_text().splitlines():
        date, version, source, build, modes, summary, arena, cover, article = line.split('|')
        if version in catalog or not re.fullmatch(r'\d+\.\d+(?:\.\d+)?', version):
            raise ValueError(version)
        url = ('https://hearthstone.blizzard.com/en-us/news/' if len(source) == 8 else 'https://us.forums.blizzard.com/en/hearthstone/t/') + source
        cards = []
        if build:
            after = snapshot(folder, int(build))
            excluded = set(WORDING.get(version, []))
            cards = changes(before[0], after[0], excluded)
            assign_renders(cards, before, after, current, index, jobs)
            if excluded:
                legacy[version] = {c['id']: c for c in cards if c['id'] in excluded}
                if legacy[version].keys() != excluded:
                    raise ValueError(f'Unknown wording exception: {version}')
                cards = [c for c in cards if c['id'] not in excluded]
            for change in cards:
                filters(change, before, after, version)
            before = after
        if cards:
            output = OUT / (version + '.json')
            output.write_text('[\n' + ',\n'.join(json.dumps(c, ensure_ascii=False, separators=(',', ':')) for c in cards) + '\n]\n')
        tags = set(modes.split(',')) | {c['mode'] for c in cards}
        if arena:
            tags.add('arena')
        # Official release thumbnail, season/expansion art, or a card named in the notes.
        image, width, height = cover.split(',')
        if not re.fullmatch(r'(?:patches/tiles|art|mini)/[\w.-]+\.(jpg|png|webp)', image) or not (OUT.parent / image).is_file():
            raise ValueError(f'Unknown patch cover: {image}')
        if bool(article) != (not cards) or (article and not re.fullmatch(r'obnovlenie-[a-z0-9-]+/(?:#:~:text=[\w%]+)?', article)):
            raise ValueError(f'Invalid Manacost article: {version}')
        catalog[version] = dict(date=date, url=url, article=article, modes=sorted(tags), summary=summary, arena=arena, count=len(cards),
                                cover=[image, int(width), int(height)])
    (OUT / 'wording.json').write_text(json.dumps(legacy, ensure_ascii=False, indent=2) + '\n')
    (folder / 'render-jobs.json').write_text(json.dumps(list(jobs.items()), ensure_ascii=False))
    (OUT / 'index.json').write_text(json.dumps(dict(reversed(catalog.items())), ensure_ascii=False, indent=2) + '\n')


if __name__ == '__main__':
    build_archive(Path(sys.argv[1]))
