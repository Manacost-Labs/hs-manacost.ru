"""Contract tests for the IndexPilot pilot and the offline query report."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
HEADER = "Запрос,Раздел,Тема,Класс,Архетип / тип,Показы,Клики,Что проверить\n"


class EditorialTest(unittest.TestCase):
    def test_variables(self):
        result = subprocess.run(["php", "tests/fixtures/indexpilot-editorial.php"], cwd=ROOT,
                                text=True, capture_output=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def report(self, data, *options):
        return subprocess.run(["python3", "ops/seo/indexpilot-queries.py", *options], cwd=ROOT,
                              input=data, capture_output=True, text=True, timeout=10)

    def test_export(self):
        result = self.report("\ufeffВсе запросы\n\n\n" + HEADER +
                             "колоды хс,Колоды без режима,Подбор колоды,,,3 617,941,Разобрать спад\n"
                             "колода жреца,Колоды без режима,Колоды по классам,Жрец,,33,19,Наблюдать\n"
                             "поля сражений сборки,Поля сражений,Сборки и стратегии,,,187,39,Наблюдать\n"
                             "неясно,Колоды без режима,Подбор колоды,,,10,1,Уточнить смысл\n")
        self.assertEqual(result.returncode, 0, result.stderr)
        data = json.loads(result.stdout)
        self.assertEqual(data["rows"], 4)
        self.assertEqual(data["clicks"], 1000)
        self.assertEqual(data["topics"]["decks"]["impressions"], 3617)
        self.assertEqual(data["topics"]["zhrec"]["queries"], ["колода жреца"])
        self.assertEqual(data["topics"]["bg"]["clicks"], 39)
        self.assertEqual(data["unassigned"], 1)
        self.assertNotIn("неясно", result.stdout)

    def test_expanded(self):
        rows = (HEADER + "колода мага,Колоды без режима,Колоды по классам,Маг,,9,3,Наблюдать\n"
                "колода охотника на демонов rush royale,Колоды без режима,Колоды по классам,Охотник на демонов,,1,0,Мало данных\n"
                "арена хс,Арена,Режим и гайды,,,8,1,Наблюдать\n"
                "wild meta,Вольный,Мета,,,8,1,Наблюдать\n")
        self.assertEqual(json.loads(self.report(rows).stdout)["unassigned"], 4)
        result = json.loads(self.report(rows, "--expanded").stdout)
        self.assertEqual(set(result["topics"]), {"mag", "arena", "wild"})
        self.assertEqual(result["unassigned"], 1)

    def test_reject_bad_exports(self):
        row = "приватно,Колоды без режима,Подбор колоды,,,2,1,Наблюдать\n"
        for data in ("bad\n", HEADER, HEADER + row * 2, HEADER + row.replace(",2,", ",3,617,"), HEADER + row.replace(",2,", ",-2,")):
            with self.subTest(data=data):
                result = self.report(data)
                self.assertNotEqual(result.returncode, 0)
                self.assertEqual(result.stdout, "")
                self.assertNotIn("приватно", result.stderr)
