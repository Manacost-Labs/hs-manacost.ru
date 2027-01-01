<?php
/**
 * Behavioral tests for HS_Fun_Decks_Data and HS_Fun_Decks_Page.
 *
 * @package HSManacost
 */

define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['opts']    = array();
$GLOBALS['filters'] = array();
$GLOBALS['actions'] = array();
$GLOBALS['scripts'] = array();
$GLOBALS['styles']  = array();
$GLOBALS['purged']  = array();
$GLOBALS['cleared'] = array();
$GLOBALS['status']  = 0;

function wp_strip_all_tags( $s ) {
	return strip_tags( (string) $s );
}
function get_option( $key, $default = false ) {
	return $GLOBALS['opts'][ $key ] ?? $default;
}
function update_option( $key, $data, $autoload = null ) {
	if ( false !== $autoload ) {
		throw new Exception( 'Autoload must be false' );
	}
	$GLOBALS['opts'][ $key ] = $data;
	return true;
}
function is_wp_error( $data ) {
	return false;
}
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][] = $cb;
}
function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $hook ][] = $cb;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function wp_clear_scheduled_hook( $hook ) {
	$GLOBALS['cleared'][] = $hook;
	return 1;
}
function wp_next_scheduled( $hook ) {
	return false;
}
function wp_schedule_event( $ts, $recurrence, $hook ) {
	return true;
}
function wp_unslash( $value ) {
	return $value;
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}
function add_query_arg( $args, $url = '' ) {
	if ( ! is_array( $args ) || array() === $args ) {
		return $url;
	}
	return $url . '?' . http_build_query( $args );
}
function home_url( $path = '' ) {
	return 'https://hs-manacost.ru' . $path;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function plugin_dir_url( $file ) {
	return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-fun-decks/';
}
function plugins_url( $path = '', $plugin = '' ) {
	return 'https://hs-manacost.ru/wp-content/mu-plugins/' . ltrim( (string) $path, './' );
}
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
	$GLOBALS['styles'][ $handle ] = array(
		'src' => $src,
		'ver' => $ver,
	);
}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
	$GLOBALS['scripts'][ $handle ] = array(
		'src'  => $src,
		'deps' => $deps,
		'ver'  => $ver,
		'args' => $args,
	);
}
function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp ?? time() );
}
function status_header( $code ) {
	$GLOBALS['status'] = (int) $code;
}
function wp_safe_redirect( $location, $status = 302 ) {
	throw new Exception( 'Unexpected redirect to ' . $location );
}

class WP_Query {
	public function is_main_query() {
		return true;
	}
	public function is_404() {
		return false;
	}
	public function get( $key ) {
		return 'hs_fun_decks' === $key ? 1 : '';
	}
}
$GLOBALS['wp_query'] = new WP_Query();

class Manacost_Koloda_API {
	public static function get( $path ) {
		if ( '/datasets/hsguru_fun_decks' !== $path ) {
			throw new Exception( 'Unexpected resource' );
		}
		return array( 'data' => $GLOBALS['payload'] );
	}
}

class HS_Category_Archive {
	public static function enqueue_style(): void {}
	public static function art( string $key, string $base ): array {
		return array(
			'kind'   => 'wide',
			'src'    => $base . 'art/' . $key . '-1400.webp',
			'srcset' => '',
			'sizes'  => '',
			'width'  => 1400,
			'height' => 400,
		);
	}
}

class HS_Card_Tile {
	public const RENDER = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/';
	public static function enqueue(): void {}
	public static function html( string $id, string $name, ?int $cost, string $rarity, int $count = 1, array $args = array() ): string {
		return '<a class="hs-alg-tile" data-card="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</a>';
	}
}

function hs_card_tile( string $id, string $name, ?int $cost, string $rarity, int $count = 1, array $args = array() ): string {
	return HS_Card_Tile::html( $id, $name, $cost, $rarity, $count, $args );
}

