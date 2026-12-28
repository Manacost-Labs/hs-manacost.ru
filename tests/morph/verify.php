<?php
/**
 * Behaviour of the Morph client, archetype names and catalogue filters without WordPress and without a network.
 *
 * @package HSManacost
 */

declare( strict_types=1 );

define( 'ABSPATH', '/' );

$GLOBALS['options']    = array();
$GLOBALS['transients'] = array();
$GLOBALS['hooks']      = array();
$GLOBALS['requests']   = array();
$GLOBALS['results']    = array();
$GLOBALS['cron']       = true;
$GLOBALS['admin']      = false;
$GLOBALS['user']       = false;
$GLOBALS['reply']      = null;
$GLOBALS['writes']     = 0;

final class WP_Error {
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
function get_option( $key, $fallback = false ) {
	return $GLOBALS['options'][ $key ] ?? $fallback;
}
function get_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false;
}
function update_option( $key, $value, $autoload = null ) {
	check( false === $autoload, 'the times of the service are not loaded with every page' );
	$GLOBALS['options'][ $key ] = $value;
	++$GLOBALS['writes'];
	return true;
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = $value;
	return $ttl > 0;
}
function add_filter( $hook, $callback, $priority = 10, $arguments = 1 ) {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $arguments );
}
function apply_filters( $hook, $value, ...$arguments ) {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as list( $callback, $count ) ) {
		$value = $callback( ...array_slice( array( $value, ...$arguments ), 0, $count ) );
	}
	return $value;
}
function do_action( $hook, ...$arguments ) {
	$GLOBALS['results'][] = $arguments[0];
}
function wp_doing_cron() {
	return $GLOBALS['cron'];
}
function is_admin() {
	return $GLOBALS['admin'];
}
function is_user_logged_in() {
	return $GLOBALS['user'];
}
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}
function wp_remote_post( $url, $arguments ) {
	$GLOBALS['requests'][] = array( $url, $arguments );
	$codes                 = json_decode( $arguments['body'], true )['codes'];
	check( strlen( $arguments['body'] ) <= 65536 && count( $codes ) <= 100, 'a request stays within the limits of the service' );
	return ( $GLOBALS['reply'] )( $codes );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . "\n" );
		exit( 1 );
	}
}

/** Catalogue of the archetypes module, as far as the names need it. */
final class HS_Archetypes_Values {
	public static function slug( string $name ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name ) ), '-' );
	}
	public static function class_of( string $name ): string {
		return 1 === preg_match( '/(DK|DH|Druid|Hunter|Mage|Paladin|Priest|Rogue|Shaman|lock|Warrior|Knight)$/', $name ) ? 'known' : '';
	}
}
final class HS_Archetypes_Data {
	public const FORMATS = array(
		'standard' => 2,
		'wild'     => 1,
	);
	public static function items( string $format ): array {
		$names = 'standard' === $format
			? array(
				'Blood Death Knight' => 'Рыцарь смерти Крови',
				'Burn Rogue'         => 'Берн Разбойник',
				'Two-Bit Rogue'      => 'Two-Bit Rogue',
			)
			: array(
				'STD Blood DK'  => 'Рыцарь смерти Крови из Стандарта',
				'XL Freeze Mage' => 'Ренатал Фриз Маг',
				'Freeze Mage'   => 'Фриз Маг',
			);
		$items = array();
		foreach ( $names as $english => $name ) {
			$items[ HS_Archetypes_Values::slug( $english ) ] = array(
				'en'   => $english,
				'name' => $name,
			);
		}
		return $items;
	}
}
final class HS_Archetypes_Labels {
	public static function by_slug(): array {
		return array( 'zee-shaman' => 'Zee Shaman' );
	}
	public static function heading( string $title ): string {
		return 'Zee Shaman' === $title ? "Шаман с Граб'Зи на существах" : $title;
	}
}
add_filter( 'hs_archetypes_russian_name', static fn( $name, $english ) => array( 'Shudderwock Shaman' => 'Дрыжеглот Шаман', 'Zee Shaman' => 'Зи Шаман', 'Burn Rogue' => 'Агро Разбойник' )[ $english ] ?? $name, 10, 2 );

