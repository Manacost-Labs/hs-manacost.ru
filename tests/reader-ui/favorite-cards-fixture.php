<?php
/** Runs the favourite cards route of a reader profile over a small library with the real render index. */

define( 'ABSPATH', __DIR__ );
define( 'HS_FIXTURE_PLUGINS', dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/' );

final class WP_REST_Request {
	public function __construct( private array $params ) {}
	public function get_param( string $name ): mixed {
		return $this->params[ $name ] ?? null;
	}
}
final class WP_REST_Response {
	public array $headers = array();
	public function __construct( public array $data ) {}
	public function header( string $name, string $value ): void {
		$this->headers[ $name ] = $value;
	}
}
final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data ) {}
}
final class HS_Card_Library_Page {
	public static function disabled(): bool {
		return 'disabled' === ( $GLOBALS['argv'][2] ?? '' );
	}
}
final class HS_Card_Library_Snapshot {
	/** Library rows: ID, name, English name, Standard, dbf. */
	private const ROWS = array(
		array( 'EX1_298', 'Повелитель огня Рагнарос', 'Ragnaros the Firelord', false, 374 ),
		array( 'CORE_EX1_298', 'Повелитель огня Рагнарос', 'Ragnaros the Firelord', true, 69000 ),
		array( 'EX1_572', 'Изера', 'Ysera', false, 1186 ),
		array( 'LOE_011', 'Рено Джексон', 'Reno Jackson', false, 2883 ),
		array( 'EX1_116', 'Лирой Дженкинс', 'Leeroy Jenkins', false, 559 ),
		array( 'NO_PICTURE', 'Огненная черепаха', 'Fire Turtle', true, 5 ),
		array( 'CS2_029', 'Огненный шар', 'Fireball', false, 315 ),
		array( 'EX1_tk9', 'Ёж', 'Hedgehog', false, 6 ),
	);
	public static function cards(): array {
		return array_map( static fn( array $row ): array => array_combine( array( 'id', 'name', 'en', 'std', 'dbf' ), $row ), self::ROWS );
	}
	public static function card_by_id( string $id ): ?array {
		foreach ( self::cards() as $card ) {
			if ( strtoupper( $card['id'] ) === strtoupper( $id ) ) {
				return $card;
			}
		}
		return null;
	}
}

require HS_FIXTURE_PLUGINS . 'common-card-data/renders.php';
require HS_FIXTURE_PLUGINS . 'hs-card-library/filters.php';
require HS_FIXTURE_PLUGINS . 'hs-manacost-reader/favorite-cards.php';

$answer = hs_reader_favorite_cards( new WP_REST_Request( json_decode( $argv[1], true ) ) );
echo json_encode(
	$answer instanceof WP_Error ? array( 'status' => $answer->data['status'], 'error' => $answer->code ) : array( 'status' => 200, 'headers' => $answer->headers, 'items' => $answer->data['items'] ),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