class HS_Soft_Nav {
	public const HANDLE = 'hs-soft-nav';
	public static function enqueue_controls( string $handle ): void {
		$GLOBALS['styles']['hs-tool-controls'] = array( 'dep' => $handle );
	}
	public static function dependency(): array {
		return array( self::HANDLE );
	}
	public static function region( string $key, string $html ): string {
		return '<div class="hs-swap" data-hs-swap="' . esc_attr( $key ) . '">' . $html . '</div><template data-hs-swap-end="' . esc_attr( $key ) . '"></template>';
	}
}

class HS_Archetypes_Page {
	public static bool $is_disabled = false;
	public static function purge( array $paths ): void {
		$GLOBALS['purged'][] = $paths;
		if ( array( '/fun-decks/' ) !== $paths ) {
			throw new Exception( 'Unexpected purge' );
		}
	}
	public static function disabled(): bool {
		return self::$is_disabled;
	}
	public static function detail_url( string $format, string $slug ): string {
		return 'https://hs-manacost.ru/archetypes/' . ( 'wild' === $format ? 'wild/' : '' ) . $slug . '/';
	}
}

class HS_Archetypes_Render {
	public static function category_base(): string {
		return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-manacost-category-archive/';
	}
}

class HS_Archetypes_Names {
	public static function russian( string $s ): bool {
		return 1 === preg_match( '/[А-Яа-яЁё]/u', $s );
	}
	public static function site_card( int $dbf, string $id = '' ): ?array {
		$known = array(
			6  => array( 'CARD_6', 'Карта шесть', 2, 'common' ),
			7  => array( 'CARD_7', 'Карта семь', 3, 'rare' ),
			88 => array( 'CARD_88', 'Модуль силы', 4, 'legendary' ),
		);
		return $known[ $dbf ] ?? null;
	}
}

require 'wordpress/mu-plugins/hs-archetypes/values.php';

class HS_Archetypes_Data extends HS_Archetypes_Values {
	public static array $catalog = array();
	public static array $dict    = array();
	public static function items( string $format ): array {
		return self::$catalog[ $format ] ?? array();
	}
	public static function item( string $format, string $slug ): ?array {
		return self::$catalog[ $format ][ $slug ] ?? null;
	}
	public static function cards(): array {
		return self::$dict;
	}
	public static function deck_cards( array $deck, array $stats = array(), bool $snapshot_only = false ): ?array {
		$out = array();
		foreach ( $deck['cards'] as list( $dbf, $copies ) ) {
			if ( ! isset( self::$dict[ $dbf ] ) ) {
				return null;
			}
			list( $id, $name, $cost, $rarity ) = self::$dict[ $dbf ];
			$out[]                             = array(
				'dbf'    => (int) $dbf,
				'id'     => (string) $id,
				'name'   => (string) $name,
				'cost'   => $cost,
				'rarity' => (string) $rarity,
				'n'      => (int) $copies,
			);
		}
		return $out;
	}
}

require 'wordpress/mu-plugins/hs-archetypes/render-parts.php';
require 'wordpress/mu-plugins/hs-card-tile/deck.php';
require 'wordpress/mu-plugins/hs-card-library/render.php';
require 'wordpress/mu-plugins/hs-fun-decks/data.php';
require 'wordpress/mu-plugins/hs-fun-decks/render.php';
require 'wordpress/mu-plugins/hs-fun-decks/page.php';

function verify( bool $condition, string $why ): void {
	if ( ! $condition ) {
		throw new Exception( 'FAIL: ' . $why );
	}
}

// Helper to craft valid Hearthstone deckstring bytes: \0 \1 <format> \1 <hero> <1x count> <dbf...> <2x count> <nx count>.
function make_code( int $format, int $hero_dbf, array $single_dbfs ): string {
	$bin = "\0\1" . chr( $format ) . "\1" . chr( $hero_dbf ) . chr( count( $single_dbfs ) );
	foreach ( $single_dbfs as $dbf ) {
		$bin .= chr( $dbf );
	}
	$bin .= "\0\0";
	return base64_encode( $bin );
}

