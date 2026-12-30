<?php
/**
 * Integration fixture: the meta slice endpoint for page requests and the importer. No request leaves the stand.
 *
 * Standard and Wild answer from the copies of the meta table with the time of the archetype import, so that import
 * keeps the four ranks and periods it holds. Other filters get a narrower table, the Brawl gets Wild decks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$parts = wp_parse_url( $url );
		if ( 'api.kolodahearthstone.com' !== ( $parts['host'] ?? '' ) || '/v1/hsguru/meta/slice' !== ( $parts['path'] ?? '' ) ) {
			return $pre;
		}
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$brawl = 'brawl' === $query['format'];
		$table = json_decode( (string) file_get_contents( ABSPATH . '.integration/archetypes/meta-' . ( $brawl ? 'wild' : $query['format'] ) . '.json' ), true );
		$items = $table['data']['items'];
		if ( $brawl ) {
			usort( $items, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
			$items                 = array_slice( $items, 0, 14 );
			$items[0]['archetype'] = 'XL Deckless Warlock'; // Nowhere in the catalogues.
			$items[1]['archetype'] = 'STD Chef Druid'; // Has a Standard page only.
		}
		$narrow = 'any' !== $query['opponent_class'] || 'any' !== $query['region'] || 'any_player' !== $query['coin'] || 'fresh' === $query['mode'];
		if ( $narrow ) {
			$items             = array_slice( $items, 0, 12 );
			$items[0]['games'] = 25; // Below the archetype import, which starts from a hundred.
		}
		$filled     = static fn( array $values, array $empty = array() ): array => array_map(
			static fn( string $value ): array => array(
				'value'     => $value,
				'available' => ! in_array( $value, $empty, true ),
			),
			$values
		);
		$classes    = array( 'any', 'DEATHKNIGHT', 'DEMONHUNTER', 'DRUID', 'HUNTER', 'MAGE', 'PALADIN', 'PRIEST', 'ROGUE', 'SHAMAN', 'WARLOCK', 'WARRIOR' );
		$available  = 'CN' !== $query['region'] && 'past_3_hours' !== $query['period'];
		$dimensions = array(
			'rank'           => $filled( array( 'all', 'bronze_plat', 'diamond_4to1', 'diamond_to_legend', 'legend', 'top_5k', 'top_legend', 'top_500', 'top_100' ), $brawl ? array( 'top_100' ) : array() ),
			'period'         => $filled( array( 'past_3_hours', 'past_6_hours', 'past_day', 'past_3_days', 'past_week', 'past_2_weeks', 'past_30_days', 'black_empire_ban', 'brawl', 'patch_37.2.2', 'patch_37.2' ), array( 'past_3_hours' ) ),
			'coin'           => $filled( array( 'any_player', 'going_first', 'on_coin' ), 'any' === $query['opponent_class'] ? array() : array( 'going_first', 'on_coin' ) ),
			'opponent_class' => $filled( $classes, 'any_player' === $query['coin'] ? array() : array_slice( $classes, 1 ) ),
			'region'         => $filled( array( 'any', 'EU', 'AM', 'AP', 'CN' ), array( 'CN' ) ),
			'mode'           => $filled( array( 'aggregated', 'fresh' ) ),
		);
		$body       = array(
			'data' => array(
				'available'  => $available,
				'source_url' => null,
				'items'      => $available ? $items : array(),
				'dimensions' => $dimensions,
			) + $query,
			'meta' => array( 'fetched_at' => $table['meta']['fetched_at'] ),
		);
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	20,
	3
);
