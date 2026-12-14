"""«Пользователи → HearthPulse»: the HearthPulse user database for administrators, read-only except manual full access."""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-hearthpulse-users"
LOADER = ROOT / "wordpress/mu-plugins/hs-hearthpulse-users.php"


def source(name: str) -> str:
    return (PLUGIN / name).read_text(encoding="utf-8")


class HearthPulseUsersTest(unittest.TestCase):
    def test_logic_fixture(self):
        result = subprocess.run(
            ["php", "tests/fixtures/hs-hearthpulse-users.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_loads_only_in_admin(self):
        loader = LOADER.read_text(encoding="utf-8")
        self.assertIn("if ( is_admin() ) {", loader)
        self.assertLess(loader.index("if ( is_admin() ) {"), loader.index("/hs-hearthpulse-users/store.php'"))
        self.assertLess(loader.index("if ( is_admin() ) {"), loader.index("/hs-hearthpulse-users/access.php'"))
        self.assertNotIn("table.php", loader, "WP_List_Table loads only on the screen")
        self.assertIn("require_once __DIR__ . '/table.php';", source("admin.php"))

    def test_connection_is_read_only(self):
        store = source("store.php")
        self.assertIn("new SQLite3( $this->path, SQLITE3_OPEN_READONLY )", store)
        self.assertIn("PRAGMA query_only = 1", store)
        statements = re.findall(r"\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|CREATE|ATTACH|VACUUM)\b", store)
        self.assertEqual([], statements, "every query only reads")
        self.assertEqual(store.count("->exec("), 1, "the only exec is PRAGMA query_only")

    def test_writes_only_manual_access_and_its_audit(self):
        access = source("access.php")
        self.assertIn("new SQLite3( $this->path, SQLITE3_OPEN_READWRITE )", access, "never creates the file")
        self.assertNotIn("SQLITE3_OPEN_CREATE", access)
        writes = re.findall(r"\b(INSERT INTO \w+|(?<!DO )UPDATE \w+|DELETE|REPLACE|DROP|ALTER|CREATE|ATTACH|VACUUM|journal_mode)\b", access)
        self.assertEqual(sorted(set(writes)), ["INSERT INTO admin_audit_log", "INSERT INTO manual_subscription_grants", "UPDATE manual_subscription_grants"])
        execs = re.findall(r"->exec\( '([^']+)' \)", access)
        self.assertEqual(sorted(set(execs)), ["BEGIN IMMEDIATE", "COMMIT", "PRAGMA foreign_keys = ON", "ROLLBACK"])
        self.assertEqual(access.count("->exec("), len(execs))
        for name in ("store.php", "admin.php", "table.php"):
            self.assertNotIn("SQLITE3_OPEN_READWRITE", source(name), f"{name} opens no writable connection")
        self.assertNotRegex(source("admin.php") + source("table.php"), r"\b(INSERT|UPDATE|DELETE)\b")

    def test_big_table_is_read_only_through_its_index(self):
        store = source("store.php")
        self.assertEqual(1, len(re.findall(r"\bsubscription_checks\b", store)), "the screen never counts or scans subscription_checks")
        self.assertIn("FROM subscription_checks INDEXED BY idx_subscription_checks_user_time WHERE user_id = ?", store)

    def test_secrets_are_never_selected(self):
        for name in ("store.php", "admin.php", "table.php", "access.php"):
            text = source(name)
            for column in ("password_hash", "token_hash", "boosty_json", "telegram_json", "patreon_json", "detail_json", "payload_json", "photo_url"):
                self.assertNotIn(column, text, f"{name} mentions {column}")
            if name != "access.php":
                self.assertNotIn("entitlements_json", text, f"{name} mentions entitlements_json")
        self.assertNotIn("SELECT *", source("store.php"))
        self.assertNotIn("u.*", source("store.php"))

    def test_only_production_reads_the_real_file(self):
        store = source("store.php")
        self.assertIn("public const PRODUCTION_PATH = '/var/lib/manacost-ecosystem/users.sqlite';", store)
        body = store[store.index("public static function configured_path()"):store.index("private function db()")]
        self.assertIn("public const PRODUCTION_HOSTS = array( 'hs-manacost.ru', 'hs-manacost.com' );", store)
        self.assertIn("function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '';", body, "unknown environment fails closed")
        self.assertIn("if ( 'production' === $environment && in_array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), self::PRODUCTION_HOSTS, true ) ) {", body)
        self.assertEqual(1, body.count("self::PRODUCTION_PATH"), "only the production branch knows the real path")

    def test_administrators_only(self):
        admin = source("admin.php")
        self.assertIn("public const ACCESS = 'manage_options';", admin)
        self.assertIn("add_users_page( 'Пользователи HearthPulse', 'HearthPulse', self::ACCESS, self::PAGE", admin)
        for method in ("function load()", "function render()", "function handle_post()"):
            body = admin[admin.index(method):]
            self.assertLess(body.index("current_user_can( self::ACCESS )"), body.index("}\n"), method)
        handler = admin[admin.index("function handle_post()"):admin.index("function ids(")]
        self.assertLess(handler.index("check_admin_referer( self::NONCE )"), handler.index("new HS_HearthPulse_Users_Access"))
        self.assertLess(handler.index("HS_HearthPulse_Users_Store::configured_path()"), handler.index("new HS_HearthPulse_Users_Access"))
        load = admin[admin.index("function load()"):admin.index("function handle_post()")]
        self.assertLess(load.index("current_user_can( self::ACCESS )"), load.index("self::handle_post()"))

    def test_post_forms_carry_a_nonce_and_no_scripts(self):
        admin = source("admin.php")
        forms = admin.count("method=\"post\"")
        self.assertEqual(forms, 2, "grant form and revoke confirmation")
        self.assertEqual(admin.count("wp_nonce_field( self::NONCE );"), forms)
        self.assertNotIn("method=\"post\"", source("table.php"), "the list itself only opens confirmations")
        self.assertNotIn("wp_enqueue_script", admin)
        self.assertNotIn("wp_localize_script", admin)
        self.assertNotIn("error_log", admin + source("store.php"))
        self.assertFalse(list(PLUGIN.glob("*.js")))

    def test_styles_are_scoped(self):
        css = re.sub(r"/\*.*?\*/", "", source("admin.css"), flags=re.S)
        selectors = [s.strip() for block in re.findall(r"([^{}]+)\{", css) for s in block.split(",")]
        for selector in selectors:
            if selector.startswith("@media") or not selector:
                continue
            self.assertTrue(selector.startswith(".hs-hp-users"), selector)


if __name__ == "__main__":
    unittest.main()