$std_code_a = make_code( 2, 4, array( 6 ) );
$std_code_b = make_code( 2, 4, array( 6, 7 ) );
$std_code_c = make_code( 2, 5, array( 6, 99 ) ); // Card 99 missing from dictionary.
$wild_dk    = make_code( 1, 8, array( 6 ) );
$wild_mage  = make_code( 1, 4, array( 6, 7 ) );
$bad_hero   = make_code( 2, 9, array( 6 ) );

// Mock optional decoder filter: validates hero class + returns sideboards for $std_code_a.
add_filter(
	'hs_archetypes_decode_deck',
	static function ( $fallback, string $code ) use ( $std_code_a, $bad_hero ) {
		if ( $code === $bad_hero ) {
			return array(
				'complete'   => true,
				'heroes'     => array( 9 ),
				'hero_class' => 'warrior',
				'format'     => 2,
				'cards'      => array( 6 => 1 ),
			);
		}
		if ( $code === $std_code_a ) {
			return array(
				'complete'   => true,
				'heroes'     => array( 4 ),
				'hero_class' => 'mage',
				'format'     => 2,
				'cards'      => array( 6 => 1 ),
				'sideboards' => array( 6 => array( 88 => 1 ) ),
			);
		}
		return null;
	},
	10,
	2
);

$t0 = time() - 120;
$payload = array(
	'state'      => 'ok',
	'fetched_at' => gmdate( 'c', $t0 ),
	'data'       => array(
		'structured' => array(
			'rows' => array(
				// Trimmed code, high fun_score > 100, duplicate with lower games should not overwrite higher games.
				array(
					'title'     => '<i>Imbue Mage</i>',
					'class'     => 'Mage',
					'format'    => 'Standard',
					'deck_code' => '  ' . $std_code_a . " \n",
					'games'     => 80,
					'win_rate'  => 55.2,
					'fun_score' => 142.5,
				),
				array(
					'title'     => 'Duplicate Lower Games',
					'class'     => 'Mage',
					'format'    => 'Standard',
					'deck_code' => $std_code_a,
					'games'     => 10,
					'win_rate'  => 40.0,
					'fun_score' => 20,
				),
				// 0.0 winrate vs null winrate sorting test.
				array(
					'title'     => 'Summoner Mage',
					'class'     => 'Mage',
					'format'    => 'Standard',
					'deck_code' => $std_code_b,
					'games'     => 40,
					'win_rate'  => 0,
					'fun_score' => 50,
				),
				array(
					'title'     => 'Mill Paladin',
					'class'     => 'Paladin',
					'format'    => 'Standard',
					'deck_code' => $std_code_c,
					'games'     => 40,
					'win_rate'  => null,
					'fun_score' => 50,
					'streamer'  => 'TestStreamer',
				),
				// Conflicting hero class (provider says Mage, decoder says Warrior) -> must be rejected.
				array(
					'title'     => 'Wrong Hero',
					'class'     => 'Mage',
					'format'    => 'Standard',
					'deck_code' => $bad_hero,
					'games'     => 99,
					'win_rate'  => 70,
					'fun_score' => 99,
				),
				// Wild Whizbang duplicates across two classes -> must be disambiguated in Russian.
				array(
					'title'     => 'Splendiferous Whizbang',
					'class'     => 'Death Knight',
					'format'    => 'Wild',
					'deck_code' => $wild_dk,
					'games'     => 61,
					'win_rate'  => 70.5,
					'fun_score' => 88,
				),
				array(
					'title'     => 'Splendiferous Whizbang',
					'class'     => 'Mage',
					'format'    => 'Wild',
					'deck_code' => $wild_mage,
					'games'     => 50,
					'win_rate'  => 60.0,
					'fun_score' => 85,
				),
				array( 'deck_code' => '???' ),
			),
		),
	),
);

HS_Fun_Decks_Data::sync();

