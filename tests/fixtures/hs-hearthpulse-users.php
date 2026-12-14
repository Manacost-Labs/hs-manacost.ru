<?php
// HS HearthPulse Users: environment gate, read-only queries, filters, pagination, the rendered
// screens, and granting/revoking full access against a throwaway SQLite file shaped like the
// HearthPulse database. Only WordPress boundaries are substituted.
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );
define( 'YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS );

$GLOBALS['env']     = 'production';
$GLOBALS['home']    = 'https://hs-manacost.ru';
$GLOBALS['filters'] = array();
$GLOBALS['can']     = true;
$GLOBALS['styles']  = array();
$GLOBALS['_GET']    = array();

final class HS_Test_Die extends Exception {}
final class HS_Test_Redirect extends Exception {}

function add_filter( ...$args ) {}
function wp_timezone() {
	return new DateTimeZone( 'UTC' );
}
function wp_json_encode( $data ) {
	return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
function wp_nonce_field( $action ) {
	echo '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $action ) . '">';
}
function check_admin_referer( $action ) {
	if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $action ) {
		wp_die( 'Ссылка устарела.' );
	}
	return 1;
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function wp_get_current_user() {
	return (object) array(
		'ID'           => 1,
		'user_login'   => 'owner',
		'display_name' => 'Владелец',
	);
}
function wp_safe_redirect( $url ) {
	throw new HS_Test_Redirect( (string) $url );
}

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
function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp ?? time() );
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
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-hearthpulse-users/access.php';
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
/**
 * Post an access form through load(), as WordPress does before output; returns the redirect arguments.
 */
function post( array $fields ): array {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $fields + array( '_wpnonce' => 'nonce-' . HS_HearthPulse_Users_Admin::NONCE );
	try {
		HS_HearthPulse_Users_Admin::load();
		check( false, 'a posted change redirects' );
		return array();
	} catch ( HS_Test_Redirect $redirect ) {
		parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $args );
		return $args;
	} finally {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array();
	}
}
/** Every row of the tables the screen must never change, as one digest. */
function untouched( string $path ): string {
	$db  = new SQLite3( $path, SQLITE3_OPEN_READONLY );
	$all = '';
	foreach ( array( 'users', 'identities', 'subscriptions', 'sessions', 'subscription_checks', 'tracker_profile_events' ) as $table ) {
		$result = $db->query( "SELECT * FROM {$table} ORDER BY rowid" );
		while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) { // phpcs:ignore
			$all .= json_encode( $row );
		}
	}
	$db->close();
	return hash( 'sha256', $all );
}
function grant_row( string $path, string $id ): ?array {
	$db  = new SQLite3( $path, SQLITE3_OPEN_READONLY );
	$row = $db->querySingle( "SELECT * FROM manual_subscription_grants WHERE user_id = '" . SQLite3::escapeString( $id ) . "'", true );
	$db->close();
	return $row ?: null;
}
function audit_rows( string $path ): array {
	$db     = new SQLite3( $path, SQLITE3_OPEN_READONLY );
	$result = $db->query( 'SELECT actor_user_id, action, entity_type, entity_id, details_json FROM admin_audit_log ORDER BY id' );
	$rows   = array();
	while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) { // phpcs:ignore
		$rows[] = $row;
	}
	$db->close();
	return $rows;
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
check( 1 === $summary['boosty'] && 1 === $summary['telegram'] && 1 === $summary['manual'] && 0 === $summary['expiring'], 'sources' );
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
check( array( 'gift' ) === $find( array( 'view' => 'manual' ) )[0] && array() === $find( array( 'view' => 'expiring' ) )[0], 'manual and expiring views' );
check( array( 'gift' ) === $find( array( 'view' => 'manual', 'search' => 'gift' ) )[0], 'a view combines with search' );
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
check( str_contains( $html, 'Есть · Boosty, Telegram' ) && str_contains( $html, 'Есть · выдана вручную до ' . gmdate( 'd.m.Y', $now + 30 * 86400 ) ), 'subscription text with the manual end date' );
check( str_contains( $html, 'name="users[]" id="hs-hp-cb-gift" value="gift"' ) && str_contains( $html, 'Выбрать Подарок' ), 'row checkboxes are labelled' );
check( str_contains( $html, 'Отозвать<span class="screen-reader-text"> доступ, выданный вручную</span></a>' ) && str_contains( $html, 'Выдать доступ</a>' ) && str_contains( $html, 'Продлить доступ</a>' ), 'row access actions' );
check( str_contains( $html, 'Почта, Telegram' ), 'providers' );
check( str_contains( $html, 'С подпиской <span class="count">(2)</span>' ), 'views carry totals' );
check( str_contains( page( array( 'view' => 'admins' ) ), 'администратор, заблокирован' ), 'role and block are spelled out' );
$detail_html = page( array( 'hp_user' => 'anna_1f2e' ) );
check( str_contains( $detail_html, 'Chrome · Windows' ) && str_contains( $detail_html, 'anna_tg' ) && str_contains( $detail_html, 'match_finished' ), 'detail sections' );
$gift_html = page( array( 'hp_user' => 'gift' ) );
check( str_contains( $gift_html, 'Стример' ) && str_contains( $gift_html, 'data-label="Кто выдал">Boss</td>' ), 'manual grant note and who granted it, by name' );
check( str_contains( $gift_html, 'Доступ выдан вручную до ' ) && str_contains( $gift_html, 'Продлить доступ' ) && str_contains( $gift_html, 'action=hp-revoke' ), 'detail shows the access state, extend and revoke' );
check( str_contains( $gift_html, 'method="post"' ) && str_contains( $gift_html, 'name="_wpnonce" value="nonce-hs_hp_users_access"' ) && str_contains( $gift_html, 'value="30" checked' ), 'grant form carries a nonce and defaults to 30 days' );
$plain = page( array( 'hp_user' => 'user9' ) );
check( str_contains( $plain, 'Доступа, выданного вручную, нет' ) && str_contains( $plain, '>Выдать доступ</button>' ) && ! str_contains( $plain, 'action=hp-revoke' ), 'detail without manual access offers only granting' );

