"""Audit shipped changes against adjacent Russian HearthstoneJSON snapshots.

Run with a directory of <build>-ru.json files from
https://api.hearthstonejson.com/v1/<build>/ruRU/cards.json.
Only builds used on either side of a published comparison are needed.
"""
import json
import runpy
import sys
from pathlib import Path

builder = runpy.run_path(str(Path(__file__).with_name('build-patches.py')))
archive = builder['OUT']


def snapshot(path):
    rows = json.loads(path.read_bytes())
    dbf = {row['dbfId']: row for row in rows if 'dbfId' in row}
    cards = {}
    for row in rows:
        if not row.get('name'):
            continue
        if row.get('collectible') and row.get('set') != 'HERO_SKINS':
            cards['hs', row['id']] = builder['fields'](row, 'hs')
        if row.get('isBattlegroundsPoolMinion') or row.get('isBattlegroundsPoolSpell'):
            face = builder['fields'](row, 'bg')
            gold = dbf.get(row.get('battlegroundsPremiumDbfId'))
            if gold:
                face['gold'] = builder['fields'](gold, 'bg')
            cards['bg', row['id']] = face
    return cards


def without_images(side):
    if side is None:
        return None
    data = side.copy()
    data.pop('render')
    if 'gold' in data:
        data['gold'] = without_images(data['gold'])
    return data


def verify(folder):
    releases = json.loads((archive / 'history.json').read_bytes())
    previous = None
    checked = 0
    for version in reversed(releases):
        path = folder / (version.rsplit('.', 1)[1] + '-ru.json')
        if releases[version][-1]:
            before = previous if isinstance(previous, dict) else snapshot(previous)
            after = snapshot(path)
            rows = json.loads((archive / (version + '.json')).read_bytes())
            for row in rows:
                key = row['mode'], row['id']
                for side, source in [('before', before), ('after', after)]:
                    if without_images(row[side]) != source.get(key):
                        raise ValueError((version, key, side))
                checked += 1
            previous = after
        else:
            previous = path
    print(f'Checked {checked} historical card changes')


if __name__ == '__main__':
    verify(Path(sys.argv[1]))