// 1. Trimming, deduplication keeps stronger entry, fun_score > 100 preserved, conflicting hero rejected.
$std_mage = HS_Fun_Decks_Data::rows( 'standard', 'mage', 'score' );
verify( count( $std_mage ) === 2, 'Expected 2 valid Standard Mage decks, got ' . count( $std_mage ) );
verify( $std_mage[0]['code'] === $std_code_a && $std_mage[0]['games'] === 80, 'Trimmed code & stronger duplicate kept' );
verify( abs( $std_mage[0]['score'] - 142.5 ) < 0.01, 'fun_score > 100 preserved, got ' . $std_mage[0]['score'] );

// 2. Winrate sorting places 0.0 above null, and unknown sort key safely falls back to score.
$by_wr = HS_Fun_Decks_Data::rows( 'standard', '', 'winrate' );
verify( count( $by_wr ) === 3, '3 Standard decks total' );
verify( $by_wr[0]['code'] === $std_code_a && $by_wr[1]['code'] === $std_code_b && $by_wr[2]['code'] === $std_code_c, 'Numeric 0% winrate ranks above null winrate' );
$safe_sort = HS_Fun_Decks_Data::rows( 'standard', '', 'nonexistent' );
verify( $safe_sort[0]['code'] === $std_code_a, 'Unknown sort safely defaults to score' );

// 3. Snapshot metadata & per-class counts.
verify( HS_Fun_Decks_Data::updated_at() === $t0, 'updated_at returns snapshot timestamp' );
$counts = HS_Fun_Decks_Data::class_counts( 'standard' );
verify( ( $counts[''] ?? 0 ) === 3 && ( $counts['mage'] ?? 0 ) === 2 && ( $counts['paladin'] ?? 0 ) === 1 && ( $counts['warrior'] ?? 0 ) === 0, 'class_counts accuracy' );

// 4. Stale / empty replacement guards still work.
$payload['data']['structured']['rows'] = array();
$payload['fetched_at']                 = gmdate( 'c', $t0 - 120 );
HS_Fun_Decks_Data::sync();
verify( count( HS_Fun_Decks_Data::rows( 'standard', '' ) ) === 3, 'Stale regression blocked' );
$payload['fetched_at'] = gmdate( 'c', $t0 + 60 );
HS_Fun_Decks_Data::sync();
verify( count( HS_Fun_Decks_Data::rows( 'standard', '' ) ) === 3, 'Empty replacement blocked' );

// 4a. The archetype read from the code replaces the provider's title; another class is a wrong answer.
$name_by_code = new ReflectionMethod( HS_Fun_Decks_Data::class, 'name_by_code' );
$asked_codes  = array();
add_filter(
	'hs_morph_deck_names',
	static function ( $names, $codes ) use ( &$asked_codes ) {
		$asked_codes = $codes;
		return array(
			'A' => array(
				'name'  => 'Imbue Mage',
				'label' => 'Маг на силе героя',
				'class' => 'mage',
			),
			'B' => array(
				'name'  => 'Pure Paladin',
				'label' => 'Чистый Паладин',
				'class' => 'paladin',
			),
		);
	},
	10,
	2
);
$named_rows = array();
foreach ( array( 'A', 'B', 'C' ) as $row_code ) {
	$named_rows[ $row_code ] = array(
		'code'  => $row_code,
		'title' => 'Provider title',
		'class' => 'mage',
	);
}
$named_rows = $name_by_code->invoke( null, $named_rows );
verify( array( 'A', 'B', 'C' ) === $asked_codes && 'Imbue Mage' === $named_rows['A']['title'] && 'Маг на силе героя' === $named_rows['A']['label'], 'A build is named after its code' );
verify( 'Provider title' === $named_rows['B']['title'] && ! isset( $named_rows['B']['label'], $named_rows['C']['label'] ), 'Other builds keep the provider title' );
unset( $GLOBALS['filters']['hs_morph_deck_names'] );