// Bulk actions open a confirmation; nothing changes on GET.
$confirm = page( array( 'action' => 'hp-grant', 'users' => array( 'user5', 'user6', '../bad' ) ) );
check( str_contains( $confirm, 'Выдать полный доступ' ) && str_contains( $confirm, 'Читатель 5' ) && str_contains( $confirm, 'Читатель 6' ) && str_contains( $confirm, 'Выбрано: <strong>2</strong>' ), 'grant confirmation lists the picked accounts' );
check( 2 === substr_count( $confirm, 'name="users[]"' ) && ! str_contains( $confirm, '../bad' ), 'only valid ids reach the form' );
check( str_contains( page( array( 'action2' => 'hp-grant', 'users' => array( 'user5' ) ) ), 'Выдать полный доступ' ), 'the bottom bulk select works too' );
check( ! str_contains( page( array( 'action' => 'hp-grant', 'filter_action' => 'Фильтр', 'users' => array( 'user5' ) ) ), 'Выдать полный доступ' ), '«Фильтр» never opens a bulk action' );
$revoke_none = page( array( 'action' => 'hp-revoke', 'users' => array( 'user5' ) ) );
check( str_contains( $revoke_none, 'нет доступа, выданного вручную' ) && ! str_contains( $revoke_none, 'method="post"' ), 'revoking where there is nothing to revoke offers no button' );
$revoke_gift = page( array( 'action' => 'hp-revoke', 'users' => array( 'gift', 'user5' ) ) );
check( str_contains( $revoke_gift, 'пропадёт у <strong>1</strong>' ) && str_contains( $revoke_gift, 'value="revoke"' ), 'revoke confirmation counts who loses access' );
check( str_contains( page( array( 'action' => 'hp-grant' ) ), 'Никто не выбран' ), 'bulk action without a selection explains the next step' );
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
check( hash_file( 'sha256', $path ) === $digest, 'viewing never writes the database file' );
// ---------- Granting and revoking ----------
$GLOBALS['can']     = true;
$GLOBALS['env']     = 'local';
$GLOBALS['filters'] = array( 'hs_hearthpulse_users_db_path' => $path );
$untouched          = untouched( $path );
$iso                = static fn( int $ts ): string => gmdate( 'Y-m-d\TH:i:s.000\Z', $ts );
$close              = static fn( ?string $value, int $ts ): bool => null !== $value && abs( strtotime( $value ) - $ts ) <= 5;

