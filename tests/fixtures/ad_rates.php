<?php
// Advertising rates: validation, defaults and escaped public markup; only WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
function sanitize_text_field( $v ) { return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $changed = ( $GLOBALS['options'][ $name ] ?? null ) !== $value; $GLOBALS['options'][ $name ] = $value; $GLOBALS['autoload'] = $autoload; return $changed; }
function shortcode_atts( $pairs, $atts ) { return array_merge( $pairs, array_intersect_key( $atts, $pairs ) ); }
function add_shortcode( $tag, $callback ) { $GLOBALS['shortcodes'][ $tag ] = $callback; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ] = $callback; }
function wp_next_scheduled( $hook ) { return $GLOBALS['cron'][ $hook ] ?? false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['cron'][ $hook ] = $time; return true; }
class WP_Post { public $ID = 316704; public $post_status = 'publish'; }
function get_page_by_path( $path ) { return 'reklama-na-sajte' === $path ? new WP_Post() : null; }
final class Manacost_Cache_Purge { public static function purge_after_post_id_change( int $id ): void { $GLOBALS['purged'][] = $id; } }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-ad-rates';
require $root . '/model.php';
require $root . '/render.php';
require $root . '/cache.php';
HS_Ad_Rates_Render::register();
HS_Ad_Rates_Cache::register();
$nbsp = "\u{00A0}";

// Defaults: every catalog format exists, prices are unset, the unconfirmed deck slot starts hidden.
$data = HS_Ad_Rates_Model::get();
check( 9 === count( $data['formats'] ), 'Catalog has nine formats' );
check( null === $data['formats']['brand']['price'], 'No default prices are invented' );
check( false === $data['formats']['decks']['enabled'], 'Deck feed slot is hidden until the owner enables it' );
check( 'в течение рабочего дня' === $data['settings']['response_time'], 'Response time default' );

// Validation: numbers with spaces are accepted, anything else is rejected with the input kept for correction.
$result = HS_Ad_Rates_Model::sanitize(
	array(
		'formats'  => array(
			'brand'   => array( 'enabled' => '1', 'price' => '15 000', 'unit' => 'week', 'title' => '<b>Брендирование</b>', 'reach' => '106 тыс. посетителей', 'description' => 'Фон' ),
			'inline'  => array( 'enabled' => '1', 'price' => '12abc', 'unit' => 'bogus', 'title' => '' ),
			'popup'   => array( 'price' => '0' ),
			'native'  => array( 'enabled' => '1', 'price' => '-5' ),
			'tg_1_24' => array( 'enabled' => '1', 'price' => '99999999' ),
			'unknown' => array( 'enabled' => '1', 'price' => '1' ),
		),
		'settings' => array( 'package_discount' => '0', 'response_time' => str_repeat( 'я', 200 ), 'vk_subscribers' => array( 'x' ) ),
	)
);
check( array( 'inline', 'native', 'tg_1_24', 'package_discount' ) === array_keys( $result['errors'] ), 'Invalid price and discount fields are reported: ' . implode( ',', array_keys( $result['errors'] ) ) );
check( '12abc' === $result['input']['formats']['inline']['price'], 'Rejected input is kept for correction' );
$long = HS_Ad_Rates_Model::sanitize( array( 'formats' => array( 'brand' => array( 'price' => '1 000 000 000 000 0' ) ), 'settings' => array( 'package_discount' => '95' ) ) );
check( isset( $long['errors']['brand'], $long['errors']['package_discount'] ), 'Long prices are validated whole, not truncated into a valid number; discount above 90 is rejected' );
$clean = $result['data']['formats'];
check( 15000 === $clean['brand']['price'] && true === $clean['brand']['enabled'], 'Spaced number becomes an integer price' );
check( 'Брендирование' === $clean['brand']['title'], 'Tags are stripped from titles' );
check( 'Баннер в статьях' === $clean['inline']['title'] && 'week' === $clean['inline']['unit'], 'Empty title and unknown unit fall back to defaults' );
check( null === $clean['popup']['price'] && false === $clean['popup']['enabled'], 'Zero price means on request; unchecked box hides the format' );
check( ! isset( $clean['unknown'] ), 'Unknown format keys are dropped' );
check( 80 === mb_strlen( $result['data']['settings']['response_time'] ), 'Settings texts are length-limited' );
check( '' === $result['data']['settings']['vk_subscribers'], 'Non-scalar input becomes empty' );