// 5. Rendering checks: Russian titles, archetype links, sideboards, partial card resilience, soft-nav, native lazy, fallback, empty state.
HS_Archetypes_Data::$dict = array(
	6  => array( 'CARD_6', 'Карта шесть', 2, 'common' ),
	7  => array( 'CARD_7', 'Карта семь', 3, 'rare' ),
	88 => array( 'CARD_88', 'Модуль силы', 4, 'legendary' ),
);
HS_Archetypes_Data::$catalog = array(
	'standard' => array(
		'imbue-mage' => array(
			'name'  => 'Маг на силе героя',
			'class' => 'mage',
		),
	),
);
add_filter(
	'hs_archetypes_russian_name',
	static function ( $name, $english ) {
		if ( 'Summoner Mage' === $english ) {
			return 'Маг-призыватель';
		}
		return $name;
	},
	10,
	2
);

$captured_rows = array();
add_filter(
	'hs_decks_embed',
	static function ( $html, $args ) use ( &$captured_rows ) {
		$captured_rows = $args['rows'] ?? array();
		return '<div data-hs-decks-embed class="hs-decks-container-server hs-view-deckview ' . esc_attr( $args['wrap'] ?? '' ) . '">EMBED</div>';
	},
	10,
	2
);

$_SERVER['REQUEST_URI']  = '/fun-decks/';
$_SERVER['QUERY_STRING'] = '';
$_GET                    = array();
HS_Fun_Decks_Page::prepare();
$body = HS_Fun_Decks_Page::body();

verify( str_contains( $body, 'data-hs-swap="fun-decks"' ), 'Wrapped in HS_Soft_Nav region' );
verify( ! empty( $GLOBALS['filters']['rocket_use_native_lazyload_images'] ), 'Native lazyload enabled for WP Rocket' );
verify( str_contains( $body, 'title="Маг — 2 колоды"' ), 'Class link has Russian count title' );
verify( str_contains( $body, 'title="Воин — нет колод"' ) && str_contains( $body, 'is-empty' ), 'Empty class marked' );
verify( str_contains( $body, 'data-hs-fun-search="standard-"' ) && ! str_contains( $body, '<label hidden' ) && ! str_contains( $body, 'name="q"' ), 'Search never reaches the address' );
verify( str_contains( $body, '<select name="sort"' ) && str_contains( $body, 'data-view="deckview"' ), 'One toolbar holds the order and the view' );
verify( str_contains( $body, 'class="hs-fun-summary" hidden' ), 'Nothing to reset, no result line' );
verify( str_contains( $body, 'data-hs-fun-live' ), 'Live region for copy feedback present' );
verify( count( $captured_rows ) === 3, '3 rows passed to hs_decks_embed' );
verify( $captured_rows[0]['title'] === 'Маг на силе героя', 'Catalogue Russian title used: ' . $captured_rows[0]['title'] );
verify( $captured_rows[0]['permalink'] === 'https://hs-manacost.ru/archetypes/imbue-mage/', 'Archetype permalink linked' );
verify( str_contains( $captured_rows[0]['cards_html'], 'Модуль силы' ) && str_contains( $captured_rows[0]['cards_html'], 'hs-fun-sideboard' ), 'Sideboard cards included in cards_html' );
verify( $captured_rows[1]['title'] === 'Маг-призыватель', 'Filter Russian name used: ' . $captured_rows[1]['title'] );
verify( $captured_rows[2]['title'] === 'Милл Паладин · TestStreamer', 'Fallback Russian title + streamer: ' . $captured_rows[2]['title'] );
verify( str_contains( $captured_rows[2]['cards_html'], 'Карта шесть' ), 'Partial dictionary deck still renders known cards' );

// Enqueued script & style checks.
foreach ( $GLOBALS['actions']['wp_enqueue_scripts'] ?? array() as $cb ) {
	$cb();
}
verify( isset( $GLOBALS['styles']['hs-fun-decks'] ) && '1.0.0' !== $GLOBALS['styles']['hs-fun-decks']['ver'], 'page.css uses filemtime version' );
verify( isset( $GLOBALS['scripts']['hs-fun-decks'] ) && in_array( HS_Soft_Nav::HANDLE, $GLOBALS['scripts']['hs-fun-decks']['deps'], true ), 'page.js depends on hs-soft-nav when rows exist' );