foreach ( array( 'client', 'names', 'catalogue' ) as $file ) {
	require __DIR__ . '/../../wordpress/mu-plugins/hs-morph/' . $file . '.php';
}
HS_Morph_Catalogue::register();

$json = static fn( $value, int $code = 200 ): array => array(
	'code' => $code,
	'body' => is_string( $value ) ? $value : json_encode( $value ),
);
$row  = static fn( string $name, string $source = 'rule', string $confidence = 'high', string $format = 'standard' ): array => array(
	'archetype'    => '' === $name ? null : $name,
	'archetype_ru' => '' === $name ? null : 'Имя Morph',
	'hero_class'   => 'DEATHKNIGHT',
	'format'       => $format,
	'source'       => $source,
	'confidence'   => $confidence,
	'needs_review' => false,
	'evidence'     => array( 'x' ),
);
$all  = static fn( array $result ): callable => static fn( array $codes ): array => $json( array( 'version' => 'v', 'results' => array_fill( 0, count( $codes ), $result ) ) );
$a    = 'AAECAfHhBAqH9gSWggfDgweCmAfSrgeosQeb1Ael';
$b    = 'AAECAfHhBAjDgweCmAfSrgeZsQeE6Qel';
$up   = static function (): void {
	unset( $GLOBALS['transients'][ HS_Morph_Client::DOWN ] );
	$GLOBALS['requests'] = array();
	$GLOBALS['results']  = array();
};

// Codes: the game's export, spaces and rubbish.
check( $a === HS_Morph_Client::code( "### Колода\n# 2x (1) Карта\n" . $a . "\n# Чтобы использовать" ), 'the code is found in the export of the game' );
check( $a === HS_Morph_Client::code( ' ' . $a . "\n" ), 'spaces around a code are dropped' );
check( '' === HS_Morph_Client::code( 'нет кода' ) && '' === HS_Morph_Client::code( null ) && '' === HS_Morph_Client::code( 'AA' . str_repeat( 'A', 2000 ) ), 'rubbish is not a code' );

// A good answer.
$GLOBALS['reply'] = $all( $row( 'Blood DK' ) );
$result           = HS_Morph_Client::detect( array( $a, $a, $b, 'rubbish' ) );
check( $result['complete'] && array( $a, $b ) === array_keys( $result['answers'] ), 'each code is asked once, rubbish is not sent' );
check( 1 === count( $GLOBALS['requests'] ) && 'http://127.0.0.1:18096/detect' === $GLOBALS['requests'][0][0], 'the request goes to this machine' );
check( 0 === $GLOBALS['requests'][0][1]['redirection'] && $GLOBALS['requests'][0][1]['timeout'] <= 10, 'no redirects and a short timeout' );
check(
	array(
		'archetype'  => 'Blood DK',
		'label'      => 'Имя Morph',
		'class'      => 'deathknight',
		'format'     => 'standard',
		'source'     => 'rule',
		'confidence' => 'high',
	) === $result['answers'][ $a ],
	'only the checked fields are kept'
);
check( HS_Morph_Client::usable( $result['answers'][ $a ] ), 'a rule with high confidence is usable' );

// Answers that must not name a deck.
foreach ( array(
	'low confidence'       => $row( 'Blood DK', 'rule', 'low' ),
	'unknown archetype'    => $row( '', 'unknown', 'none' ),
	'rotated cards'        => $row( '', 'outdated', 'none' ),
	'a code Morph rejects' => array( 'error' => 'deck code is truncated' ),
) as $case => $reply ) {
	$up();
	$GLOBALS['reply'] = $all( $reply );
	$result           = HS_Morph_Client::detect( array( $a ) );
	check( $result['complete'] && ! HS_Morph_Client::usable( $result['answers'][ $a ] ) && ! isset( $GLOBALS['transients'][ HS_Morph_Client::DOWN ] ), $case . ' is an answer but not a name' );
}
check( HS_Morph_Client::usable( HS_Morph_Client::detect( array( $a ) )['answers'][ $a ] ) === false && ! HS_Morph_Client::usable( null ), 'no answer is not a name' );
$GLOBALS['reply'] = $all( $row( 'Blood DK', 'similar', 'medium' ) );
check( HS_Morph_Client::usable( HS_Morph_Client::detect( array( $a ) )['answers'][ $a ] ), 'a similar deck with medium confidence is usable' );

