<?php
// HS HearthPulse Users: environment gate, read-only queries, filters, pagination and the rendered
// screens against a throwaway SQLite file shaped like the HearthPulse database. Only WordPress
// boundaries are substituted.
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );

$GLOBALS['env']     = 'production';
$GLOBALS['home']    = 'https://hs-manacost.ru';
$GLOBALS['filters'] = array();
$GLOBALS['can']     = true;
$GLOBALS['styles']  = array();
$GLOBALS['_GET']    = array();

final class HS_Test_Die extends Exception {}

function home_url() {
	return $GLOBALS['home'];
}
function wp_parse_url( $url, $component ) {
	return parse_url( $url, $component );
}
function wp_get_environment_type() {
	return $GLOBALS['env'];
}
function apply_filters( $hook, $value ) {
	return array_key_exists( $hook, $GLOBALS['filters'] ) ? $GLOBALS['filters'][ $hook ] : $value;
}
function add_action( ...$args ) {}
function add_users_page( ...$args ) {
	return 'users_page_hs-hearthpulse-users';
}
function current_user_can( $cap ) {
	return $GLOBALS['can'] && 'manage_options' === $cap;
}
function wp_die( $message ) {
	throw new HS_Test_Die( (string) $message );
}
function wp_enqueue_style( $handle ) {
	$GLOBALS['styles'][] = $handle;
}
function plugins_url( $path ) {
	return '/wp-content/mu-plugins/hs-hearthpulse-users/' . $path;
}
function admin_url( $path ) {
	return '/wp-admin/' . $path;
}
function add_query_arg( array $args, $url ) {
	return $url . '?' . http_build_query( $args );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return esc_html( $text );
}
function esc_url( $url ) {
	return esc_html( $url );
}
function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function wp_unslash( $value ) {
	return $value;
}
function absint( $value ) {
	return abs( (int) $value );
}
function number_format_i18n( $number ) {
	return (string) $number;
}
function wp_date( $format, $timestamp ) {
	return gmdate( $format, $timestamp );
}
function selected( $a, $b, $echo ) {
	return (string) $a === (string) $b ? ' selected' : '';
}
function checked( $a, $b, $echo ) {
	return (string) $a === (string) $b ? ' checked' : '';
}
function submit_button( $text ) {
	echo '<button>' . esc_html( $text ) . '</button>';
}

// Enough of WP_List_Table for the render path: views, search, rows through column_* and pagination.
class WP_List_Table {
	public $items = array();
	protected $_column_headers;
	public array $pagination = array();
	public function __construct( $args ) {}
	public function set_pagination_args( $args ) {
		$this->pagination = $args;
	}
	protected function row_actions( $actions ) {
		return '<div class="row-actions">' . implode( ' | ', $actions ) . '</div>';
	}
	public function views() {
		echo '<ul class="subsubsub">' . implode( ' | ', $this->get_views() ) . '</ul>';
	}
	public function search_box( $text, $id ) {
		echo '<input type="search" id="' . esc_attr( $id ) . '-input" name="s"><button>' . esc_html( $text ) . '</button>';
	}
	public function display() {
		$this->extra_tablenav( 'top' );
		echo '<table>';
		if ( ! $this->items ) {
			echo '<tr><td>';
			$this->no_items();
			echo '</td></tr>';
		}
		foreach ( $this->items as $item ) {
			echo '<tr>';
			foreach ( array_keys( $this->get_columns() ) as $column ) {
				echo '<td>' . $this->{'column_' . $column}( $item ) . $this->handle_row_actions( $item, $column, 'name' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</table>';
	}
}

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-hearthpulse-users/store.php';
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-hearthpulse-users/admin.php';

$failures = array();
function check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		$GLOBALS['failures'][] = $what;
	}
}
function page( array $get = array() ): string {
	$GLOBALS['_GET'] = $get;
	$_GET            = $get;
	ob_start();
	try {
		HS_HearthPulse_Users_Admin::render();
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
}

// Fixture database shared with the integration suite.
require dirname( __DIR__ ) . '/hearthpulse-users/fixture-db.php';
$path = tempnam( sys_get_temp_dir(), 'hs-hp-users-' );
$now  = time();
hs_hp_users_fixture_db( $path, $now );
$digest = hash_file( 'sha256', $path );

// Environment gate: production reads the HearthPulse file, staging never, local only a fixture.
$GLOBALS['env'] = 'production';
check( HS_HearthPulse_Users_Store::PRODUCTION_PATH === HS_HearthPulse_Users_Store::configured_path(), 'production uses the HearthPulse file' );
$GLOBALS['home'] = 'https://hs-manacost.com';
check( HS_HearthPulse_Users_Store::PRODUCTION_PATH === HS_HearthPulse_Users_Store::configured_path(), 'the .com mirror is production' );
$GLOBALS['home'] = 'https://test.hs-manacost.ru';
check( '' === HS_HearthPulse_Users_Store::configured_path(), 'staging host never reads the file, even if its environment says production' );
$GLOBALS['home'] = 'https://hs-manacost.ru';
$GLOBALS['env']     = 'staging';
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => $path );
check( '' === HS_HearthPulse_Users_Store::configured_path(), 'staging never reads a database, even through the filter' );
$GLOBALS['env'] = 'development';
check( '' === HS_HearthPulse_Users_Store::configured_path(), 'development never reads a database' );
$GLOBALS['env']     = 'local';
$GLOBALS['filters'] = array();
check( '' === HS_HearthPulse_Users_Store::configured_path(), 'local has no default file' );
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => 'relative.sqlite' );
check( '' === HS_HearthPulse_Users_Store::configured_path(), 'relative paths are refused' );
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => $path );
check( $path === HS_HearthPulse_Users_Store::configured_path(), 'local accepts a fixture through the filter' );

