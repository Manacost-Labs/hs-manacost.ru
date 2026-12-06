<?php
/**
 * Battlegrounds timewarp in HS Smart Tooltip: the chronum price before a timewarp card's name in
 * articles ([hs_bg id="BG37_Giant_526"]) and the list of timewarp cards for the editor's
 * «Хрономальная карта» button.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prices live in a small option next to the 0.5 MB snapshot, written with it, so an article does not
 * load the statistics to draw one icon.
 */
final class HS_BG_Timewarp_Tooltip {

	public const OPTION = 'hs_bg_timewarp_costs';

	/**
	 * Request-local cache of costs().
	 *
	 * @var array<string, int>|null
	 */
	private static $costs = null;

	/** Hook the chronum price into HS Smart Tooltip. */
	public static function register(): void {
		add_filter( 'hs_smart_tooltip_bg_marker', array( self::class, 'marker' ), 10, 4 );
	}

	/**
	 * Card id => chronum price of every timewarp card with an in-game chronum icon.
	 *
	 * @return array<string, int>
	 */
	public static function costs(): array {
		if ( null !== self::$costs ) {
			return self::$costs;
		}
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) ) {
			// First request after the release: derive the prices once from the stored snapshot.
			$stored = self::store( HS_BG_Timewarp_Data::snapshot() );
		}
		$costs = array();
		foreach ( $stored as $id => $cost ) {
			// PHP turns numeric keys (dbf ids such as "135876") into integers.
			if ( is_int( $cost ) && in_array( $cost, HS_BG_Timewarp_Tools::CHRONUM_ICONS, true ) ) {
				$costs[ (string) $id ] = $cost;
			}
		}
		self::$costs = $costs;
		return $costs;
	}

	/**
	 * Write the prices of a snapshot (HS_BG_Timewarp_Data::save() calls it).
	 *
	 * @param array<string, mixed> $snapshot Snapshot in the shape of HS_BG_Timewarp_Data::snapshot().
	 * @return array<string, int>
	 */
	public static function store( array $snapshot ): array {
		$costs = array();
		foreach ( is_array( $snapshot['cards'] ?? null ) ? $snapshot['cards'] : array() as $card ) {
			if ( is_array( $card ) && is_string( $card['id'] ?? null ) && is_int( $card['cost'] ?? null ) ) {
				$costs[ $card['id'] ] = $card['cost'];
			}
		}
		ksort( $costs );
		update_option( self::OPTION, $costs, false );
		self::$costs = null;
		return $costs;
	}

	/**
	 * Price of a card; golden copies (…_G) cost the same.
	 *
	 * @param string $card_id Card id.
	 */
	public static function cost( string $card_id ): ?int {
		$costs = self::costs();
		$base  = (string) preg_replace( '/_G$/', '', $card_id );
		return $costs[ $card_id ] ?? $costs[ $base ] ?? null;
	}

	/**
	 * The chronum price as the marker of a timewarp card, unless the article asked for another kind.
	 *
	 * @param array<string, string>|null $marker  Marker so far.
	 * @param mixed                      $card_id Card id (a filter argument, checked here).
	 * @param mixed                      $entry   Dictionary entry.
	 * @param mixed                      $kind    Kind from the shortcode, '' when derived.
	 * @return array<string, string>|null
	 */
	public static function marker( $marker, $card_id, $entry, $kind ) {
		if ( ( '' !== $kind && 'timewarp' !== $kind ) || ! is_string( $card_id ) ) {
			return $marker;
		}
		$cost = self::cost( $card_id );
		if ( null === $cost ) {
			return $marker;
		}
		return array(
			'src'  => HS_BG_Timewarp_Page::asset( 'chronum-' . $cost . '.webp' ),
			'alt'  => HS_BG_Timewarp_Render::chronum( $cost ),
			'kind' => 'chronum',
		);
	}
}
