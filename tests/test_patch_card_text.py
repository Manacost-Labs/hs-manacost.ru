"""Regression checks for Russian patch cards with multiple in-game states."""
import hashlib
import json
from pathlib import Path
import runpy
import unittest


builder = runpy.run_path(str(Path(__file__).parent / 'expansions/build-patches.py'))
archive = builder['OUT']


class PatchCardTextTest(unittest.TestCase):
    def test_initial_state_for_display_and_render(self):
        for first, second in (
            ('Когда вы продаете это существо, вы получаете 2 случайные аберрации.\xa0',
             'Когда вы продаете это существо, вы получаете 2 случайные аберрации. Далее...'),
            ('<b>Боевой клич:</b> призывает голема {0}. Перегрузка: (1)',
             '<b>Боевой клич:</b> призывает голема. Перегрузка: (1)'),
        ):
            with self.subTest(first=first):
                raw = first + '0' + second
                self.assertEqual(builder['initial_text'](raw), first)
                self.assertEqual(builder['clean_text'](raw), builder['clean_text'](first))

    def test_multi_digit_counter(self):
        first = 'Когда это существо наносит 40 ед. урона. <i>(Еще 40!)</i>'
        raw = first + '40Когда это существо наносит 40 ед. урона. <i>(Готово!)</i>'
        self.assertEqual(builder['initial_text'](raw), first)

    def test_keep_legitimate_numbers(self):
        text = 'Т1Т4Н. Наносит 10 ед. урона. <b>Перегрузка:</b> (0)'
        self.assertEqual(builder['initial_text'](text), text)

    def test_only_initial_text_reaches_renderer_for_legacy_embed(self):
        cid = 'BG36_308'
        first = 'Когда вы продаете это существо, вы получаете 2 случайные аберрации.'
        row = dict(id=cid, name='Безликий агент', text=first + '0' + first + ' Дополнение.')
        updated = dict(row, text=first)
        before = {('bg', cid): builder['fields'](row, 'bg')}
        after = {('bg', cid): builder['fields'](updated, 'bg')}
        self.assertEqual(builder['changes'](before, after), [])
        cards = builder['changes'](before, after, {cid})
        jobs = {}
        builder['assign_renders'](cards, (before, {cid: row}, {}), (after, {cid: updated}, {}), {}, {}, jobs)
        self.assertEqual(len(cards), 1)
        self.assertEqual(cards[0]['before'], cards[0]['after'])
        self.assertEqual(jobs[cards[0]['before']['render']][0]['text_ru'], first)

    def test_agent_and_legacy_embeds(self):
        cards = json.loads((archive / '36.6.json').read_bytes())
        agent = next(card['after'] for card in cards if card['id'] == 'BG36_308')
        legacy = json.loads((archive / 'wording.json').read_bytes())['37.2']
        self.assertEqual((agent['attack'], agent['health']), (4, 2))
        self.assertEqual(agent['text'], 'Когда вы продаете это существо, вы получаете 2 случайные аберрации. '
                         'Разыграв одну из них, вы сбрасываете вторую.')
        self.assertEqual(agent, legacy['BG36_308']['before'])
        for cid in ('BG36_308', 'CFM_717'):
            self.assertEqual(legacy[cid]['before'], legacy[cid]['after'])
        image = archive / 'cards' / (agent['render'] + '.webp')
        self.assertEqual(hashlib.sha256(image.read_bytes()).hexdigest()[:16], agent['render'])