// A label found by the deck code fills in for a title without a Russian name.
$stored_opts = $GLOBALS['opts'];
foreach ( $GLOBALS['opts'][ HS_Fun_Decks_Data::OPTION ]['rows'] as &$stored_row ) {
	$stored_row['title'] = 'Summoner Mage' === $stored_row['title'] ? 'Summoner Mage' : 'No Such Archetype';
	$stored_row['label'] = 'Найдено по коду';
}
unset( $stored_row );
HS_Fun_Decks_Page::prepare();
$label_titles = array_column( $captured_rows, 'title' );
verify( str_contains( implode( '|', $label_titles ), 'Найдено по коду' ) && in_array( 'Маг-призыватель', $label_titles, true ), 'Label by code: ' . implode( '|', $label_titles ) );
$GLOBALS['opts'] = $stored_opts;

// Wild Whizbang disambiguation.
$_SERVER['QUERY_STRING'] = 'format=wild';
$_GET                    = array( 'format' => 'wild' );
HS_Fun_Decks_Page::prepare();
verify( count( $captured_rows ) === 2, '2 Wild decks' );
verify( $captured_rows[0]['title'] === 'Чудесный Чудастер — Рыцарь смерти', 'Whizbang DK disambiguated: ' . $captured_rows[0]['title'] );
verify( $captured_rows[1]['title'] === 'Чудесный Чудастер — Маг', 'Whizbang Mage disambiguated: ' . $captured_rows[1]['title'] );

$_SERVER['QUERY_STRING'] = 'format=wild&hero=mage';
$_GET                    = array( 'format' => 'wild', 'hero' => 'mage' );
HS_Fun_Decks_Page::prepare();
verify( count( $captured_rows ) === 1 && $captured_rows[0]['title'] === 'Чудесный Чудастер — Маг', 'Filtering must preserve the class suffix' );

// Empty class filter: actionable recovery links & no hs-soft-nav dependency on cold empty load.
$GLOBALS['actions']['wp_enqueue_scripts'] = array();
$GLOBALS['scripts']                       = array();
$_SERVER['QUERY_STRING']                  = 'hero=deathknight';
$_GET                                     = array( 'hero' => 'deathknight' );
HS_Fun_Decks_Page::prepare();
$empty_body = HS_Fun_Decks_Page::body();
verify( str_contains( $empty_body, 'hs-fun-empty' ), 'Structured empty state' );
verify( str_contains( $empty_body, 'Показать все классы' ), 'Reset class recovery link' );
verify( str_contains( $empty_body, 'format=wild&amp;hero=deathknight' ) || str_contains( $empty_body, 'hero=deathknight&amp;format=wild' ), 'Cross-format recovery link when other format has decks for hero' );
foreach ( $GLOBALS['actions']['wp_enqueue_scripts'] ?? array() as $cb ) {
	$cb();
}
verify( ! in_array( HS_Soft_Nav::HANDLE, $GLOBALS['scripts']['hs-fun-decks']['deps'] ?? array(), true ), 'Cold empty load skips hs-soft-nav so deck assets load on exit' );

// Fallback without wp-manacost-decks_old plugin.
$GLOBALS['filters']['hs_decks_embed'] = array();
$_SERVER['QUERY_STRING']              = '';
$_GET                                 = array();
HS_Fun_Decks_Page::prepare();
$fallback_body = HS_Fun_Decks_Page::body();
verify( str_contains( $fallback_body, 'hs-fun-fallback' ) && str_contains( $fallback_body, 'hs-fun-fallback-copy' ) && str_contains( $fallback_body, 'Карта шесть' ), 'Rich fallback when decks plugin is absent' );

echo "PASS\n";
