<?php
// Exercise Wordfence i18n static-asset externalization and editorial update-check skipping.
define( 'ABSPATH', __DIR__ );
define( 'WP_CONTENT_DIR', $argv[2] );

$GLOBALS['removed_actions'] = array();
$GLOBALS['doing_ajax']      = false;
$GLOBALS['doing_cron']      = false;

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function remove_action( $hook, $cb, $prio = 10 ) {
	$GLOBALS['removed_actions'][] = array( $hook, $cb );
	return true;
}
function is_admin() { return true; }
function wp_doing_ajax() { return (bool) $GLOBALS['doing_ajax']; }
function wp_doing_cron() { return (bool) $GLOBALS['doing_cron']; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path ); }
function wp_is_writable( $path ) { return is_writable( $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
function wp_tempnam( $filename, $dir ) { return str_ends_with( $dir, '/' ) ? tempnam( $dir, 'hs-' ) : false; }
function wp_delete_file( $path ) { unlink( $path ); }
class WP_Filesystem_Direct {
	public function put_contents( $path, $content, $mode ) {
		return strlen( $content ) === file_put_contents( $path, $content ) && chmod( $path, $mode );
	}
}
class WP_Scripts {
	public static $constructs = 0;
	public $registered        = array();
	private $extra            = array();
	public function __construct() {
		++self::$constructs;
	}
	public function add( $handle, $src ) {
		$this->registered[ $handle ] = (object) array( 'deps' => array() );
		return true;
	}
	public function localize( $handle, $object_name, $l10n ) {
		foreach ( $l10n as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$l10n[ $k ] = html_entity_decode( (string) $v, ENT_QUOTES, 'UTF-8' );
			}
		}
		$script = "var $object_name = " . wp_json_encode( $l10n, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';';
		$this->add_data( $handle, 'data', $script );
		return true;
	}
	public function get_data( $handle, $key ) {
		return $this->extra[ $handle ][ $key ] ?? false;
	}
	public function add_data( $handle, $key, $value ) {
		$this->extra[ $handle ][ $key ] = $value;
		return true;
	}
}
class wfJavascriptBridge {
	public static $calls = 0;
	public static function WordfenceI18nStrings() {
		++self::$calls;
		return array( 'Wordfence &amp; Security' => str_repeat( 'Сообщение &quot;безопасности&quot; </tag> / ', 1400 ) );
	}
}
function content_url( $path ) { return 'https://example.invalid/wp-content/' . $path; }
function wp_register_script( $name, $src, $deps, $version, $footer ) {
	$GLOBALS['asset'] = array( $name, $src, $footer );
	return true;
}
function wp_scripts() { return $GLOBALS['scripts']; }

function check( $condition, $label ) {
	if ( ! $condition ) { throw new RuntimeException( $label ); }
}

require $argv[1];

if ( isset( $argv[3] ) && 'wp-cli' === $argv[3] ) {
	define( 'WP_CLI', true );
	$GLOBALS['pagenow']         = 'edit-tags.php';
	$GLOBALS['removed_actions'] = array();
	hs_admin_load_trim_skip_editorial_update_checks();
	check( 0 === count( $GLOBALS['removed_actions'] ), 'Update checks stay active under WP_CLI' );
	echo "PASS\n";
	exit( 0 );
}

// 1. Wordfence i18n dictionary externalization.
$GLOBALS['scripts'] = new WP_Scripts();
$scripts            = wp_scripts();
$scripts->add( 'wfi18njs', '/wf.js' );
$scripts->registered['wfi18njs']->deps = array( 'dep-a' );
$scripts->localize( 'wfi18njs', 'WordfenceI18nStrings', wfJavascriptBridge::WordfenceI18nStrings() );
$original = $scripts->get_data( 'wfi18njs', 'data' );
check( strlen( $original ) >= 65536, 'Fixture must exceed size threshold' );

// Extra private inline data must NOT be published.
$scripts->add_data( 'wfi18njs', 'data', $original . "\nvar privateNonce = '123';" );
hs_admin_load_trim_wordfence_dictionary();
check( ! is_dir( WP_CONTENT_DIR . '/hs-editor-assets' ) && str_contains( $scripts->get_data( 'wfi18njs', 'data' ), 'privateNonce' ), 'Non-canonical data must stay inline' );

// Canonical Wordfence dictionary is published atomically and reused on subsequent pages without constructing WP_Scripts.
$constructs_before = WP_Scripts::$constructs;
$scripts->add_data( 'wfi18njs', 'data', $original );
hs_admin_load_trim_wordfence_dictionary();
check( $constructs_before === WP_Scripts::$constructs, 'Must never instantiate WP_Scripts on cache miss' );
$expected = 'wfi18n-' . hash( 'sha256', $original ) . '.js';
$files    = glob( WP_CONTENT_DIR . '/hs-editor-assets/*' );
check( 1 === count( $files ) && basename( $files[0] ) === $expected && $original === file_get_contents( $files[0] ), 'Exact Wordfence dictionary published' );
check( '' === $scripts->get_data( 'wfi18njs', 'data' ) && array( 'hs-wordfence-i18n-dictionary', 'dep-a' ) === $scripts->registered['wfi18njs']->deps, 'Dependency prepended and inline data cleared' );
check( str_ends_with( $GLOBALS['asset'][1], $expected ), 'Registered static dictionary URL' );

$calls = wfJavascriptBridge::$calls;
$scripts->add_data( 'wfi18njs', 'data', $original );
hs_admin_load_trim_wordfence_dictionary();
check( $calls === wfJavascriptBridge::$calls && 1 === count( glob( WP_CONTENT_DIR . '/hs-editor-assets/*' ) ), 'Immutable static dictionary reused without recomputing' );

// 2. Editorial update-check skipping.
$GLOBALS['pagenow']         = 'edit-tags.php';
$GLOBALS['removed_actions'] = array();
hs_admin_load_trim_skip_editorial_update_checks();
check( 3 === count( $GLOBALS['removed_actions'] ), 'Editorial screen skips all 3 synchronous update checks' );

$GLOBALS['doing_ajax']      = true;
$GLOBALS['removed_actions'] = array();
hs_admin_load_trim_skip_editorial_update_checks();
check( 0 === count( $GLOBALS['removed_actions'] ), 'Update checks stay active during AJAX' );
$GLOBALS['doing_ajax'] = false;

$GLOBALS['doing_cron']      = true;
$GLOBALS['removed_actions'] = array();
hs_admin_load_trim_skip_editorial_update_checks();
check( 0 === count( $GLOBALS['removed_actions'] ), 'Update checks stay active during WP-Cron' );
$GLOBALS['doing_cron'] = false;

foreach ( array( 'plugins.php', 'themes.php', 'update-core.php', 'update.php', 'index.php' ) as $allowed ) {
	$GLOBALS['pagenow']         = $allowed;
	$GLOBALS['removed_actions'] = array();
	hs_admin_load_trim_skip_editorial_update_checks();
	check( 0 === count( $GLOBALS['removed_actions'] ), "Update checks stay active on {$allowed}" );
}

echo "PASS\n";