// Failures: nothing is returned, and the next deck does not wait for another timeout.
foreach ( array(
	'down or timeout'      => static fn() => new WP_Error(),
	'HTTP 500'             => static fn() => $json( 'x', 500 ),
	'a redirect'           => static fn() => $json( '', 302 ),
	'not JSON'             => static fn() => $json( '<html>' ),
	'missing results'      => static fn() => $json( array( 'version' => 'v' ) ),
	'a wrong number'       => static fn() => $json( array( 'results' => array() ) ),
	'an unknown source'    => $all( $row( 'Blood DK', 'magic' ) ),
	'an unknown format'    => $all( $row( 'Blood DK', 'rule', 'high', 'arena' ) ),
	'markup in the name'   => $all( $row( '<b>Blood DK</b>' ) ),
	'a name of wrong type' => $all( array( 'archetype' => array( 'x' ) ) + $row( 'Blood DK' ) ),
	'a huge body'          => static fn() => $json( str_repeat( ' ', 1048577 ) ),
) as $case => $reply ) {
	$up();
	$GLOBALS['reply'] = $reply;
	$result           = HS_Morph_Client::detect( array( $a ) );
	check( ! $result['complete'] && array() === $result['answers'], $case . ' gives no answers' );
	check( 1 === count( $GLOBALS['results'] ) && 'ok' !== $GLOBALS['results'][0], $case . ' is reported without the code' );
	HS_Morph_Client::detect( array( $b ) );
	check( 1 === count( $GLOBALS['requests'] ), $case . ' stops requests for a while' );
}

// The last answer and the last failure stay known, with few writes.
$GLOBALS['options'] = array();
$up();
check( array( 'ok' => 0, 'error' => 0, 'reason' => '' ) === HS_Morph_Client::health(), 'nothing was asked yet' );
$GLOBALS['reply']  = $all( $row( 'Blood DK' ) );
$GLOBALS['writes'] = 0;
foreach ( array( $a, $b, $a ) as $code ) {
	HS_Morph_Client::detect( array( $code ) );
}
check( 1 === $GLOBALS['writes'] && HS_Morph_Client::health()['ok'] >= time() - 5, 'a working service is noted once in a while' );
$GLOBALS['reply'] = static fn() => new WP_Error();
HS_Morph_Client::detect( array( $a ) );
$GLOBALS['transients'] = array();
$health                = HS_Morph_Client::health();
check( $health['error'] >= time() - 5 && 'unavailable' === $health['reason'] && $health['ok'] > 0, 'a failure is remembered after the pause' );
check( 'unavailable' === HS_Morph_Client::ping() && isset( $GLOBALS['transients'][ HS_Morph_Client::DOWN ] ), 'a check now sees a dead service' );
$GLOBALS['reply'] = $all( $row( 'Blood DK' ) );
check( 'ok' === HS_Morph_Client::ping(), 'and one that is back, although the pause is not over' );
$GLOBALS['options'][ HS_Morph_Client::LAST_OK ] = time() - 200;
$GLOBALS['writes']                              = 0;
HS_Morph_Client::ping();
check( 1 === $GLOBALS['writes'], 'the first answer after a failure is noted at once' );
$GLOBALS['options'][ HS_Morph_Client::DISABLED ] = 1;
$up();
check( 'disabled' === HS_Morph_Client::ping() && array() === $GLOBALS['requests'], 'the off switch stops the check too' );
$GLOBALS['options'] = array();

