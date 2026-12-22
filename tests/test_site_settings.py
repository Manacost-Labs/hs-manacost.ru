import importlib.util
import json
import subprocess
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('site_settings', ROOT / 'ops/site-settings/check.py')
settings = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(settings)


def fixture(style='wide', private='never-export'):
    options = {
        'td_011': {'tds_header_style': style, 'license': private},
        'wp_rocket_settings': {'delay_js': 1, 'consumer_key': private},
        'perfmatters_options': {'disable_emojis': 1, 'license': private},
        'theme_mods_Newspaper_new': {'nav_menu_locations': {'main': 1}, 'custom': private},
    }
    encoded = subprocess.check_output(
        ['php', '-n', '-r', '''
        foreach (json_decode(stream_get_contents(STDIN), true) as $key => $value) {
            echo "select\\t$key\\t", bin2hex(serialize($value)), "\\n";
        }'''], input=json.dumps(options), text=True)
    return encoded + 'wordpress\tstylesheet\t' + 'a' * 64 + '\nend\tcomplete\t1\n'


class SiteSettingsTest(unittest.TestCase):
    def test_explicit_fields_only(self):
        snapshot = settings.snapshot(fixture())
        self.assertEqual(snapshot, settings.snapshot(fixture(private='changed')))
        self.assertNotEqual(snapshot, settings.snapshot(fixture(style='compact')))
        for value in ('wide', 'never-export', 'consumer_key', 'license'):
            self.assertNotIn(value, json.dumps(snapshot))

    def test_incomplete_or_unexpected_output_fails_closed(self):
        for rows in ('', fixture().split('end\t')[0], fixture().replace('stylesheet', 'secret'),
                     fixture().replace('select\ttd_011\t', 'select\ttd_011\t00')):
            with self.subTest(), self.assertRaises(ValueError):
                settings.snapshot(rows)

    def test_check_exit_codes_and_redaction(self):
        with patch.object(settings, 'read_database') as read, patch('builtins.print') as output:
            read.return_value = fixture()
            baseline = json.dumps(settings.snapshot(fixture()))
            with patch.object(Path, 'read_text', return_value=baseline):
                self.assertEqual(0, settings.main([]))
                read.return_value = fixture(style='compact')
                self.assertEqual(1, settings.main([]))
                read.side_effect = ValueError('never-export')
                self.assertEqual(2, settings.main([]))
            self.assertNotIn('never-export', str(output.call_args_list))
            self.assertNotIn('compact', str(output.call_args_list))

    def test_published_records_are_order_independent_and_content_sensitive(self):
        menu = 'menus\t42\t' + '1' * 64 + '\n'
        template = 'templates\t17\t' + '2' * 64 + '\n'
        rows = fixture()
        actual = settings.snapshot(menu + template + rows)
        self.assertEqual(actual, settings.snapshot(template + menu + rows))
        self.assertEqual(1, actual['menus']['count'])
        self.assertEqual(1, actual['templates']['count'])
        self.assertNotEqual(actual, settings.snapshot(menu + template.replace('2', '3') + rows))
        self.assertNotEqual(actual, settings.snapshot(template + rows))

    def test_only_allowlisted_fingerprints_are_committed(self):
        baseline = json.loads((ROOT / 'config/site-settings.json').read_text())
        groups = {**settings.OPTIONS, **settings.FIELDS,
                  'menus': ('sha256', 'count'), 'templates': ('sha256', 'count')}
        self.assertEqual(set(groups), set(baseline))
        for name, fields in baseline.items():
            self.assertTrue(fields)
            for key, value in fields.items():
                self.assertIn(key, groups[name])
                if key == 'count':
                    self.assertIsInstance(value, int)
                else:
                    self.assertRegex(value, r'^[0-9a-f]{64}$')

    def test_untrusted_table_prefix_is_rejected(self):
        with self.assertRaises(ValueError):
            settings.query('wp_; SELECT 1')