// Storage: only editable values, not autoloaded.
$valid = HS_Ad_Rates_Model::sanitize(
	array(
		'formats'  => array(
			'brand'   => array( 'enabled' => '1', 'price' => '15000', 'unit' => 'week', 'title' => 'Брендирование', 'reach' => '106 тыс. посетителей за 30 дней', 'description' => 'Фон и шапка' ),
			'inline'  => array( 'enabled' => '1', 'price' => '', 'unit' => 'week', 'title' => 'Баннер', 'reach' => '', 'description' => '' ),
			'tg_1_24' => array( 'enabled' => '1', 'price' => '4500', 'unit' => 'post', 'title' => 'Пост 1/24', 'reach' => '4–5,6 тыс. просмотров', 'description' => '' ),
		),
		'settings' => array( 'package_discount' => '15', 'response_time' => '', 'vk_subscribers' => '12 400', 'vk_views' => '' ),
	)
);
check( array() === $valid['errors'], 'Valid form has no errors' );
check( true === HS_Ad_Rates_Model::save( $valid['data'] ) && false === $GLOBALS['autoload'], 'Saved without autoload' );
check( ! isset( $GLOBALS['options']['hs_ad_rates']['formats']['brand']['platform'] ), 'Platform and thumbnails stay in code' );
check( false === HS_Ad_Rates_Model::save( $valid['data'] ), 'Unchanged save reports no change' );

// Public markup: hidden formats skipped, prices formatted, units only with a price, numbers kept with units.
$site = HS_Ad_Rates_Render::table( HS_Ad_Rates_Model::get(), 'site' );
check( 2 === substr_count( $site, '<tr><td class="hsad-f">' ), 'Only enabled site formats are listed' );
check( str_contains( $site, 'от 15' . $nbsp . '000' . $nbsp . '₽</b><small class="hsad-unit">за неделю</small>' ), 'Price with unit' );
check( str_contains( $site, '<b class="hsad-price">по запросу</b></td>' ), 'Missing price reads as on request without a unit' );
check( str_contains( $site, '106' . $nbsp . 'тыс. посетителей' ), 'Numbers stay attached to units' );
check( str_contains( $site, '<td data-label="Охват">—</td>' ), 'Empty reach shows a dash' );
check( str_contains( HS_Ad_Rates_Render::table( HS_Ad_Rates_Model::get(), 'vk' ), 'Сейчас здесь нет открытых форматов' ), 'Empty platform explains the next step' );
check( '' === $GLOBALS['shortcodes']['hs_ad_formats']( array( 'platform' => 'nope' ) ), 'Unknown platform renders nothing' );

// Escaping of stored values that bypassed the form.
$GLOBALS['options']['hs_ad_rates']['formats']['brand']['title']       = '<script>alert(1)</script>';
$GLOBALS['options']['hs_ad_rates']['formats']['brand']['description'] = '"><img src=x onerror=alert(2)>';
$escaped = $GLOBALS['shortcodes']['hs_ad_formats']( array( 'platform' => 'site' ) );
check( ! str_contains( $escaped, '<script>' ) && ! str_contains( $escaped, '<img' ), 'Stored titles and descriptions are escaped' );
$GLOBALS['options']['hs_ad_rates']['formats']['brand']['price'] = -100;
check( null === HS_Ad_Rates_Model::get()['formats']['brand']['price'], 'Out-of-range stored price is ignored' );

// Single values.
$values = $GLOBALS['shortcodes']['hs_ad_value'];
check( '−15%' === $values( array( 'key' => 'package_discount' ) ), 'Discount label' );
check( 'в течение рабочего дня' === $values( array( 'key' => 'response_time' ) ), 'Empty response time falls back to the default' );
check( '12 400' === $values( array( 'key' => 'vk_subscribers' ) ) && '—' === $values( array( 'key' => 'vk_views' ) ), 'VK values' );
check( '' === $values( array( 'key' => 'options' ) ), 'Unknown keys render nothing' );
$GLOBALS['options']['hs_ad_rates']['settings']['package_discount'] = -5;
check( 'по запросу' === $values( array( 'key' => 'package_discount' ) ), 'Out-of-range stored discount reads as on request' );

// Cache: purge now and once more after the shared throttle window; a pending retry is not duplicated.
HS_Ad_Rates_Cache::refresh();
$first = $GLOBALS['cron']['hs_ad_rates_purge_retry'] ?? 0;
HS_Ad_Rates_Cache::refresh();
check( array( 316704, 316704 ) === $GLOBALS['purged'], 'Each save purges the published advertiser page' );
check( $first > time() && $first === $GLOBALS['cron']['hs_ad_rates_purge_retry'], 'One follow-up purge is scheduled' );
$GLOBALS['actions']['hs_ad_rates_purge_retry']();
check( 3 === count( $GLOBALS['purged'] ), 'Follow-up hook purges again' );

echo "PASS\n";
