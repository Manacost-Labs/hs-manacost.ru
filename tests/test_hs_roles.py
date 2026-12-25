"""HS Roles: own roles screen replacing Members, the «Автор» workspace and the hidden deck pool."""
import json
import re
import subprocess
import unittest
from pathlib import Path

from ops.ci.quality_plan import SUITES

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-roles"
LOADER = ROOT / "wordpress/mu-plugins/hs-roles.php"


def source(name: str) -> str:
    return (PLUGIN / name).read_text(encoding="utf-8")


def method(text: str, name: str) -> str:
    start = text.index(f"function {name}(")
    following = text.find("\n\tpublic static function", start + 1)
    private = text.find("\n\tprivate static function", start + 1)
    ends = [index for index in (following, private) if index != -1]
    return text[start:min(ends)] if ends else text[start:]


class HsRolesTest(unittest.TestCase):
    def test_logic_fixture(self):
        result = subprocess.run(
            ["php", "tests/fixtures/hs-roles.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_scripts_parse(self):
        for name in ("admin.js", "deck-feed.js", "author-source.js"):
            result = subprocess.run(["node", "--check", str(PLUGIN / name)], capture_output=True, text=True, timeout=15)
            self.assertEqual(result.returncode, 0, name + result.stderr)

    def test_members_plugin_is_gone_from_the_repository(self):
        self.assertFalse((ROOT / "wordpress/plugins/members").exists())
        for config in ("config/wordpress-plugins.json", "config/plugins.json"):
            text = json.dumps(json.loads((ROOT / config).read_text(encoding="utf-8")))
            self.assertNotIn('"members"', text, config)

    def test_loader_wires_every_part(self):
        loader = LOADER.read_text(encoding="utf-8")
        for part in ("labels", "caps", "store", "migration", "feed", "author", "author-scope", "author-source", "admin"):
            self.assertIn(f"/hs-roles/{part}.php'", loader)
        self.assertIn("if ( is_admin() ) {", loader)
        admin = source("admin.php")
        self.assertIn("require_once __DIR__ . '/view.php';", admin)
        self.assertNotIn("table.php", admin, "WP_List_Table loads only on the roles screen")
        self.assertIn("require_once __DIR__ . '/table.php';", source("view.php"))

    def test_every_write_checks_capability_and_nonce_first(self):
        admin = source("admin.php")
        load = method(admin, "load")
        self.assertLess(load.index("current_user_can( HS_Roles_Caps::ACCESS )"), load.index("handle_create"))
        for handler, nonce, write in (
            ("handle_create", "check_admin_referer( 'hs_roles_create' )", "HS_Roles_Store::create"),
            ("handle_save", "check_admin_referer( 'hs_roles_save_' . $slug )", "HS_Roles_Store::save"),
            ("handle_delete", "check_admin_referer( 'hs_roles_delete_' . $slug )", "HS_Roles_Store::delete"),
            ("handle_prune", "check_admin_referer( 'hs_roles_prune' )", "HS_Roles_Migration::prune_unused_roles"),
            ("handle_restore_pruned", "check_admin_referer( 'hs_roles_restore_pruned' )", "HS_Roles_Migration::restore_pruned_roles"),
        ):
            body = method(admin, handler)
            self.assertLess(body.index(nonce), body.index(write), handler)
        self.assertIn("add_users_page( 'Роли', 'Роли', HS_Roles_Caps::ACCESS, self::PAGE", admin)
        self.assertIn("'manage_options'", source("caps.php"))

    def test_lockout_guard_and_builtin_roles(self):
        caps = source("caps.php")
        self.assertIn("public const ADMIN_LOCKED = array( 'manage_options', 'promote_users', 'edit_users', 'list_users', self::FEED );", caps)
        self.assertIn("public const BUILTIN_ROLES = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );", caps)
        self.assertIn("public const PROTECTED_ROLES = array( 'administrator', 'author', 'teamplanner_publisher' );", caps)
        save = method(source("store.php"), "save")
        self.assertLess(save.index("ADMIN_LOCKED"), save.index("self::write("))
        self.assertLess(save.index("self::keeps_access("), save.index("self::write("))

    def test_roles_use_the_roles_option_through_wp_roles(self):
        store = source("store.php")
        self.assertIn("update_option( $roles->role_key, $roles->roles );", store)
        self.assertIn("$roles->for_site();", store)
        self.assertIn("add_role( $slug, $name, $caps )", store)
        self.assertIn("remove_role( $slug );", store)
        for forbidden in ("$wpdb->query", "$wpdb->update", "DELETE FROM", "UPDATE "):
            self.assertNotIn(forbidden, store)

    def test_author_defaults_are_versioned_not_reapplied(self):
        migration = source("migration.php")
        self.assertIn("public const OPTION = 'hs_roles_version';", migration)
        self.assertIn("if ( self::VERSION !== get_option( self::OPTION ) ) {", migration)
        self.assertIn("update_option( self::OPTION, self::VERSION, true );", migration)
        self.assertIn("$roles->roles['author']['name']         = 'Автор';", migration)

    def test_menu_is_whitelisted_by_slug(self):
        author = source("author.php")
        self.assertIn("public const MENU = array( 'edit.php', 'unified-hs-plugins', 'upload.php', 'shortcodes-ultimate' );", author)
        self.assertIn("'unified-hs-plugins'  => array( 'edit.php?post_type=hs_deck', 'post-new.php?post_type=hs_deck' ),", author)
        self.assertIn("'upload.php'          => array( 'upload.php', 'media-new.php', 'hs-media-favorites' ),", author)
        menu = author[author.index("public const MENU"):author.index("public const POST_TYPES")]
        self.assertIsNone(re.search(r"[А-Яа-яЁё]", menu), "Menus are matched by slug, never by label")
        self.assertIn("add_action( 'admin_init', array( self::class, 'guard_screen' ), 1 );", author)
        self.assertIn("array( 'response' => 403 )", author)
        self.assertIn("add_filter( 'map_meta_cap', array( self::class, 'deny_deletion' ), PHP_INT_MAX, 3 );", author)

    def test_shortcodes_menu_opens_only_around_its_top_level_registration(self):
        author = source("author.php")
        self.assertIn("add_action( 'admin_menu', array( self::class, 'open_shortcodes' ), -1 );", author)
        self.assertIn("add_action( 'admin_menu', array( self::class, 'close_shortcodes' ), 1 );", author)
        self.assertIn("add_filter( 'su/admin/capability', array( self::class, 'shortcodes_capability' ) );", method(author, "open_shortcodes"))
        self.assertIn("self::applies()", method(author, "open_shortcodes"))
        # The bracket relies on the plugin's own priorities: top level at 0, settings at 20.
        plugin = (ROOT / "wordpress/plugins/manacost-shortcodes/includes/class-shortcodes-ultimate.php").read_text(encoding="utf-8")
        self.assertIn("add_action( 'admin_menu', array($this->top_level_menu, 'add_menu_pages'), 0 );", plugin)
        self.assertIn("add_action( 'admin_menu', array($this->settings_menu, 'add_menu_pages'), 20 );", plugin)
        # The editor «Вставить шорткод» generator keeps its own access option.
        self.assertNotIn("su_option_generator_access", "".join(path.read_text(encoding="utf-8") for path in PLUGIN.glob("*.php")))

    def test_integration_suite_is_wired_into_make_and_ci(self):
        self.assertIn("\t@bash ops/integration/hs-roles.sh\n", (ROOT / "Makefile").read_text(encoding="utf-8"))
        workflow = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8")
        self.assertIn("hs-roles", SUITES)
        self.assertRegex(workflow, r"if: matrix\.suite == 'hs-roles' \|\| .+\n        run: ops/ci/lanes\.sh run bash ops/integration/hs-roles\.sh\n")
        self.assertIn(".artifacts/hs-roles/browser.json", workflow)
        self.assertIn(".artifacts/hs-roles/screenshots/", workflow)

    def test_inventory_and_media_scope_are_bound_to_their_hooks(self):
        scope = source("author-scope.php")
        for hook in ("'pre_get_posts'", "'posts_where'", "'ajax_query_attachments_args'", "'rest_attachment_query'", "'wp_count_posts'", "'wp_count_attachments'"):
            self.assertIn(hook, scope)

    def test_deck_feed_guard_sits_on_the_meta_layer(self):
        feed = source("feed.php")
        for hook in ("'add_post_metadata'", "'update_post_metadata'", "'delete_post_metadata'", "'save_post_' . self::POST_TYPE", "'bulk_actions-edit-' . self::POST_TYPE"):
            self.assertIn(hook, feed)
        self.assertIn("public const META = '_hide_from_feed';", feed)
        self.assertIn("return is_user_logged_in() && ! current_user_can( HS_Roles_Caps::ACCESS ) && ! current_user_can( HS_Roles_Caps::FEED );", feed)
        self.assertIn("public const FEED = 'hs_deck_publish_to_feed';", source("caps.php"))

    def test_assets_are_scoped_and_template_free(self):
        css = source("admin.css")
        for line in css.splitlines():
            rule = line.strip()
            if not rule.endswith("{") or rule.startswith(("@", "/*")):
                continue
            for selector in rule[:-1].split(","):
                self.assertTrue(selector.strip().startswith(".hs-roles"), f"Unscoped admin rule: {rule}")
        for forbidden in ("gradient", "999px", "box-shadow: 0 ", "emoji"):
            self.assertNotIn(forbidden, css)
        self.assertIn("#e9c46a", css)
        self.assertIn("#b48a2c", css)
        self.assertIn("#3b2a08", css)
        for name in ("admin.js", "deck-feed.js", "author-source.js"):
            script = source(name)
            for forbidden in ("innerHTML", "fetch(", "XMLHttpRequest", "localStorage", "eval("):
                self.assertNotIn(forbidden, script, name)

    def test_output_is_escaped(self):
        for name in ("view.php", "view-edit.php", "table.php"):
            text = source(name)
            for match in re.finditer(r"echo ([^;]+);", text):
                statement = match.group(1)
                if "$" not in statement:
                    continue
                dynamic = re.sub(r"'[^']*'", "", statement)
                for variable in re.findall(r"\$[a-z_]+(?:\[[^\]]+\])?", dynamic):
                    if variable in ("$this",):
                        continue
                    self.assertRegex(statement, r"esc_(html|attr|url)\(|selected\(|checked\(|disabled\(|wp_nonce_field", f"{name}: {statement[:90]}")

    def test_new_files_stay_small(self):
        for path in [LOADER, *PLUGIN.glob("*.php")]:
            self.assertLessEqual(len(path.read_text(encoding="utf-8").splitlines()), 500, path.name)

    def test_runbook_covers_backup_check_and_rollback(self):
        runbook = (ROOT / "docs/runbooks/roles.md").read_text(encoding="utf-8")
        for needle in (
            "option get wp_ksoo_user_roles --format=json",
            "option get members_settings",
            "plugin deactivate members",
            "plugin delete members",
            "uninstall",
            "hs_roles_version",
            "sha256sum",
            "Откат",
            # Stop-checks before Members goes away, and the recorded production baseline.
            "[members_access]",
            "[members_logged_in]",
            "[members_not_logged_in]",
            "[members_feed]",
            "_members_access_role",
            "members_active_addons",
            "Несколько ролей",
            "Базовая линия production",
            # Restored roles get the feed capability back.
            "cap add \"$role\" hs_deck_publish_to_feed",
            "FEED_ROLES administrator editor hearthstone_author",
            # Legacy Members aliases, legacy per-post meta and private-site settings are stop-checks too.
            "\"is_user_logged_in\", \"feed\"",
            "\"_role\"",
            "private_rest_api",
        ):
            self.assertIn(needle, runbook)


if __name__ == "__main__":
    unittest.main()