$args = post( array( 'hp_access' => 'grant', 'users' => array( 'user1' ), 'hp_term' => '30', 'hp_note' => '<b>Победитель</b> конкурса' ) );
check( 'grant' === $args['hp_done'] && '1' === $args['hp_changed'] && 'user1' === $args['hp_user'], 'grant redirects back to the card with the result' );
$row = grant_row( $path, 'user1' );
check( 1 === $row['active'] && $close( $row['expires_at'], time() + 30 * 86400 ) && 'WordPress: Владелец (#1)' === $row['granted_by'] && 'Победитель конкурса' === $row['note'], 'grant writes the row HearthPulse reads' );
check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000Z$/', $row['expires_at'] ) && '{"arena":true,"battlegrounds":true,"standard":true,"contests":true,"guidesArchive":true,"arenaArticles":true,"battlegroundsArticles":true}' === $row['entitlements_json'], 'stored like HearthPulse: JS ISO time and its entitlements' );
$first_end = strtotime( $row['expires_at'] );
post( array( 'hp_access' => 'grant', 'users' => array( 'user1' ), 'hp_term' => '7' ) );
$row = grant_row( $path, 'user1' );
check( $close( $row['expires_at'], $first_end + 7 * 86400 ) && 'Полный доступ до ' . $row['expires_at'] . ' из админки WordPress' === $row['note'], 'days add to running access' );

post( array( 'hp_access' => 'grant', 'users' => array( 'user2' ), 'hp_term' => 'forever' ) );
check( null === grant_row( $path, 'user2' )['expires_at'] && 1 === grant_row( $path, 'user2' )['active'], 'forever stores no end date' );
$args = post( array( 'hp_access' => 'grant', 'users' => array( 'user2' ), 'hp_term' => '30' ) );
check( '0' === $args['hp_changed'] && '1' === $args['hp_kept'] && null === grant_row( $path, 'user2' )['expires_at'], 'a term never shortens access forever' );
check( str_contains( page( array( 'hp_user' => 'user2' ) ), 'Доступ выдан вручную бессрочно' ), 'forever is spelled out on the card' );

$args = post( array( 'hp_access' => 'revoke', 'users' => array( 'late' ) ) );
check( '0' === $args['hp_changed'] && '1' === $args['hp_kept'] && 1 === grant_row( $path, 'late' )['active'] && 3 === count( audit_rows( $path ) ), 'an expired grant has nothing to revoke and is not audited' );
$day  = gmdate( 'Y-m-d', time() + 3 * 86400 );
$args = post( array( 'hp_access' => 'grant', 'users' => array( 'late' ), 'hp_term' => 'date', 'hp_until' => $day ) );
$row  = grant_row( $path, 'late' );
check( '1' === $args['hp_changed'] && $iso( strtotime( $day . ' 23:59:59 UTC' ) ) === $row['expires_at'] && 'WordPress: Владелец (#1)' === $row['granted_by'], 'an expired grant is renewed until the end of the chosen day' );
foreach ( array( '2020-01-01', '', 'tomorrow', gmdate( 'Y-m-d', time() - 86400 ), gmdate( 'Y-m-d' ), '2999-01-01', '2027-02-31' ) as $bad ) {
	$args = post( array( 'hp_access' => 'grant', 'users' => array( 'user3' ), 'hp_term' => 'date', 'hp_until' => $bad ) );
	check( 'date' === ( $args['hp_error'] ?? '' ) && null === grant_row( $path, 'user3' ), "date «{$bad}» is refused" );
}
check( 'term' === post( array( 'hp_access' => 'grant', 'users' => array( 'user3' ), 'hp_term' => '1000' ) )['hp_error'], 'unknown term is refused' );
check( 'term' === post( array( 'hp_access' => 'delete', 'users' => array( 'user3' ) ) )['hp_error'], 'unknown action is refused' );
check( 'empty' === post( array( 'hp_access' => 'grant', 'users' => array( '../x', "a'b" ), 'hp_term' => '30' ) )['hp_error'], 'invalid ids are dropped' );

$args = post( array( 'hp_access' => 'grant', 'users' => array( 'user3', 'user4', 'nobody' ), 'hp_term' => '7' ) );
check( '2' === $args['hp_changed'] && '1' === $args['hp_missing'] && ! isset( $args['hp_user'] ), 'bulk grant reports missing accounts and returns to the list' );
check( 3 === $store->summary()['expiring'], 'expiring count follows new grants (late, user3, user4)' );
check( array( 'late', 'user3', 'user4' ) === $find( array( 'view' => 'expiring' ) )[0], '«Истекает за 7 дней» lists them' );

$args = post( array( 'hp_access' => 'revoke', 'users' => array( 'user1', 'user5' ) ) );
$row  = grant_row( $path, 'user1' );
check( '1' === $args['hp_changed'] && '1' === $args['hp_kept'] && 0 === $row['active'] && 'WordPress: Владелец (#1)' === $row['revoked_by'] && null !== $row['revoked_at'], 'revoke clears active and records who' );
$detail = $store->user( 'user1' );
check( 0 === (int) $detail['grants'][0]['is_active'] && str_contains( page( array( 'hp_user' => 'user1' ) ), 'Отозвана' ), 'a revoked grant shows as revoked' );

