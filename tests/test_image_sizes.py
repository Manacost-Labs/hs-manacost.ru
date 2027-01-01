"""Pictures inserted by address get their size: what is printed, what is measured, and what is left alone."""
from __future__ import annotations

import json
import re
import subprocess
import sys
import textwrap
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from test_article_image_frame import PHP_BINARY, PLUGIN as FRAME, STUBS  # noqa: E402

PLUGIN = Path(__file__).resolve().parents[1] / "wordpress/mu-plugins/hs-image-sizes.php"
OLD = "https://old.kolodahearthstone.ru/design/"

# The servers answer from $GLOBALS['files']: address => [status, body]. An address that is not there does not answer.
WORDPRESS = STUBS.replace("class WP_Post {", "class WP_Post { public $ID = 7; public $post_status = 'publish'; public $post_type = 'post';").replace(
    "function is_singular() { return $GLOBALS['singular']; }", "function is_singular($type = '') { return $GLOBALS['singular'] && ('page' !== $GLOBALS['place'] || 'post' !== $type); }"
) + r"""
define('DAY_IN_SECONDS', 86400);
define('MONTH_IN_SECONDS', 30 * 86400);
$GLOBALS['files'] = $GLOBALS['asked'] = $GLOBALS['queued'] = $GLOBALS['cleaned'] = [];
$GLOBALS['place'] = '';
$GLOBALS['line'] = false;
$GLOBALS['times'] = [];
function get_transient($name) { return $GLOBALS['line']; }
function set_transient($name, $value, $seconds) { $GLOBALS['line'] = $value; }
function is_admin() { return 'admin' === $GLOBALS['place']; }
function is_feed() { return 'feed' === $GLOBALS['place']; }
function is_preview() { return 'preview' === $GLOBALS['place']; }
function get_the_ID() { return 7; }
function get_queried_object_id() { return 'list' === $GLOBALS['place'] ? 3 : 7; }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_status($id) { return $GLOBALS['posts'][$id]->post_status ?? 'publish'; }
function get_permalink($post) { return 'https://hs-manacost.ru/guide/'; }
function home_url($path) { return 'https://hs-manacost.com' . $path; }
function rocket_clean_files($urls) { $GLOBALS['cleaned'] = array_merge($GLOBALS['cleaned'], $urls); }
function wp_next_scheduled($hook, $args) { return in_array([$hook, $args], $GLOBALS['queued'], true) ? 1 : false; }
function wp_schedule_single_event($time, $hook, $args) { $GLOBALS['queued'][] = [$hook, $args]; $GLOBALS['times'][] = $time - time(); }
function wp_safe_remote_get($url, $args) { $GLOBALS['asked'][] = $url; return $GLOBALS['files'][$url] ?? [0, '']; }
function wp_remote_retrieve_response_code($response) { return $response[0] ?: ''; }
function wp_remote_retrieve_body($response) { return $response[1]; }
function png($w, $h) { return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0) . 'rest of the file is not needed'; }
"""


