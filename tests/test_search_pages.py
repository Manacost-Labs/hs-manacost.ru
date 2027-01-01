"""Public search, 404 and author pages rendered by the WordPress template hook."""
from pathlib import Path
import subprocess
import unittest


ROOT = Path(__file__).resolve().parents[1]


def render(*arguments):
    output = subprocess.run(
        ["php", "tests/fixtures/search-pages.php", *map(str, arguments)],
        cwd=ROOT, text=True, capture_output=True, timeout=10, check=True,
    )
    if output.stderr:
        raise AssertionError(output.stderr)
    return output.stdout


class SearchPagesTest(unittest.TestCase):
    def test_search_retains_query_and_ranking_with_small_covers(self):
        html = render("search")
        self.assertIn('role="search"', html)
        self.assertIn('name="s"', html)
        self.assertIn('value="Маг &quot;Лёд&quot; &amp; &lt;А&gt;"', html)
        self.assertIn("Маг &amp; лёд", html)
        self.assertLess(html.index("Маг &amp; лёд"), html.index("Маг &lt;А&gt;"))
        self.assertRegex(html, r'<img [^>]*width="300"[^>]*sizes="[^"]*112px, 218px"')
        self.assertIn("Начало", html)
        self.assertIn("VIP", html)
        self.assertNotIn("Закрытый текст", html)
        self.assertNotIn("Скрытый текст", html)
        self.assertIn('href="/page/2/?s=mag"', html)
        self.assertIn("Виджеты", html)

    def test_all_public_lists_stop_before_restricted_content(self):
        for kind in ("search", "author", "404"):
            with self.subTest(kind=kind):
                html = render(kind)
                self.assertIn("Начало", html)
                for private in ("Для редакции", "Для участников", "Закрытый текст", "Скрытый текст"):
                    self.assertNotIn(private, html)

    def test_no_matches_keeps_the_search_action_without_pagination(self):
        html = render("empty")
        self.assertIn("Найти", html)
        self.assertIn("ничего не найдено", html.lower())
        self.assertNotIn("/page/2/", html)

    def test_author_statistics_are_localized_without_a_default_portrait(self):
        for posts, comments, expected in (
            (3466, 1, ("3\u00a0466 статей", "1 комментарий")),
            (21, 12, ("21 статья", "12 комментариев")),
            (2, 24, ("2 статьи", "24 комментария")),
        ):
            with self.subTest(posts=posts, comments=comments):
                html = render("author", posts, comments)
                self.assertIn("Автор &lt;А&gt;", html)
                for label in expected:
                    self.assertIn(label, html)
                self.assertIn("Об авторе и его колодах", html)
                self.assertIn('href="https://example.test/team/"', html)
                self.assertIn('href="https://example.test/contact/"', html)
                self.assertNotIn("gravatar", html)
                self.assertIn("Виджеты автора Автор &lt;А&gt;", html)

    def test_missing_page_offers_home_and_recent_posts_only(self):
        html = render("404")
        self.assertIn("404", html)
        self.assertIn('href="https://example.test/">На главную</a>', html)
        self.assertIn("Свежая статья", html)
        self.assertNotIn("/post-2/", html)
        self.assertNotIn("/page/2/", html)
        self.assertNotIn("Виджеты", html)

    def test_missing_page_does_not_promise_an_empty_list(self):
        html = render("404-empty")
        self.assertIn("На главную", html)
        self.assertNotIn("Последние статьи", html)

    def test_each_page_has_one_illustrated_heading_and_the_site_frame(self):
        for kind in ("404", "author", "search"):
            with self.subTest(kind=kind):
                html = render(kind)
                self.assertTrue(html.startswith("<header>") and html.endswith("</footer>"))
                self.assertEqual(html.count("<h1"), 1)
                self.assertIn('aria-current="page"', html)
                self.assertIn("/heads/%s-960.webp" % {"404": "not-found"}.get(kind, kind), html)

    def test_unrelated_pages_feeds_and_missing_authors_keep_their_template(self):
        self.assertEqual(render("other"), "Newspaper/single.php")
        self.assertEqual(render("feed"), "Newspaper/search.php")
        self.assertEqual(render("unknown"), "Newspaper/author.php")
