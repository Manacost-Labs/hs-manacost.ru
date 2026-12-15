"""Arena feed shortcode: header freshness, filter panel, patch period and deck cards."""
import html
import json
from pathlib import Path
import re
import subprocess
import time
import unittest

ROOT = Path(__file__).resolve().parents[1]
HARNESS = ROOT / 'tests' / 'arena-feed' / 'harness.php'
PATCH_START = 1793653200  # 2026-11-03 00:00 Europe/Moscow


def deck(**overrides):
    row = {
        'hash': 'd1cf68d4e1eec68d5f482bae91ae7f62', 'api_id': 47306, 'title': 'Охотник',
        'class_slug': 'hunter', 'main_class': 'Охотник', 'main_class_slug': 'hunter',
        'hero_power_class': '', 'hero_power_class_slug': '', 'record_label': '12 - 2',
        'player': 'Energist', 'draft_id': 14881750, 'created_at': int(time.time()) - 3600,
        'done_at': int(time.time()), 'image_url': 'https://api.kolodahs.ru/output/a.jpg',
        'webp_url': 'https://api.kolodahs.ru/output/a.webp', 'thumb_webp_url': 'https://api.kolodahs.ru/output/a-thumb.webp',
        'file_url': '', 'webp_file_url': '', 'rating_count': 0, 'rating_sum': 0, 'rating_avg': 0,
    }
    row.update(overrides)
    return row


