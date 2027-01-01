<?php
// Search text rules and ranking without a database; only WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'YEAR_IN_SECONDS', 31536000 );
function mysql2date( $format, $date ) { return gmdate( $format, strtotime( $date . ' UTC' ) ); }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$dir = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-search';
require $dir . '/text.php';
require $dir . '/engine.php';
require $dir . '/api.php';

// Russian forms share a stem; Latin words only lose a plural s.
foreach ( array( 'колоды' => 'колод', 'колода' => 'колод', 'колодам' => 'колод', 'друида' => 'друид', 'друиды' => 'друид', 'магов' => 'маг', 'паладином' => 'паладин', 'обновления' => 'обновлен', 'обновление' => 'обновлен', 'жреца' => 'жрец', 'decks' => 'deck', 'warrior' => 'warrior', 'ёж' => 'ёж' ) as $word => $stem ) {
	check( $stem === HS_Search_Text::stem( $word ), "stem($word) = " . HS_Search_Text::stem( $word ) );
}
check( 'елка тайфун 37 0 2' === HS_Search_Text::normalize( 'Ёлка: «Тайфун» — 37.0.2!' ), 'normalize: ё, punctuation, numbers' );
check( array( 'колод', 'маг', 'новичк' ) === HS_Search_Text::stems( 'Колода мага для новичков' ), 'stop words dropped, stems unique' );
check( ' колод маг ' === HS_Search_Text::stem_field( 'Колоды мага' ), 'stored field is space padded' );
check( 'привет' === HS_Search_Text::swap_layout( 'ghbdtn' ) && 'warrior' === HS_Search_Text::swap_layout( 'цфккшщк' ), 'keyboard layout swaps both ways' );
check( '' === HS_Search_Text::swap_layout( '123' ), 'nothing to swap' );

// Ranking: title matches beat body-only matches; at equal match a fresh article beats a 2016 one.
$now  = strtotime( '2026-12-01 00:00:00 UTC' );
$row  = static function ( string $title, string $published, string $extra = '', int $views = 0 ): array {
	return array( 'object_id' => 1, 'kind' => 'post', 'title' => $title, 'title_norm' => HS_Search_Text::normalize( $title ), 'title_stems' => HS_Search_Text::stem_field( $title ), 'extra_stems' => HS_Search_Text::stem_field( $extra ), 'label' => '', 'url' => '/x/', 'thumb' => '', 'published' => $published, 'views' => $views );
};
$stems = HS_Search_Text::stems( 'колода мага' );
$fresh = HS_Search_Engine::score( $row( 'Каронитовый Маг — лучшая взрывная колода', '2026-02-26 10:00:00', '', 2000 ), $stems, 'колода мага', $now );
$old   = HS_Search_Engine::score( $row( 'Базовая колода Мага', '2015-01-04 10:00:00', '', 90000 ), $stems, 'колода мага', $now );
$tag   = HS_Search_Engine::score( $row( 'Обзор нового дополнения', '2026-11-20 10:00:00', 'Колоды Маг' ), $stems, 'колода мага', $now );
check( $fresh > $old, "fresh title match ($fresh) outranks a popular 2015 one ($old)" );
check( $fresh > $tag, "title match ($fresh) outranks a category-only match ($tag)" );
check( HS_Search_Engine::score( $row( 'Друид', '2026-11-01 00:00:00' ), array( 'друид' ), 'друид', $now ) > HS_Search_Engine::score( $row( 'Друиды и драконы', '2026-11-01 00:00:00' ), array( 'друид' ), 'друид', $now ), 'exact title beats a longer one' );

// Public item: only display fields, dates in the site format, no date for categories.
$item = HS_Search_Api::item( $row( 'Друид', '2026-07-09 12:00:00' ) );
check( array( 'title', 'url', 'thumb', 'label', 'date' ) === array_keys( $item ) && '9.07.2026' === $item['date'], 'item shape: ' . json_encode( $item ) );
check( '' === HS_Search_Api::item( array( 'kind' => 'term' ) + $row( 'Друид', '1970-01-01 00:00:00' ) )['date'], 'categories have no date' );

// An unavailable search must be retried, even when the REST route is served by an HTTP cache.
define( 'HOUR_IN_SECONDS', 3600 );
require $dir . '/index.php';
function get_option( $key, $default = false ) { return $GLOBALS['ready'] ?? $default; }
class WP_REST_Request {
	public function get_param( $key ) { return 'q' === $key ? 'а' : null; }
}
class WP_REST_Response {
	public array $headers = array();
	public function __construct( public array $data ) {}
	public function header( $key, $value ) { $this->headers[ $key ] = $value; }
}
foreach ( array( 0 => 'no-store', 1 => 'public, max-age=120' ) as $ready => $policy ) {
	$response = HS_Search_Api::rest( new WP_REST_Request() );
	check( (bool) $ready === $response->data['ready'] && $policy === $response->headers['Cache-Control'], "Expected $policy" );
}

echo "PASS\n";
