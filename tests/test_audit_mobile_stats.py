"""Exercise the actual renderers with the existing offline WordPress fixtures."""
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def render(module, expression):
    script = f'ob_start(); require "tests/fixtures/{module}.php"; ob_end_clean(); {expression}'
    return subprocess.run(["php", "-r", script], cwd=ROOT, text=True,
                          check=True, capture_output=True).stdout


class MobileStatsTest(unittest.TestCase):
    def test_game_counts_after_select_and_reset(self):
        for tribe, expected in [("MURLOC", 2), ("PIRATE", 1), ("", 3)]:
            with self.subTest(tribe=tribe):
                markup = render("bg-games", """
                    $filter = ['hero'=>'', 'rating'=>0, 'type'=>'%s'];
                    $found = count(HS_BG_Games_Filters::apply($pool, $filter));
                    echo HS_BG_Games_Filters::render($pool, $filter, $found);
                """ % tribe)
                self.assertIn(f'data-found="{expected}"', markup)
                self.assertRegex(markup, rf"Найдено {expected} [а-я]+ из 3")
                self.assertEqual("Сбросить фильтры" in markup, bool(tribe))
                if not tribe:
                    self.assertIn("Все типы</summary>", markup)
                    self.assertIn("8\u00a0000+", markup)

    def test_meta_sort_and_units(self):
        markup = render("meta", "echo $html;")
        self.assertIn("Доля от ", markup)
        self.assertIn("Игр от 100", markup)
        self.assertIn("Сортировка · Популярность ↓", markup)
        choices = markup.split('class="hm-sort">')[1].split('</details>')[0]
        self.assertEqual(choices.count('<a '), 7)
        self.assertIn('Популярность ↑', choices)

    def test_matchup_direction(self):
        markup = render("matchups", "echo $html;")
        self.assertIn("Ваш винрейт против соперника", markup)
        self.assertIn("Прочерк означает отсутствие данных", markup)

    def test_archetype_rows(self):
        markup = render("archetypes", "echo $html;")
        self.assertGreater(markup.count('data-search="'), 0)
        self.assertEqual(markup.count('data-search="'),
                         markup.count('class="hs-arch-metrics" aria-expanded="false"'))