class ArenaFeedRender(unittest.TestCase):
    def run_harness(self, **payload):
        base = {
            'rows': [deck()], 'max_created': int(time.time()) - 3600, 'week_count': 412,
            'class_counts': {'hunter': 34, 'deathknight': 51}, 'hero_counts': {'mage': 3},
            'records': ['12 - 0', '12 - 1', '12 - 2'],
        }
        base.update(payload)
        result = subprocess.run(['php', str(HARNESS)], input=json.dumps(base), text=True,
                                capture_output=True, cwd=ROOT)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn('Warning', result.stderr)
        self.assertNotIn('Deprecated', result.stderr)
        return json.loads(result.stdout)

    def render(self, **payload):
        return self.run_harness(**payload)['html']

    def test_header_names_the_page_and_reports_freshness(self):
        markup = self.render()
        self.assertIn('<h1 class="maf-title">Колоды Арены на 12 побед</h1>', markup)
        self.assertIn('<dt>последняя колода</dt>', markup)
        self.assertIn('<dt>колод за 7 дней</dt>', markup)
        self.assertIn('<dd>412</dd>', markup)
        self.assertNotIn('maf-stale', markup)

    def test_arena_page_uses_theme_heading_and_keeps_statistics(self):
        markup = self.render(page='arena-decks')
        self.assertNotIn('maf-title', markup)
        self.assertIn('<dd>412</dd>', markup)
        self.assertIn('maf-stat-top', markup)
        custom = self.render(page='arena-decks', atts={'title': 'Драфты редакции'})
        self.assertIn('<h2 class="maf-title">Драфты редакции</h2>', custom)

    def test_partner_places_appear_only_with_a_creative(self):
        self.assertNotIn('data-slot', self.render(rows=[deck(hash='h%d' % i) for i in range(5)]))
        markup = self.render(
            rows=[deck(hash='h%d' % i) for i in range(5)],
            slot_html={'arena_sponsor': '<i data-slot="sponsor"></i>', 'arena_card': '<i data-slot="card"></i>'},
        )
        self.assertRegex(markup, r'data-slot="sponsor"></i>\s*</header>')
        self.assertEqual(1, markup.count('data-slot="card"'))
        self.assertEqual(3, markup.split('data-slot="card"')[0].count('<article class="maf-card'))

    def test_header_shows_perfect_runs_and_the_weekly_leader(self):
        markup = self.render(perfect_count=21)
        self.assertIn('<dt>колода 12–0 за 7 дней</dt>', markup)
        self.assertIn('<dd>21</dd>', markup)
        self.assertIn('чаще всех за 7 дней · 51 колода', markup)
        self.assertRegex(markup, r'deathknight\.webp"[^>]*>\s*Рыцарь смерти\s*</dd>')
        self.assertNotIn('maf-stat-perfect', self.render(perfect_count=0))
        self.assertNotIn('maf-stat-top', self.render(class_counts={}))

    def test_filter_panel_reports_the_result_count(self):
        self.assertIn('<p class="maf-feed-status" aria-live="polite">Найдено: 1 колода</p>', self.render())

    def test_header_warns_when_the_newest_deck_is_older_than_two_days(self):
        markup = self.render(max_created=int(time.time()) - 3 * 86400)
        self.assertIn('class="maf-stale"', markup)
        self.assertIn('Новые колоды временно не поступают', markup)

    def test_header_can_be_disabled_by_an_empty_title(self):
        self.assertNotIn('maf-head', self.render(atts={'title': ''}))

    def test_default_period_is_the_current_patch(self):
        result = self.run_harness()
        markup = result['html']
        self.assertRegex(markup, r'value="patch"\s+checked=')
        self.assertIn('С патча 37.0.2', markup)
        self.assertTrue(any('created_at >= %d' % PATCH_START in q and 'ORDER BY' in q for q in result['queries']),
                        result['queries'])

    def test_patch_option_overrides_label_and_date(self):
        result = self.run_harness(options={'manacost_arena_feed_patch_label': '37.2',
                                           'manacost_arena_feed_patch_date': '2026-11-20'})
        self.assertIn('С патча 37.2', result['html'])
        self.assertTrue(any('created_at >= 1795122000' in q for q in result['queries']))

    def test_future_patch_falls_back_to_all_time(self):
        result = self.run_harness(options={'manacost_arena_feed_patch_date': '2099-01-01'})
        self.assertNotIn('value="patch"', result['html'])
        self.assertRegex(result['html'], r'name="arena_period" value="0"\s+checked=')

    def test_invalid_stored_patch_date_disables_patch_period(self):
        for value in ('2026-02-30', '0000-00-00'):
            with self.subTest(value=value):
                markup = self.render(options={'manacost_arena_feed_patch_date': value})
                self.assertNotIn('value="patch"', markup)

    def test_patch_date_setting_keeps_previous_value_on_bad_input(self):
        for value in ('2026-02-30', '0000-00-00', '', '03.11.2026'):
            with self.subTest(value=value):
                result = self.run_harness(call='sanitize_patch_date', value=value,
                                          options={'manacost_arena_feed_patch_date': '2026-11-20'})
                self.assertEqual(result['value'], '2026-11-20')
                self.assertEqual(result['settings_errors'], ['invalid_patch_date'])
        self.assertEqual(self.run_harness(call='sanitize_patch_date', value='2026-12-09')['value'], '2026-12-09')

    def test_unknown_class_and_record_in_url_are_dropped(self):
        result = self.run_harness(get={'arena_class': 'foo', 'arena_hero_class': 'bar', 'arena_record': '9 - 9'})
        markup = result['html']
        self.assertRegex(markup, r'name="arena_class" value=""\s+checked=')
        self.assertRegex(markup, r'name="arena_record" value=""\s+checked=')
        self.assertRegex(markup, r'data-maf-reset\s+hidden')
        self.assertFalse(any('record_label =' in q or "class_slug = 'foo'" in q for q in result['queries']))

    def test_checked_chip_carries_a_class_for_browsers_without_has(self):
        markup = self.render(get={'arena_class': 'hunter'})
        self.assertRegex(markup, r'<label class="maf-chip maf-chip-class is-checked" data-class="hunter">')
        self.assertEqual(markup.count('is-checked'), 3)

    def test_unknown_or_legacy_period_uses_default(self):
        for value in ('30', 'evil', '-1'):
            with self.subTest(value=value):
                markup = self.render(get={'arena_period': value})
                self.assertRegex(markup, r'value="patch"\s+checked=')

    def test_relative_period_uses_days(self):
        result = self.run_harness(get={'arena_period': '7'})
        self.assertRegex(result['html'], r'name="arena_period" value="7"\s+checked=')
        cutoff = int(time.time()) - 7 * 86400
        found = [int(m) for q in result['queries'] if 'ORDER BY' in q
                 for m in re.findall(r'created_at >= (\d+)', q)]
        self.assertTrue(found and abs(found[0] - cutoff) < 60, result['queries'])

    def test_class_chips_cover_every_class_with_period_counts(self):
        markup = self.render()
        self.assertEqual(len(re.findall(r'name="arena_class"', markup)), 12)
        self.assertIn('data-maf-count="hunter">34<', markup)
        self.assertIn('data-maf-count="mage">0<', markup)
        self.assertIn('assets/classes/deathknight.webp', markup)
        self.assertTrue(any('GROUP BY class_slug' in q and 'created_at >= %d' % PATCH_START in q
                            for q in self_queries(self.run_harness())))

    def test_record_chips_and_reset_reflect_active_filters(self):
        markup = self.render()
        self.assertIn('>12–0<', markup)
        self.assertIn('maf-chip-record-gold', markup)
        self.assertRegex(markup, r'data-maf-reset\s+hidden')
        active = self.render(get={'arena_class': 'hunter', 'arena_record': '12 - 0'})
        self.assertRegex(active, r'data-maf-active-count>2<')
        self.assertNotRegex(active, r'data-maf-reset\s+hidden')

    def test_card_shows_class_once_with_medal_record_and_no_empty_rating_text(self):
        markup = self.render(rows=[deck(record_label='12 - 0')])
        card = markup[markup.index('<article'):markup.index('</article>')]
        self.assertEqual(card.count('>Охотник<'), 1)
        self.assertIn('maf-record maf-record-gold', card)
        self.assertIn('<article class="maf-card is-perfect"', card)
        self.assertIn('Результат: </span>12–0', card)
        self.assertNotIn('Нет оценок', card)
        self.assertNotIn('has-votes', card)
        self.assertIn('data-maf-time', card)
        self.assertIn('alt="Колода Арены, Охотник, 12–0, игрок Energist"', card)

    def test_card_shows_votes_and_hero_power_when_present(self):
        markup = self.render(rows=[deck(rating_count=3, rating_avg=4.33, hero_power_class='Маг',
                                        hero_power_class_slug='mage')])
        self.assertIn('maf-rating has-votes', markup)
        self.assertIn('4,3 / 5 · 3 голоса', markup)
        self.assertIn('Сила героя: Маг', markup)

    def test_untrusted_player_name_is_escaped(self):
        markup = self.render(rows=[deck(player='<script>alert(1)</script>')])
        self.assertNotIn('<script>alert(1)', markup)
        self.assertIn(html.escape('<script>alert(1)</script>'), markup)

    def test_empty_result_suggests_widening_the_filters(self):
        markup = self.render(rows=[])
        self.assertIn('Колод с такими фильтрами нет', markup)

    def test_ajax_filter_returns_counts_for_the_requested_period(self):
        payload = self.run_harness(call='ajax_filter', post={'arena_period': '0', 'per_page': '12'})['json']
        self.assertEqual(payload['counts'], {'hunter': 34, 'deathknight': 51})
        self.assertIn('maf-card', payload['html'])


def self_queries(result):
    return result['queries']


if __name__ == '__main__':
    unittest.main()
