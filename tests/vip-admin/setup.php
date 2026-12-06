<?php
// Disposable VIP admin fixture for the integration WordPress (never production).
// Prints JSON: article ids, a throwaway bot secret for the REST checks and a snapshot of every svl_* option.
function vip_fixture_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

wp_set_current_user( 1 );
global $wpdb;

// Idempotent for --reuse: drop what an earlier run left behind.
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_content LIKE '%[vip\\_locker%'" ) as $old_post ) { // phpcs:ignore WordPress.DB
	wp_delete_post( (int) $old_post, true );
}
delete_option( 'svl_code_posts_scanned_at' );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}svl_unlocks" ); // phpcs:ignore WordPress.DB

$posts = array();
foreach ( array(
	'T6aHd'       => 'Гайд по Охотнику на демонов',
	'12345'       => 'Колоды недели',
	'winter-2026' => 'Зимний набор: что собрать первым',
) as $code => $title ) {
	$posts[ $code ] = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => "Открытая часть.\n\n[vip_locker code=\"{$code}\" teaser=\"Подписчикам\"]Закрытая часть[/vip_locker]",
		)
	);
	vip_fixture_check( $posts[ $code ] > 0, 'Article created: ' . $code );
}

$now = time();
update_option( 'svl_locker_stats', array( 'T6aHd' => 42, '12345' => 17, 'winter-2026' => 5, 'old-code' => 2 ) );
update_option(
	'svl_code_posts',
	array(
		'T6aHd'       => array( $posts['T6aHd'] ),
		'12345'       => array( $posts['12345'] ),
		'winter-2026' => array( $posts['winter-2026'] ),
	),
	false
);
$fails = array();
foreach ( array(
	array( 'T6aHd', 't6ahd ', 1 ),
	array( 'T6aHd', 'T6aH', 2 ),
	array( 'T6aHd', '<img src=x onerror="window.__svlXss=1">', 3 ),
	array( 'T6aHd', 'qwerty', 30 ),
	array( '12345', '12354', 5 ),
	array( '12345', '', 50 ),
	array( '12345', '1', 100 ),
	array( 'winter-2026', 'winter2026', 200 ),
	array( 'winter-2026', 'зима', 400 ),
) as $i => $row ) {
	$fails[] = array(
		't' => $now - $row[2] * HOUR_IN_SECONDS,
		'a' => $row[1],
		'c' => $row[0],
		'p' => $posts[ $row[0] ],
	);
}
update_option( 'svl_failed_attempts', $fails, false );

$token = static function () {
	return bin2hex( random_bytes( 16 ) );
};
$links = array(
	$token() => array( 'code' => 'T6aHd', 'created' => $now - 3 * DAY_IN_SECONDS, 'expires' => $now + 27 * DAY_IN_SECONDS, 'used_at' => 0, 'used_ip' => '', 'note' => 'Стример <b>Х</b>' ),
	$token() => array( 'code' => '12345', 'created' => $now - 600, 'expires' => $now + 300, 'used_at' => 0, 'used_ip' => '', 'post_id' => $posts['12345'], 'note' => 'tg-bot:777000111' ),
	$token() => array( 'code' => '12345', 'created' => $now - 2 * DAY_IN_SECONDS, 'expires' => $now - DAY_IN_SECONDS, 'used_at' => $now - 2 * DAY_IN_SECONDS + 120, 'used_ip' => '203.0.113.7', 'post_id' => $posts['12345'], 'note' => 'tg-bot:777000222' ),
	$token() => array( 'code' => 'winter-2026', 'created' => $now - 40 * DAY_IN_SECONDS, 'expires' => $now - 10 * DAY_IN_SECONDS, 'used_at' => 0, 'used_ip' => '', 'note' => '' ),
	$token() => array( 'code' => 'T6aHd', 'created' => $now - 3600, 'expires' => 0, 'used_at' => 0, 'used_ip' => '', 'note' => 'Без срока' ),
);
update_option( 'svl_magic_tokens', $links, false );

$secret = bin2hex( random_bytes( 32 ) );
update_option( 'svl_bot_secret', $secret );
update_option( 'svl_bot_token_ttl', '900' );

// Settings as production stores them (strings from the old form).
foreach ( array(
	'svl_telegram_url'    => 'https://t.me/manacost_ru',
	'svl_boosty_url'      => 'https://boosty.to/kolodahearthstone',
	'svl_default_code'    => '12345',
	'svl_default_message' => 'Этот материал доступен подписчикам.',
	'svl_default_banner'  => '',
	'svl_cookie_days'     => '7',
	'svl_theme'           => 'cream',
	'svl_garland_enabled' => '1',
	'svl_geo_external'    => '0',
) as $key => $value ) {
	update_option( $key, $value );
}

// Unlock log for the 30-day chart, countries and sources.
if ( function_exists( 'svl_pro_install_tables' ) ) {
	svl_pro_install_tables();
}
if ( function_exists( 'svl_geo_maybe_migrate_column' ) ) {
	delete_option( 'svl_geo_column_added' );
	svl_geo_maybe_migrate_column();
}
$table = $wpdb->prefix . 'svl_unlocks';
$codes = array( 'T6aHd', 'T6aHd', 'T6aHd', '12345', '12345', 'winter-2026' );
$hosts = array( 't.me', 'www.google.com', 'yandex.ru', '', 'boosty.to' );
$geo   = array( 'RU', 'RU', 'RU', 'KZ', 'BY', 'DE' );
for ( $i = 0; $i < 48; $i++ ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->insert(
		$table,
		array(
			'code'       => $codes[ $i % count( $codes ) ],
			'post_id'    => $posts['T6aHd'],
			'referer'    => '',
			'ref_host'   => $hosts[ $i % count( $hosts ) ],
			'country'    => $geo[ $i % count( $geo ) ],
			'is_fail'    => 0 === $i % 5 ? 1 : 0,
			'attempted'  => '',
			'created_at' => $now - ( $i % 27 ) * DAY_IN_SECONDS - $i * 60,
		)
	);
}
vip_fixture_check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) >= 48, 'Unlock log seeded' ); // phpcs:ignore WordPress.DB

// Snapshot of every stored VIP option (raw database values) for the round-trip check.
$snapshot = array();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'svl\\_%'", ARRAY_A ) as $row ) {
	$snapshot[ $row['option_name'] ] = $row['option_value'];
}
vip_fixture_check( isset( $snapshot['svl_bot_secret'], $snapshot['svl_cookie_days'], $snapshot['svl_magic_tokens'] ), 'Snapshot holds the VIP options' );

echo wp_json_encode(
	array(
		'posts'      => $posts,
		'bot_secret' => $secret,
		'links'      => count( $links ),
		'snapshot'   => $snapshot,
	),
	JSON_UNESCAPED_UNICODE
);
