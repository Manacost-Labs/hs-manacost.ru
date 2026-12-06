<?php
// Server-side checks after the VIP admin browser run: every stored VIP option is byte-identical to the
// fixture snapshot except the fields the browser deliberately edited.
function vip_verify( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
global $wpdb;
$fixture  = json_decode( (string) file_get_contents( __DIR__ . '/vip-admin-fixture.json' ), true );
$snapshot = $fixture['snapshot'];
$current  = array();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'svl\\_%'", ARRAY_A ) as $row ) {
	$current[ $row['option_name'] ] = $row['option_value'];
}

// Edited on purpose by the browser run.
vip_verify( '9' === ( $current['svl_cookie_days'] ?? null ), 'Settings save stored the edited access days' );
vip_verify( '1200' === ( $current['svl_bot_token_ttl'] ?? null ), 'Bot form stored the edited link lifetime' );
vip_verify( ! isset( $current['svl_bot_secret'] ), '«Отключить бота» deleted the secret' );
$links = maybe_unserialize( $current['svl_magic_tokens'] ?? '' );
vip_verify( is_array( $links ) && count( $links ) === (int) $fixture['links'] + 2 - 1, 'Two links created and one removed: ' . ( is_array( $links ) ? count( $links ) : 'none' ) );
$created = array_filter(
	$links,
	static function ( $link ) {
		return 'integration' === ( $link['note'] ?? '' );
	}
);
vip_verify( 1 === count( $created ), 'One of the two new links is left after removing the other' );
$link = reset( $created );
vip_verify( 'winter-2026' === $link['code'] && 0 === (int) $link['used_at'] && (int) $link['expires'] > time() + 13 * DAY_IN_SECONDS, 'New link keeps code, unused state and 14-day expiry' );

// The rescan rebuilds the code → article map; infrastructure flags may flip on the first admin request.
$changed_by_design = array( 'svl_cookie_days', 'svl_bot_token_ttl', 'svl_bot_secret', 'svl_magic_tokens', 'svl_code_posts', 'svl_code_posts_scanned_at' );
$infrastructure    = array( 'svl_pro_rewrite_flushed', 'svl_db_version', 'svl_geo_column_added' );
foreach ( $snapshot as $name => $value ) {
	if ( in_array( $name, $changed_by_design, true ) || in_array( $name, $infrastructure, true ) ) {
		continue;
	}
	vip_verify( array_key_exists( $name, $current ), "Option {$name} still exists" );
	vip_verify( $current[ $name ] === $value, "Option {$name} is unchanged by the admin round-trip" );
}
$new_options = array_diff( array_keys( $current ), array_keys( $snapshot ), $infrastructure, $changed_by_design );
vip_verify( array() === array_values( $new_options ), 'No new VIP options appeared: ' . implode( ', ', $new_options ) );
$map = maybe_unserialize( $current['svl_code_posts'] ?? '' );
vip_verify( is_array( $map ) && isset( $map['T6aHd'], $map['12345'], $map['winter-2026'] ), 'Rescan found every code in the articles' );
vip_verify( (int) ( $current['svl_code_posts_scanned_at'] ?? 0 ) > time() - HOUR_IN_SECONDS, 'Rescan time stored' );

echo "VIP admin verify: stored options match the fixture except the edited fields\n";