// Queries.
$store   = new HS_HearthPulse_Users_Store( $path );
$summary = $store->summary();
check( 64 === $summary['total'], 'total' );
check( 2 === $summary['paid'] && 62 === $summary['unpaid'], 'paid and unpaid' );
check( 1 === $summary['boosty'] && 1 === $summary['telegram'] && 1 === $summary['manual'], 'sources' );
check( 1 === $summary['admins'] && 2 === $summary['new_week'] && 1 === $summary['active'] && 1 === $summary['newsletter'], 'admins, new, active, newsletter' );

$base = HS_HearthPulse_Users_Admin::filters();
$find = static function ( array $filters ) use ( $store, $base ): array {
	$page = $store->users( array_merge( $base, $filters ) );
	return array( array_column( $page['rows'], 'id' ), $page['total'] );
};
list( $ids, $total ) = $find( array() );
check( 64 === $total && 50 === count( $ids ) && 'anna_1f2e' === $ids[0], 'first page is newest first, 50 rows' );
list( $ids ) = $find( array( 'paged' => 2 ) );
check( 14 === count( $ids ) && 'boss' === end( $ids ), 'second page holds the rest' );
list( $ids ) = $find( array( 'paged' => 99 ) );
check( 14 === count( $ids ), 'a page past the end shows the last page' );
check( array( 'anna_1f2e' ) === $find( array( 'search' => 'анна' ) )[0], 'search is case-insensitive for Cyrillic names' );
check( array( 'anna_1f2e' ) === $find( array( 'search' => 'ANNA@example' ) )[0], 'search by email' );
check( array( 'anna_1f2e' ) === $find( array( 'search' => '@anna_tg' ) )[0], 'search by Telegram username' );
check( array( 'anna_1f2e' ) === $find( array( 'search' => '77' ) )[0], 'search by profile number' );
check( array( 'user7' ) === $find( array( 'search' => 'user7' ) )[0], 'search by id' );
check( array() === $find( array( 'search' => '%' ) )[0], 'LIKE wildcards are literal' );
check( 64 === $find( array( 'search' => '@' ) )[1] && array() === $find( array( 'search' => '@nobody' ) )[0], 'a lone @ is a plain address search' );
check( array( 'anna_1f2e', 'gift' ) === $find( array( 'view' => 'paid' ) )[0], 'paid view' );
check( array( 'boss' ) === $find( array( 'view' => 'admins' ) )[0], 'admins view' );
check( array( 'anna_1f2e' ) === $find( array( 'source' => 'boosty' ) )[0], 'Boosty source' );
check( array( 'gift' ) === $find( array( 'source' => 'manual' ) )[0], 'manual grants exclude expired ones' );
check( array( 'boss' ) === $find( array( 'provider' => 'google_oauth' ) )[0], 'provider filter' );
check( array( 'anna_1f2e' ) === $find( array( 'newsletter' => '1' ) )[0], 'newsletter filter' );
list( $ids ) = $find( array( 'orderby' => 'seen' ) );
check( array( 'anna_1f2e', 'user5' ) === array_slice( $ids, 0, 2 ), 'last seen order puts accounts without sessions last' );

$detail = $store->user( 'anna_1f2e' );
check( null !== $detail && 2 === count( $detail['identities'] ) && 1 === count( $detail['sessions'] ) && 2 === count( $detail['checks'] ), 'detail' );
check( null === $store->user( 'nobody' ), 'unknown id' );
$flat = json_encode( $detail, JSON_UNESCAPED_UNICODE );
foreach ( array( 'password_hash', 'token_hash', 'SECRET', 'boosty_json', 'detail_json', 'payload_json', 'entitlements_json' ) as $secret ) {
	check( ! str_contains( $flat, $secret ), "detail never selects {$secret}" );
}

