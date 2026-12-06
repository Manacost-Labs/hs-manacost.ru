<?php
/**
 * Behavioral unit fixture for HS Editor Activity.
 *
 * @package HS_Manacost
 */

define( 'ABSPATH', __DIR__ . '/' );

final class WP_User {
	public int $ID;
	public string $display_name;
	public string $user_login;
	public array $roles;

	public function __construct( int $id, string $display_name, string $login, array $roles = array( 'author' ) ) {
		$this->ID           = $id;
		$this->display_name = $display_name;
		$this->user_login   = $login;
		$this->roles        = $roles;
	}
}

final class WP_Post {
	public int $ID;
	public string $post_author;
	public string $post_title;
	public string $post_date;
	public string $post_content;

	public function __construct( int $id, int $author_id, string $title, string $date, string $content = '' ) {
		$this->ID           = $id;
		$this->post_author  = (string) $author_id;
		$this->post_title   = $title;
		$this->post_date    = $date;
		$this->post_content = $content;
	}
}

final class WP_Roles {
	public array $roles = array(
		'administrator' => array( 'name' => 'Администратор' ),
		'author'        => array( 'name' => 'Автор' ),
	);
}

final class WP_Query {
	public array $posts         = array();
	public int $found_posts     = 0;
	public int $max_num_pages   = 1;
	public static int $run_count = 0;

	public function __construct( array $args ) {
		++self::$run_count;
		$after      = $args['date_query'][0]['after'] ?? '1970-01-01 00:00:00';
		$author_in  = isset( $args['author__in'] ) ? array_map( 'intval', (array) $args['author__in'] ) : null;
		$author_one = isset( $args['author'] ) ? (int) $args['author'] : 0;

		$matched = array();
		foreach ( $GLOBALS['posts'] as $post ) {
			if ( $post->post_date < $after ) {
				continue;
			}
			if ( null !== $author_in && ! in_array( (int) $post->post_author, $author_in, true ) ) {
				continue;
			}
			if ( $author_one > 0 && (int) $post->post_author !== $author_one ) {
				continue;
			}
			$matched[] = $post;
		}

		$this->found_posts = count( $matched );
		$per_page          = max( 1, (int) ( $args['posts_per_page'] ?? 25 ) );
		$paged             = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$this->max_num_pages = max( 1, (int) ceil( $this->found_posts / $per_page ) );
		$this->posts       = array_slice( $matched, ( $paged - 1 ) * $per_page, $per_page );
	}
}

$GLOBALS['users']         = array();
$GLOBALS['user_meta']     = array();
$GLOBALS['posts']         = array();
$GLOBALS['cache']         = array();
$GLOBALS['caps']          = array( 'list_users' => true, 'edit_users' => true, 'edit_posts' => true, 'edit_post' => true );
$GLOBALS['roles']         = new WP_Roles();
$GLOBALS['meta_primed']   = array();
$GLOBALS['wp_list_table'] = null;
$GLOBALS['today_ymd']     = '2026-12-06';