class ImageSizesTest(unittest.TestCase):
    def run_php(self, body: str) -> dict[str, object]:
        code = WORDPRESS + f"require {json.dumps(str(FRAME))}; require {json.dumps(str(PLUGIN))};\n" + textwrap.dedent(body)
        done = subprocess.run([PHP_BINARY, "-d", "error_reporting=E_ALL", "-d", "display_errors=stderr", "-r", code], capture_output=True, text=True, timeout=60, check=False)
        self.assertEqual((done.returncode, done.stderr.strip()), (0, ""), done.stderr + done.stdout)
        return json.loads(done.stdout)

    def view(self, content: str, *, before: str = "", place: str = "") -> dict[str, object]:
        """One page view: the printed text and whether the job was queued."""
        return self.run_php(
            f"""
            $GLOBALS['place'] = {json.dumps(place)};
            $text = json_decode({json.dumps(json.dumps(content))});
            {before}
            $html = HS_Image_Sizes::add_sizes($text);
            echo json_encode(['html' => $html, 'queued' => $GLOBALS['queued'], 'asked' => $GLOBALS['asked']]);
            """
        )

    def measure(self, content: str, files: str, *, after: str = "", status: str = "publish", kind: str = "post") -> dict[str, object]:
        """The job for one article, then a view of it."""
        return self.run_php(
            f"""
            $post = new WP_Post(json_decode({json.dumps(json.dumps(content))}));
            $post->post_status = {json.dumps(status)};
            $post->post_type = {json.dumps(kind)};
            $GLOBALS['posts'] = [7 => $post];
            $GLOBALS['files'] = {files};
            HS_Image_Sizes::measure(7);
            {after}
            echo json_encode([
                'meta' => array_values($GLOBALS['meta'][7]['_hs_image_sizes'] ?? []), 'queued' => $GLOBALS['queued'], 'asked' => $GLOBALS['asked'],
                'cleaned' => $GLOBALS['cleaned'], 'html' => HS_Image_Sizes::add_sizes($post->post_content), 'stored' => $post->post_content, 'now' => time(),
            ]);
            """
        )

    def test_a_first_view_prints_the_text_as_is_and_queues_one_measurement(self) -> None:
        text = f'<p><img src="{OLD}a.png" alt="" /><img src="{OLD}b.png" /></p>'
        page = self.view(text, before="HS_Image_Sizes::add_sizes($text);")
        self.assertEqual(page["html"], text)
        self.assertEqual(page["queued"], [["hs_image_sizes_measure", [7]]])
        self.assertEqual(page["asked"], [], "a reader never waits for another server")

    def test_the_job_measures_and_the_next_view_has_the_sizes(self) -> None:
        text = (
            f'<p>[spoiler title="A"]<img class="hsog-banner" src="{OLD}a.png" alt="" />[/spoiler]'
            '<img src="/wp-content/uploads/b.png" /><img src="//bnetcmsus-a.akamaihd.net/c.png" />'
            '<img src="http://old.kolodahearthstone.ru/design/a.png" /></p>'
        )
        page = self.measure(
            text,
            f"""['{OLD}a.png' => [206, png(700, 64)], 'https://hs-manacost.ru/wp-content/uploads/b.png' => [200, png(30, 31)],
                'https://bnetcmsus-a.akamaihd.net/c.png' => [206, png(1200, 800)]]""",
        )
        self.assertEqual(page["meta"], [[700, 64], [30, 31], [1200, 800]])
        self.assertEqual(len(page["asked"]), 3, "the same file is asked for once")
        sizes = [(re.search(r'width="(\d+)"', tag)[1], re.search(r'height="(\d+)"', tag)[1]) for tag in re.findall(r"<img[^>]*>", page["html"])]
        self.assertEqual(sizes, [("700", "64"), ("30", "31"), ("1200", "800"), ("700", "64")])
        self.assertEqual(page["queued"], [])
        self.assertEqual(page["cleaned"], ["https://hs-manacost.ru/guide/", "https://hs-manacost.com/guide/"], "only the page of this article is refreshed, at both addresses")
        self.assertEqual(page["stored"], text)

    def test_other_pictures_and_other_servers_are_left_alone(self) -> None:
        text = (
            f'<img src="{OLD}a.png" width="100" /><img src="{OLD}a.png" height="50" /><img src="{OLD}a.png" srcset="{OLD}b.png 2x" />'
            f'<img class="aligncenter wp-image-15" src="{OLD}a.png" /><img src="https://example.com/a.png" /><img src="data:image/gif;base64,R0" />'
            '<img src="https://old.kolodahearthstone.ru.example.com/a.png" /><img src="ftp://old.kolodahearthstone.ru/a.png" /><img alt="" />'
        )
        page = self.measure(text, "[]")
        self.assertEqual((page["asked"], page["meta"], page["html"], page["queued"]), ([], [], text, []))

    def test_a_height_in_the_style_keeps_the_picture_as_the_author_made_it(self) -> None:
        styles = ("height:64px", "width:auto; Height : 64px", "max-height: 300px", "width: 50%; height: 10em")
        text = "".join(f'<img style="{style}" src="{OLD}a.png" />' for style in styles)
        page = self.measure(text, f"['{OLD}a.png' => [200, png(700, 900)]]")
        self.assertEqual((page["asked"], page["html"]), ([], text), "a printed width would stretch it")
        for style in ("width: 624px;", "width:33.33%;height:auto;margin:0;", "max-width:100%;height: auto"):
            page = self.measure(f'<img style="{style}" src="{OLD}a.png" />', f"['{OLD}a.png' => [200, png(700, 900)]]")
            self.assertIn('width="700"', page["html"], style)

    def test_a_picture_inside_shortcode_attributes_keeps_the_whole_text(self) -> None:
        text = f"<img src=\"{OLD}a.png\" /> [hs_card art='<img src=\"{OLD}b.png\">']"
        self.assertEqual(self.view(text), {"html": text, "queued": [], "asked": []})
        self.assertEqual(self.measure(text, "[]")["asked"], [])

    def test_only_the_public_page_of_the_article_queues_the_job(self) -> None:
        for place in ("admin", "feed", "preview", "list", "page"):
            self.assertEqual(self.view(f'<img src="{OLD}a.png" />', place=place)["queued"], [], place)
        self.assertEqual(self.measure(f'<img src="{OLD}a.png" />', "[]", status="draft")["asked"], [])
        page = self.measure(f'<img src="{OLD}a.png" />', f"['{OLD}a.png' => [200, png(20, 20)]]", kind="page")
        self.assertEqual((page["asked"], page["cleaned"]), ([], []), "the copies under the front page or a parent page stay")

    def test_a_wave_of_first_views_stands_in_a_short_line(self) -> None:
        line = self.run_php(
            f"""
            foreach (range(100, 199) as $id) {{ (new ReflectionMethod('HS_Image_Sizes', 'queue'))->invoke(null, $id); }}
            echo json_encode($GLOBALS['times']);
            """
        )
        steps = [later - earlier for earlier, later in zip(line, line[1:])]
        self.assertTrue(all(14 <= step <= 16 for step in steps), steps)
        self.assertLessEqual(max(line), 600, "the other jobs of the site are not held up")
        self.assertEqual(len(line), 40)

    def test_a_lost_file_waits_a_month_and_a_silent_server_a_day(self) -> None:
        text = f'<img src="{OLD}lost.png" /><img src="{OLD}silent.png" /><img src="{OLD}page.png" /><img src="{OLD}busy.png" />'
        page = self.measure(text, f"['{OLD}lost.png' => [404, ''], '{OLD}page.png' => [200, '<html>'], '{OLD}busy.png' => [503, '']]", after="HS_Image_Sizes::measure(7);")
        self.assertEqual([size for size, _ in page["meta"]], [0, 0, 0, 0])
        days = [round((until - page["now"]) / 86400) for _, until in page["meta"]]
        self.assertEqual(days, [30, 1, 30, 1])
        self.assertEqual(len(page["asked"]), 4, "the second run asks nobody again")
        self.assertEqual((page["html"], page["cleaned"], page["queued"]), (text, [], []))
        again = self.view(text, before="$GLOBALS['meta'][7]['_hs_image_sizes'] = [substr(md5('" + OLD + "lost.png'), 0, 12) => [0, time() - 1]];")
        self.assertEqual(len(again["queued"]), 1)

    def test_a_long_guide_is_measured_in_parts(self) -> None:
        text = "".join(f'<img src="{OLD}{number}.png" />' for number in range(50))
        files = f"array_combine(array_map(fn($n) => '{OLD}' . $n . '.png', range(0, 49)), array_fill(0, 50, [200, png(20, 20)]))"
        first = self.measure(text, files)
        self.assertEqual((len(first["asked"]), len(first["meta"]), len(first["queued"])), (40, 40, 1))
        both = self.measure(text, files, after="HS_Image_Sizes::measure(7);")
        self.assertEqual((len(both["asked"]), len(both["meta"])), (50, 50))

    def test_damaged_rows_and_pictures_no_longer_in_the_text_drop_out(self) -> None:
        text = f'<img src="{OLD}a.png" />'
        self.assertEqual(self.view(text, before="$GLOBALS['meta'][7]['_hs_image_sizes'] = [substr(md5('" + OLD + "a.png'), 0, 12) => ['x', 5]];")["html"], text)
        page = self.measure(text, f"['{OLD}a.png' => [200, png(20, 30)]]", after="$GLOBALS['posts'][7]->post_content = '<img src=\"" + OLD + "b.png\" />'; HS_Image_Sizes::measure(7);")
        self.assertEqual([size for size, _ in page["meta"]], [0])

    def test_sizes_are_known_before_the_frame_looks_at_the_picture(self) -> None:
        order = self.run_php("echo json_encode(array_map(fn($f) => [$f[0][0], $f[1]], $GLOBALS['filters']['the_content']));")
        self.assertEqual(sorted(order, key=lambda item: item[1]), [["HS_Image_Sizes", 8], ["HS_Article_Image_Frame", 9]])


if __name__ == "__main__":
    unittest.main()