// Filters from the URL accept only known values.
$_GET  = array( 'view' => 'evil', 'source' => 'x', 'provider' => "email' OR 1", 'orderby' => 'u.password_hash', 'order' => 'sideways', 'paged' => '-3', 's' => str_repeat( 'я', 300 ) );
$clean = HS_HearthPulse_Users_Admin::filters();
check( '' === $clean['view'] && '' === $clean['source'] && '' === $clean['provider'] && 'created' === $clean['orderby'] && 'desc' === $clean['order'] && 3 === $clean['paged'] && 100 === mb_strlen( $clean['search'] ), 'URL filters are allow-listed' );
$_GET = array( 'paged' => '0' );
check( 1 === HS_HearthPulse_Users_Admin::filters()['paged'], 'page zero becomes one' );

// Rendered screens.
$GLOBALS['env'] = 'local';
$html           = page();
check( str_contains( $html, 'Анна Ковалёва' ) === false && str_contains( $html, 'АннаНик' ), 'list shows the nickname first' );
check( str_contains( $html, 'Anna@Example.test' ) && str_contains( $html, 'https://hearthpulse.net/id/77' ), 'list shows email and profile link' );
check( str_contains( $html, 'Есть · Boosty, Telegram' ) && str_contains( $html, 'Есть · выдана вручную' ), 'subscription text' );
check( str_contains( $html, 'Почта, Telegram' ), 'providers' );
check( str_contains( $html, 'С подпиской <span class="count">(2)</span>' ), 'views carry totals' );
check( str_contains( page( array( 'view' => 'admins' ) ), 'администратор, заблокирован' ), 'role and block are spelled out' );
$detail_html = page( array( 'hp_user' => 'anna_1f2e' ) );
check( str_contains( $detail_html, 'Chrome · Windows' ) && str_contains( $detail_html, 'anna_tg' ) && str_contains( $detail_html, 'match_finished' ), 'detail sections' );
check( str_contains( page( array( 'hp_user' => 'gift' ) ), 'Стример' ), 'manual grant note' );
$late = page( array( 'hp_user' => 'late' ) );
check( str_contains( $late, 'Истекла' ) && str_contains( $late, '<td>Нет</td>' ) && ! str_contains( $late, 'выдана вручную' ), 'expired grant gives no access' );
foreach ( array( $html, $detail_html ) as $screen ) {
	check( ! str_contains( $screen, 'SECRET' ), 'no hashes or raw JSON on screen' );
}
check( str_contains( page( array( 'hp_user' => '../etc' ) ), 'Пользователь не найден' ), 'invalid id is not queried' );
check( str_contains( page( array( 's' => 'zzz-nothing' ) ), 'Никого не нашли' ), 'empty search state' );

$GLOBALS['env'] = 'staging';
$staging        = page();
check( str_contains( $staging, 'только в админке основного сайта' ) && ! str_contains( $staging, '@example.test' ), 'staging shows a notice and no accounts' );

$GLOBALS['env']     = 'local';
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => $path . '.missing' );
check( str_contains( page(), 'не найден или недоступен' ), 'missing file is an error state' );
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => $path );

$GLOBALS['can'] = false;
try {
	page();
	check( false, 'non-administrators are refused' );
} catch ( HS_Test_Die $refused ) {
	check( 'Недостаточно прав.' === $refused->getMessage(), 'refusal message' );
}
try {
	HS_HearthPulse_Users_Admin::load();
	check( false, 'load refuses non-administrators' );
} catch ( HS_Test_Die $refused ) {
	check( array() === $GLOBALS['styles'], 'no assets for refused users' );
}

// Dates: ISO text and milliseconds.
check( '01.01.2026 00:00' === HS_HearthPulse_Users_Admin::date( '2026-01-01T00:00:00.000Z' ), 'ISO date' );
check( '01.01.2026 00:00' === HS_HearthPulse_Users_Admin::date( 1767225600000 ), 'millisecond date' );
check( '—' === HS_HearthPulse_Users_Admin::date( null ) && 'Нет' === HS_HearthPulse_Users_Admin::date( '', 'Нет' ), 'empty date' );

clearstatcache();
check( hash_file( 'sha256', $path ) === $digest, 'the database file is never written' );
@unlink( $path );

if ( $failures ) {
	echo 'FAIL: ' . implode( '; ', $failures ) . "\n";
	exit( 1 );
}
echo "PASS\n";
