"""Render both supported [table] formats with the real shortcode."""
import subprocess
import unittest
from pathlib import Path

TABLE = Path(__file__).resolve().parents[1] / "wordpress/plugins/koloda-content-shortcodes/modules/tables/tables.php"


class ArticleTableTest(unittest.TestCase):
    def test_pairs_have_accessible_row_labels_and_escape_the_caption(self):
        php = """
        define('ABSPATH', '/');
        define('KHSH_PLUGIN_URL', 'https://example.test');
        function add_shortcode($tag, $callback) { $GLOBALS['shortcodes'][$tag] = $callback; }
        function shortcode_atts($defaults, $args) { return array_replace($defaults, array_intersect_key($args, $defaults)); }
        function esc_url($value) { return $value; }
        function esc_html($value) { return htmlspecialchars($value); }
        require $argv[1];
        echo $shortcodes['table'](['caption' => 'Итоги <1>'], $argv[2]);
        """
        for separator in ('[row]', '\n'):
            result = subprocess.run(['php', '-r', php, str(TABLE), 'Ранг|1' + separator + 'Матчи|3 & 4'],
                                    check=True, text=True, capture_output=True)
            self.assertIn('<th scope="row">Ранг</th><td>1</td>', result.stdout)
            self.assertIn('<th scope="row">Матчи</th><td>3 &amp; 4</td>', result.stdout)
            self.assertIn('<caption>Итоги &lt;1&gt;</caption>', result.stdout)