$audit = audit_rows( $path );
check( 7 === count( $audit ), 'one audit line per change (' . count( $audit ) . ')' );
$first = json_decode( $audit[0]['details_json'], true );
check( 'WordPress: Владелец (#1)' === $audit[0]['actor_user_id'] && 'user.updated' === $audit[0]['action'] && 'user' === $audit[0]['entity_type'] && 'user1' === $audit[0]['entity_id'], 'audit line in the HearthPulse shape' );
check( false === $first['manualAccess']['from']['enabled'] && true === $first['manualAccess']['to']['enabled'] && 'wordpress' === $first['via'], 'audit details say from, to and where' );
$renewed = json_decode( $audit[3]['details_json'], true );
check( 'late' === $audit[3]['entity_id'] && false === $renewed['manualAccess']['from']['enabled'] && null === $renewed['manualAccess']['from']['expiresAt'], 'renewing an expired grant is audited from «no access»' );
$last = json_decode( end( $audit )['details_json'], true );
check( true === $last['manualAccess']['from']['enabled'] && false === $last['manualAccess']['to']['enabled'], 'revoke is audited' );

// Refusals change nothing.
$before = audit_rows( $path );
try {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = array( 'hp_access' => 'grant', 'users' => array( 'user9' ), 'hp_term' => '30', '_wpnonce' => 'stolen' );
	HS_HearthPulse_Users_Admin::load();
	check( false, 'a forged form is refused' );
} catch ( HS_Test_Die $refused ) {
	check( 'Ссылка устарела.' === $refused->getMessage(), 'nonce is checked' );
}
$GLOBALS['can'] = false;
try {
	post( array( 'hp_access' => 'grant', 'users' => array( 'user9' ), 'hp_term' => '30' ) );
	check( false, 'non-administrators cannot grant' );
} catch ( HS_Test_Die $refused ) {
	check( 'Недостаточно прав.' === $refused->getMessage(), 'capability is checked before the change' );
}
$GLOBALS['can'] = true;
$GLOBALS['env'] = 'staging';
try {
	post( array( 'hp_access' => 'grant', 'users' => array( 'user9' ), 'hp_term' => '30' ) );
	check( false, 'staging cannot grant' );
} catch ( HS_Test_Die $refused ) {
	check( str_contains( $refused->getMessage(), 'только в админке основного сайта' ), 'staging refuses to write' );
}
$GLOBALS['env'] = 'local';
$lock           = new SQLite3( $path );
$lock->exec( 'BEGIN EXCLUSIVE' );
$started = microtime( true );
check( 'busy' === ( post( array( 'hp_access' => 'grant', 'users' => array( 'user9' ), 'hp_term' => '30' ) )['hp_error'] ?? '' ), 'a locked database is reported, not hung on' );
check( microtime( true ) - $started < 8, 'the lock wait is bounded' );
$lock->exec( 'ROLLBACK' );
$lock->close();
check( null === grant_row( $path, 'user9' ) && $before === audit_rows( $path ), 'refused and failed changes write nothing' );
check( $untouched === untouched( $path ), 'accounts, logins, subscriptions, sessions and checks are never changed' );

// Result notices after the redirect.
$done = page( array( 'hp_done' => 'grant', 'hp_changed' => '2', 'hp_kept' => '1', 'hp_missing' => '1' ) );
check( str_contains( $done, 'Доступ выдан: 2.' ) && str_contains( $done, 'уже бессрочный доступ' ) && str_contains( $done, 'Не нашли в базе: 1.' ) && str_contains( $done, 'notice-success' ), 'grant notice' );
check( str_contains( page( array( 'hp_done' => 'revoke', 'hp_changed' => '0', 'hp_kept' => '1' ) ), 'notice-warning' ), 'nothing revoked is a warning' );
check( str_contains( page( array( 'hp_error' => 'busy' ) ), 'Ничего не изменилось' ) && ! str_contains( page( array( 'hp_error' => '<script>' ) ), 'notice-error' ), 'error notices are allow-listed' );
check( array( 'a', 'hp_done', 'hp_changed', 'hp_kept', 'hp_missing', 'hp_error' ) === HS_HearthPulse_Users_Admin::removable_args( array( 'a' ) ), 'result arguments are removable' );
@unlink( $path );

if ( $failures ) {
	echo 'FAIL: ' . implode( '; ', $failures ) . "\n";
	exit( 1 );
}
echo "PASS\n";
