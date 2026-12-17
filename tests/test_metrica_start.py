import json
import shutil
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
TRIM = ROOT / 'wordpress/mu-plugins/hs-manacost-newspaper-trim.php'

# The inline counter as the theme prints it (Yandex Metrica 28175484, loader from jsDelivr).
METRICA = '''<script type="text/javascript" >
    (function (d, w, c) {
        (w[c] = w[c] || []).push(function() {
            try {
                w.yaCounter28175484 = new Ya.Metrika({id:28175484, clickmap:true, trackLinks:true, accurateTrackBounce:true, webvisor:true});
            } catch(e) { }
        });
        var n = d.getElementsByTagName("script")[0],
            s = d.createElement("script"),
            f = function () { n.parentNode.insertBefore(s, n); };
        s.type = "text/javascript";
        s.async = true;
        s.src = "https://cdn.jsdelivr.net/npm/yandex-metrica-watch/watch.js";

        if (w.opera == "[object Opera]") {
            d.addEventListener("DOMContentLoaded", f, false);
        } else { f(); }
    })(document, window, "yandex_metrika_callbacks");
</script>'''


class MetricaStartTest(unittest.TestCase):
    def trim(self, html: str, passes: int = 1) -> str:
        script = f'''
        define('ABSPATH', '/');
        function add_filter(...$args) {{}}
        function add_action(...$args) {{}}
        function apply_filters($hook, $value) {{ return $value; }}
        function is_admin() {{ return false; }}
        function is_feed() {{ return false; }}
        function is_preview() {{ return false; }}
        function is_single() {{ return false; }}
        require {json.dumps(str(TRIM))};
        $html = {json.dumps(html)};
        for ($i = 0; $i < {passes}; $i++) {{ $html = hs_manacost_newspaper_trim_front_html($html); }}
        echo $html;
        '''
        completed = subprocess.run([shutil.which('php'), '-r', script], capture_output=True, text=True)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        return completed.stdout

    def test_counter_starts_after_load_in_first_idle_moment(self):
        result = self.trim(METRICA)

        self.assertIn('w.addEventListener("load", idle, false);', result)
        self.assertIn('w.requestIdleCallback(start, { timeout: 2000 })', result)
        self.assertIn('w.setTimeout(start, 1)', result)
        self.assertNotIn('15000', result)
        self.assertNotIn('else { f(); }', result)
        # Counter settings (id, Webvisor, bounce) stay exactly as the theme prints them.
        self.assertIn('id:28175484, clickmap:true, trackLinks:true, accurateTrackBounce:true, webvisor:true', result)

    def test_second_filter_pass_does_not_add_a_second_start(self):
        # Both the trim plugin and the performance optimizer rewrite the same loader; only one start may remain.
        result = self.trim(METRICA, passes=2)

        self.assertEqual(result.count('started = true; f();'), 1)
        self.assertEqual(result.count('yandex-metrica-watch/watch.js'), 1)


if __name__ == '__main__':
    unittest.main()