function add_filter( ...$args ) {}
function remove_filter( ...$args ) {}
function add_action( ...$args ) {}
function wp_date( $format, $timestamp = null ) { return $GLOBALS['today_ymd']; }
function get_user_meta( $user_id, $key = '', $single = false ) {
	$val = $GLOBALS['user_meta'][ (int) $user_id ][ $key ] ?? '';
	return $single ? $val : array( $val );
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['user_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function update_meta_cache( $type, $ids ) { $GLOBALS['meta_primed'][] = array( $type, $ids ); }
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['cache'][ $group ][ $key ] ?? false; }
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { $GLOBALS['cache'][ $group ][ $key ] = $data; return true; }
function absint( $val ) { return abs( (int) $val ); }
function current_user_can( $cap, ...$args ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function get_userdata( $id ) { return $GLOBALS['users'][ (int) $id ] ?? false; }
function wp_roles() { return $GLOBALS['roles']; }
function translate_user_role( $name ) { return $name; }
function get_permalink( $id ) { return 'https://hs-manacost.ru/?p=' . (int) $id; }
function get_edit_post_link( $id, $context = 'display' ) { return 'https://hs-manacost.ru/wp-admin/post.php?post=' . (int) $id . '&action=edit'; }
function admin_url( $path = '' ) { return 'https://hs-manacost.ru/wp-admin/' . ltrim( (string) $path, '/' ); }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function strip_shortcodes( $s ) { return preg_replace( '/\[[^\]]+\]/', '', (string) $s ); }
function wp_strip_all_tags( $s, $remove_breaks = false ) {
	$s = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s );
	return strip_tags( (string) $s );
}
function is_user_logged_in() { return ! empty( $GLOBALS['logged_in'] ); }
function wp_create_nonce( $action = -1 ) { return 'nonce_' . $action; }
function number_format_i18n( $n ) { return number_format( (int) $n, 0, '.', ' ' ); }

$GLOBALS['logged_in'] = true;

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-activity/class-hs-editor-activity-store.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-activity/class-hs-editor-activity-tracker.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-activity/class-hs-editor-activity-columns.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-activity/class-hs-editor-activity-stats-view.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-activity/class-hs-editor-activity-stats-admin.php';

$GLOBALS['users'][1] = new WP_User( 1, 'Главред', 'glavred', array( 'administrator' ) );
$GLOBALS['users'][2] = new WP_User( 2, 'TrueBench', 'truebench', array( 'author' ) );
$GLOBALS['users'][3] = new WP_User( 3, 'NewAuthor', 'newauthor', array( 'author' ) );

// 1. Ping hardening: clamp to 120s, wall-clock multi-tab deduplication, clock skew, daily cap & 90-day pruning.
$base_ts = 1796560000;
$r1      = HS_Editor_Activity_Store::record_ping( 2, 250, $base_ts, '2026-12-06' );
check( 120 === $r1['accepted'], 'First ping clamped to MAX_PING_SECONDS (120)' );
check( 120 === $r1['total_today'], 'Total today equals 120' );

// Second open tab pings immediately at same timestamp -> MUST credit 0!
$r2 = HS_Editor_Activity_Store::record_ping( 2, 60, $base_ts, '2026-12-06' );
check( 0 === $r2['accepted'], 'Simultaneous second-tab ping deduplicated to 0' );

// 35 seconds later, spoofed ping claims 120s -> capped to 35s elapsed!
$r3 = HS_Editor_Activity_Store::record_ping( 2, 120, $base_ts + 35, '2026-12-06' );
check( 35 === $r3['accepted'], 'Ping cannot exceed wall-clock elapsed seconds since previous ping' );
check( 155 === $r3['total_today'], 'Total today equals 155' );

// Negative clock skew -> 0 accepted.
$r4 = HS_Editor_Activity_Store::record_ping( 2, 60, $base_ts + 10, '2026-12-06' );
check( 0 === $r4['accepted'], 'Backwards clock skew credits 0' );

// Non-positive seconds rejected.
$r5 = HS_Editor_Activity_Store::record_ping( 2, 0, $base_ts + 200, '2026-12-06' );
check( 0 === $r5['accepted'], 'Zero-second ping rejected' );

// Hard daily cap of 16h (57600s) + 90-day pruning.
$GLOBALS['user_meta'][1][ HS_Editor_Activity_Store::META_DAYS ]      = array(
	'2026-08-01' => 3600,  // > 90 days before 2026-12-06 -> must be pruned!
	'2026-12-05' => 5400,  // 1h 30m
	'2026-12-06' => 57550, // 50s left before 16h cap
);
$GLOBALS['user_meta'][1][ HS_Editor_Activity_Store::META_LAST_PING ] = $base_ts;
$r_cap = HS_Editor_Activity_Store::record_ping( 1, 120, $base_ts + 120, '2026-12-06' );
check( 50 === $r_cap['accepted'], 'Daily cap allows only remaining 50s' );
check( 57600 === $r_cap['total_today'], 'Daily total hits exactly 57600s' );
check( true === $r_cap['capped'], 'Capped flag is true at 16h limit' );

$days_u1 = HS_Editor_Activity_Store::get_days( 1 );
check( ! isset( $days_u1['2026-08-01'] ), 'Entries older than 90 days pruned on write' );
check( 5400 === $days_u1['2026-12-05'], 'Recent days preserved' );

// 2. Summary calculations across periods.
$sample_days = array(
	'2026-10-01' => 7200, // outside 30d window from 2026-12-06, inside 90d window
	'2026-12-04' => 3600, // 1h
	'2026-12-05' => 7200, // 2h
	'2026-12-06' => 4500, // 1h 15m -> 3 active days in 30d, total 15300s, avg 5100s = 1h 25m
);
$s30 = HS_Editor_Activity_Store::summarize_days( $sample_days, 30, '2026-12-06' );
check( 15300 === $s30['total_seconds'], '30d total_seconds excludes older dates' );
check( 3 === $s30['active_days'], '30d active_days=3' );
check( 5100 === $s30['avg_per_active_day'], '30d avg_per_active_day=5100s (1h 25m)' );
check( 510 === $s30['avg_per_calendar_day'], '30d avg_per_calendar_day=510s' );
check( 4500 === $s30['today_seconds'], 'today_seconds=4500s' );

$s90 = HS_Editor_Activity_Store::summarize_days( $sample_days, 90, '2026-12-06' );
check( 22500 === $s90['total_seconds'], '90d window includes 2026-10-01' );
check( 4 === $s90['active_days'], '90d active_days=4' );

// 3. Duration formatting & Russian word counting.
check( '—' === HS_Editor_Activity_Store::format_duration( 0 ), '0s formats as em-dash' );
check( '< 1 мин' === HS_Editor_Activity_Store::format_duration( 42 ), '<60s formats as < 1 мин' );
check( '15 мин' === HS_Editor_Activity_Store::format_duration( 900 ), '900s formats as 15 мин' );
check( '1 ч' === HS_Editor_Activity_Store::format_duration( 3600 ), '3600s formats as 1 ч' );
check( '1 ч 25 мин' === HS_Editor_Activity_Store::format_duration( 5100 ), '5100s formats as 1 ч 25 мин' );
check( 5 === HS_Editor_Activity_Store::count_words( '<p>Привет мир [hs_deck id=1] Hearthstone тест гайд</p>' ), 'Word count strips HTML & shortcodes and counts Cyrillic+Latin' );
// Paired wrapper shortcodes like [su_note] and [vip_locker] must preserve enclosed prose!
$wrapped_article = '[su_note note_color="#eee"]<!-- wp:paragraph --><p>Гайд по Шаману &mdash; лучшая дека! [hs_card id=42]</p><!-- /wp:paragraph -->[vip_locker]Закрытая часть для VIP-читателей с разбором матч-апов.[/vip_locker][/su_note]';
check( 12 === HS_Editor_Activity_Store::count_words( $wrapped_article ), 'Paired wrapper shortcodes preserve enclosed words, got ' . HS_Editor_Activity_Store::count_words( $wrapped_article ) );
check( 0 === HS_Editor_Activity_Store::count_words( ' — &nbsp; [hs_deck id=5] <style>.a{color:red}</style> ' ), 'Punctuation, entities and styles alone count as 0 words' );
check( 4 === HS_Editor_Activity_Store::count_words( '<p>Один</p><p>Два</p>Три<br>Четыре' ), 'Adjacent HTML tags do not merge words' );
check( 5 === HS_Editor_Activity_Store::count_words( '<p>Патч [31 вышел сегодня [hs_deck id=1] отлично</p>' ), 'Unclosed bracket in prose does not erase text before next shortcode' );

// Russian pluralization for word counts.
check( '0 слов' === HS_Editor_Activity_Stats_View::format_words_ru( 0 ), '0 слов' );
check( '1 слово' === HS_Editor_Activity_Stats_View::format_words_ru( 1 ), '1 слово' );
check( '2 слова' === HS_Editor_Activity_Stats_View::format_words_ru( 2 ), '2 слова' );
check( '5 слов' === HS_Editor_Activity_Stats_View::format_words_ru( 5 ), '5 слов' );
check( '11 слов' === HS_Editor_Activity_Stats_View::format_words_ru( 11 ), '11 слов' );
check( '21 слово' === HS_Editor_Activity_Stats_View::format_words_ru( 21 ), '21 слово' );
check( "3\xC2\xA0040 слов" === HS_Editor_Activity_Stats_View::format_words_ru( 3040 ), 'Thousands separator uses UTF-8 NBSP, never raw HTML &nbsp; entity' );
check( ! str_contains( esc_html( HS_Editor_Activity_Stats_View::format_words_ru( 3040 ) ), '&nbsp;' ), 'Escaped formatted word count has no double-escaped &nbsp;' );

// Last ping timestamp & daily breakdown sorted newest-first.
check( $base_ts + 35 === HS_Editor_Activity_Store::get_last_ping_ts( 2 ), 'get_last_ping_ts returns latest accepted timestamp' );
$breakdown = HS_Editor_Activity_Store::get_period_days_breakdown( $sample_days, 30, '2026-12-06' );
check( array( '2026-12-06', '2026-12-05', '2026-12-04' ) === array_keys( $breakdown ), 'Daily breakdown excludes old dates and sorts newest-first' );

// Heartbeat nonce refresh for editorial users only.
$hb_editorial = HS_Editor_Activity_Tracker::refresh_heartbeat_nonce( array() );
check( isset( $hb_editorial['hs_editor_activity_nonce'] ), 'Heartbeat attaches fresh nonce for edit_posts users' );
$GLOBALS['caps']['edit_posts'] = false;
$hb_denied = HS_Editor_Activity_Tracker::refresh_heartbeat_nonce( array() );
check( ! isset( $hb_denied['hs_editor_activity_nonce'] ), 'Heartbeat omits nonce without edit_posts' );
$GLOBALS['caps']['edit_posts'] = true;

// 4. Batch-loaded users.php columns execute ONE query for all visible users!
$GLOBALS['user_meta'][2][ HS_Editor_Activity_Store::META_DAYS ] = $sample_days;
$GLOBALS['posts'] = array(
	new WP_Post( 10, 2, 'Мета-отчёт Hearthstone', '2026-12-05 14:30:00', '<p>Один два три четыре</p>' ),
	new WP_Post( 11, 2, 'Гайд по Арене', '2026-12-06 10:00:00', '<p>Раз два</p>' ),
	new WP_Post( 12, 1, 'Новости патча', '2026-12-01 09:00:00', '<p>Текст новости</p>' ),
	new WP_Post( 13, 2, 'Старая статья', '2026-09-01 09:00:00', '<p>Старая</p>' ),
);
$GLOBALS['wp_list_table'] = (object) array(
	'items' => array( $GLOBALS['users'][1], $GLOBALS['users'][2], $GLOBALS['users'][3] ),
);

WP_Query::$run_count = 0;
HS_Editor_Activity_Columns::reset_cache();
$cols = HS_Editor_Activity_Columns::add_columns( array( 'username' => 'Имя' ) );
check( isset( $cols[ HS_Editor_Activity_Columns::COL_WORK_TIME ] ), 'Work time column registered' );
check( isset( $cols[ HS_Editor_Activity_Columns::COL_ARTICLES ] ), '30d articles column registered' );

$u2_time  = HS_Editor_Activity_Columns::render_column( '', HS_Editor_Activity_Columns::COL_WORK_TIME, 2 );
$u2_posts = HS_Editor_Activity_Columns::render_column( '', HS_Editor_Activity_Columns::COL_ARTICLES, 2 );
$u3_time  = HS_Editor_Activity_Columns::render_column( '', HS_Editor_Activity_Columns::COL_WORK_TIME, 3 );
$u1_posts = HS_Editor_Activity_Columns::render_column( '', HS_Editor_Activity_Columns::COL_ARTICLES, 1 );

check( 1 === WP_Query::$run_count, 'All visible rows batch-loaded in exactly ONE WP_Query, got ' . WP_Query::$run_count );
check( str_contains( $u2_time, '1 ч 25 мин / дн' ), 'User 2 average rendered' );
check( str_contains( $u2_time, 'сегодня: 1 ч 15 мин' ), 'User 2 today subtitle rendered' );
check( str_contains( $u2_posts, '>2</a>' ), 'User 2 has 2 published posts in 30 days' );
check( str_contains( $u2_posts, 'page=hs-editor-stats' ), 'Articles column links to stats screen' );
check( str_contains( $u3_time, '—' ), 'User 3 with no data renders dash' );
check( str_contains( $u1_posts, '>1</a>' ), 'User 1 has 1 published post in 30 days' );

// 5. Stats admin rows, KPIs and published articles query.
$rows = HS_Editor_Activity_Stats_Admin::build_user_rows( array_values( $GLOBALS['users'] ), 30 );
check( 1 === $rows[0]['user_id'], 'Rows sorted by total active time desc' );
check( 2 === $rows[1]['user_id'], 'Second row is user 2' );
$kpis = HS_Editor_Activity_Stats_Admin::build_kpis( $rows );
check( 2 === $kpis['active_authors'], '2 active authors in KPIs' );
check( 3 === $kpis['published_count'], '3 total published posts in 30d KPIs' );

$u2_articles = HS_Editor_Activity_Store::get_published_posts( 2, 30, 25, 1, '2026-12-06' );
check( 2 === $u2_articles['total'], 'Published articles query returns 2 posts for user 2 in 30d' );
check( 'Мета-отчёт Hearthstone' === $u2_articles['posts'][0]['title'], 'Article title populated' );
check( 4 === $u2_articles['posts'][0]['word_count'], 'Article word count populated' );

// Author scope alignment when viewing all editorial authors.
$GLOBALS['posts'][] = new WP_Post( 14, 999, 'Пост внешнего автора', '2026-12-05 12:00:00', '<p>Текст</p>' );
$scoped_articles    = HS_Editor_Activity_Store::get_published_posts( 0, 30, 25, 1, '2026-12-06', array( 1, 2, 3 ) );
check( 3 === $scoped_articles['total'], 'Scoped all-authors articles match editorial KPI count (3), got ' . $scoped_articles['total'] );
check( array( '2026-12-06' => 4500, '2026-12-05' => 7200, '2026-12-04' => 3600 ) === $rows[1]['daily_breakdown'], 'Row daily_breakdown populated' );
check( $base_ts + 35 === $rows[1]['last_ping_ts'], 'Row last_ping_ts populated' );

// Hidden columns when user lacks list_users.
$GLOBALS['caps']['list_users'] = false;
$no_cols = HS_Editor_Activity_Columns::add_columns( array( 'username' => 'Имя' ) );
check( ! isset( $no_cols[ HS_Editor_Activity_Columns::COL_WORK_TIME ] ), 'Columns hidden without list_users' );

echo "PASS\n";