// Batches: 100 codes and 64 KiB.
$up();
$GLOBALS['reply'] = $all( $row( 'Blood DK' ) );
$many             = array_map( static fn( int $n ): string => 'AAEC' . strtr( base64_encode( str_pad( (string) $n, 60, 'x' ) ), array( '=' => 'A' ) ), range( 1, 250 ) );
check( 250 === count( HS_Morph_Client::detect( $many )['answers'] ) && 3 === count( $GLOBALS['requests'] ), '250 codes take three requests' );
$up();
$long = array_map( static fn( int $n ): string => 'AA' . str_pad( (string) $n, 990, '/' ), range( 1, 60 ) );
check( 60 === count( HS_Morph_Client::detect( $long )['answers'] ) && 2 === count( $GLOBALS['requests'] ), 'long codes are split by size' );

// Who may ask. A page being rendered may not, whoever reads it.
$ask = static function () use ( $up, $a ): int {
	$up();
	HS_Morph_Client::detect( array( $a ) );
	return count( $GLOBALS['requests'] );
};
$GLOBALS['cron'] = false;
foreach ( array( 'GET', 'HEAD', 'POST' ) as $method ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$GLOBALS['user']           = true;
	check( 0 === $ask(), 'a public ' . $method . ' never calls the service' );
}
$GLOBALS['admin'] = true;
check( 1 === $ask(), 'saving a deck in wp-admin calls it' );
$_SERVER['REQUEST_METHOD'] = 'GET';
check( 0 === $ask(), 'opening a wp-admin screen does not' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['user']           = false;
check( 0 === $ask(), 'an anonymous admin-ajax request does not' );
$GLOBALS['admin'] = false;
$GLOBALS['cron']  = true;
check( 1 === $ask(), 'cron calls it' );
$GLOBALS['options'][ HS_Morph_Client::DISABLED ] = 1;
check( 0 === $ask(), 'the off switch stops requests' );
check( '' === apply_filters( 'hs_morph_catalogue_slug', '', 'Blood DK', 'standard', array( 'blood-dk' ) ), 'the off switch hides known archetypes' );
$GLOBALS['options'] = array();

// Spellings.
foreach ( array(
	array( 'Blood DK', 'Blood Death Knight' ),
	array( 'XL HL Blood DK', 'XL Highlander Blood Death Knight' ),
	array( "'n' Roll Warrior", "Rock 'n' Roll Warrior" ),
	array( 'XL Shudder Shaman', 'XL Shudderwock Shaman' ),
	array( 'Harold Shaman', 'herald shaman' ),
	array( "Void C'Thun DH", 'void c thun demon hunter' ),
	array( 'BBU Blood DK', 'Blood DK' ),
	array( 'BBB Harold DK', 'Harold Blood DK' ),
) as list( $one, $other ) ) {
	check( HS_Morph_Names::key( $one ) === HS_Morph_Names::key( $other ), $one . ' is ' . $other );
}
check( HS_Morph_Names::key( 'XL Freeze Mage' ) !== HS_Morph_Names::key( 'Freeze Mage' ), '40 cards are another deck' );
check( HS_Morph_Names::key( 'STD Blood DK' ) !== HS_Morph_Names::key( 'Blood DK' ), 'the Standard deck in Wild has its own page' );
check( HS_Morph_Names::key( 'Buff Paladin' ) !== HS_Morph_Names::key( 'Paladin' ), 'a word of rune letters is not runes' );
foreach ( array( array( 'STD Blood DK', 'Blood Death Knight' ), array( 'XL HL Zoolock', 'Shredslock' ), array( 'Highlander Shaman', 'Shudder Shaman' ), array( 'J-Lock', 'JLock' ) ) as list( $one, $other ) ) {
	check( HS_Morph_Names::same( $one, $other ), $one . ' can be ' . $other );
}
check( ! HS_Morph_Names::same( "C'Thun Warrior", "Lo'Gosh Warrior" ) && ! HS_Morph_Names::same( 'Blood DK', 'Unholy DK' ), 'other plans are other archetypes' );

// The Russian name is the site's; Morph's own one is the last resort.
check( 'Берн Разбойник' === HS_Morph_Names::label( 'standard', 'Burn Rogue', 'Агро Разбойник' ), 'the catalogue names first' );
check( "Шаман с Граб'Зи на существах" === HS_Morph_Names::label( 'standard', 'Zee Shaman', 'x' ), 'then the corrected labels' );
check( 'Дрыжеглот Шаман' === HS_Morph_Names::label( 'standard', 'Shudder Shaman', 'x' ), 'then the dictionary under any spelling' );
check( 'Разбойник' === HS_Morph_Names::label( 'standard', 'Two-Bit Rogue', 'Разбойник' ), 'then Morph' );
check( '' === HS_Morph_Names::label( 'standard', 'Two-Bit Rogue', 'Two-Bit' ), 'an English name is no Russian label' );

// The page of a deck's archetype.
$slug = static fn( string $name, string $format = 'wild' ): string => (string) apply_filters( 'hs_morph_catalogue_slug', '', $name, $format, array_keys( HS_Archetypes_Data::items( $format ) ) );
check( 'std-blood-dk' === $slug( 'STD Blood DK' ) && 'xl-freeze-mage' === $slug( 'XL Freeze Mage' ), 'the exact page is preferred' );
check( 'freeze-mage' === $slug( 'XL HL Freeze Mage' ), 'without it the page of the same plan' );
check( '' === $slug( 'Exodia Mage' ) && '' === $slug( '' ), 'and no page for an unknown one' );
check( 'blood-death-knight' === $slug( 'Blood DK', 'standard' ), 'the spelling of the catalogue is found' );

// Names for imports.
$up();
$GLOBALS['reply'] = static fn( array $codes ): array => $json( array( 'results' => array_map( static fn( string $code ): array => $code === $a ? $row( 'Blood DK' ) : $row( 'Blood DK', 'rule', 'low' ), $codes ) ) );
check(
	array(
		$a => array(
			'name'  => 'Blood Death Knight',
			'label' => 'Рыцарь смерти Крови',
			'class' => 'deathknight',
		),
		$b => null,
	) === apply_filters( 'hs_morph_deck_names', array(), array( $a, $b ) ),
	'only sure answers rename a deck'
);
$up();
$GLOBALS['reply'] = static fn() => new WP_Error();
check( array() === apply_filters( 'hs_morph_deck_names', array(), array( $a, $b ) ), 'no answer is not an answer without a name' );

// Builds filed under a wrong archetype.
$codes            = array_slice( $many, 0, 8 );
$answers          = array(
	$codes[0] => $row( 'Blood DK' ),
	$codes[1] => $row( 'Unholy DK' ),
	$codes[2] => $row( 'Unholy DK', 'similar', 'medium' ),
	$codes[3] => $row( 'Unholy DK' ),
	$codes[4] => $row( 'Unholy DK' ),
	$codes[5] => $row( 'Unholy DK' ),
	$codes[6] => $row( 'Unholy DK', 'rule', 'high', 'wild' ),
	$codes[7] => $row( '', 'outdated', 'none' ),
);
$GLOBALS['reply'] = static fn( array $asked ): array => $json( array( 'results' => array_map( static fn( string $code ): array => $answers[ $code ], $asked ) ) );
$decks            = static fn( int ...$numbers ): array => array_map( static fn( int $n ): array => array( 'code' => $codes[ $n ] ), $numbers );
$items            = array(
	'blood-death-knight' => array(
		'en'    => 'Blood Death Knight',
		'decks' => $decks( 0, 1, 2, 6, 7 ),
	),
	'rainbow-dk'         => array(
		'en'    => 'Rainbow DK',
		'decks' => $decks( 3, 4 ),
	),
	'splendiferous-whizbang' => array(
		'en'    => 'Splendiferous Whizbang',
		'decks' => $decks( 0, 5 ),
	),
	'hybrid-warrior'     => array(
		'en'    => 'Hybrid Warrior',
		'decks' => array(),
	),
);
$up();
check(
	array( 'blood-death-knight' => array( $codes[1] => true ) ) === apply_filters( 'hs_archetypes_rejected_builds', array(), $items, 'standard' ),
	'only a build that is certainly another archetype is dropped, and never all of them'
);
$up();
$GLOBALS['reply'] = static fn() => new WP_Error();
check( array() === apply_filters( 'hs_archetypes_rejected_builds', array(), $items, 'standard' ), 'without the service all builds stay' );

echo "PASS\n";
