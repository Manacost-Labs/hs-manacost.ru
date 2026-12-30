<?php
/**
 * Public leaderboard filters and snapshot validation.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A board is identified by its mode, region and season. */
final class HS_Leaderboards_Data {
	public const MODES   = array(
		'standard'         => 'Стандарт',
		'wild'             => 'Вольный',
		'battlegrounds'    => 'Поля сражений',
		'battlegroundsduo' => 'Дуо',
		'arena'            => 'Арена',
		'undergroundarena' => 'Подпольная арена',
		'twist'            => 'Твист',
	);
	public const REGIONS = array(
		'EU' => 'Европа',
		'US' => 'Америка',
		'AP' => 'Азия',
	);
	public const SIZE    = 50;
	public const OPTION  = 'hs_leaderboards_snapshot';

	/**
	 * Normalize page and Ajax input identically.
	 *
	 * @param array<string,mixed> $input Public URL parameters.
	 * @return array<string,int|string>
	 */
	public static function selection( array $input ): array {
		$input  = array_filter( $input, 'is_string' );
		$mode   = strtolower( trim( $input['mode'] ?? '' ) );
		$region = strtoupper( trim( $input['region'] ?? '' ) );
		$q      = self::name( $input['q'] ?? '', 32 );
		$rank   = '' === $q ? self::number( $input['rank'] ?? '', 50000 ) : 0;
		return array(
			'mode'   => isset( self::MODES[ $mode ] ) ? $mode : 'standard',
			'region' => isset( self::REGIONS[ $region ] ) ? $region : 'EU',
			'season' => self::number( $input['season'] ?? '', 10000 ),
			'page'   => $rank ? (int) ceil( $rank / self::SIZE ) : max( 1, self::number( $input['page'] ?? '', 1000 ) ),
			'rank'   => $rank,
			'q'      => $q,
			'player' => self::name( $input['player'] ?? '', 64 ),
			// Decks of the leaders instead of the table: constructed modes only.
			'view'   => 'decks' === ( $input['view'] ?? '' ) && '' === $q && in_array( $mode, array( '', 'standard', 'wild' ), true ) ? 'decks' : '',
		);
	}

	/**
	 * Without a region, player or place the reader compares all regions, a search included.
	 *
	 * @param array<string,mixed> $input Public URL parameters.
	 */
	public static function overview( array $input ): bool {
		return ! array_intersect_key( array_filter( $input, static fn( $value ): bool => '' !== $value ), array_flip( array( 'region', 'season', 'page', 'rank', 'player' ) ) );
	}

	/**
	 * Positive integer or zero for an absent selection.
	 *
	 * @param string $raw Query value.
	 * @param int    $max Upper bound.
	 */
	private static function number( string $raw, int $max ): int {
		$raw = trim( $raw );
		return ctype_digit( $raw ) && (int) $raw <= $max ? (int) $raw : 0;
	}

	/**
	 * Keep Unicode player names intact within the API limit.
	 *
	 * @param mixed $raw Name.
	 * @param int   $length Maximum characters.
	 */
	public static function name( $raw, int $length = 64 ): string {
		$name = is_string( $raw ) ? trim( $raw ) : '';
		return mb_strlen( $name ) <= $length && strlen( rawurlencode( $name ) ) <= 300 && preg_match( '/^[^<>\p{C}]+$/uD', $name ) ? $name : '';
	}

	/**
	 * Last saved boards.
	 *
	 * @return array<string,mixed> Last successful import.
	 */
	public static function snapshot(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Select the cached first page.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @return array<string,mixed> First page only, without any outgoing requests.
	 */
	public static function local( array $args ): array {
		$board = self::snapshot()[ $args['mode'] ][ $args['region'] ]['table'] ?? array();
		if ( '' !== $args['q'] || 1 !== $args['page'] || ( $args['season'] && ( $board['board']['season_id'] ?? null ) !== $args['season'] ) ) {
			return array();
		}
		return is_array( $board ) ? $board : array();
	}

	/**
	 * Check whether a board/season exists in the published snapshot catalog.
	 *
	 * @param string $mode   Mode slug.
	 * @param string $region Region code.
	 * @param int    $season Season ID.
	 */
	public static function has_season( string $mode, string $region, int $season ): bool {
		$seasons = self::snapshot()[ $mode ][ $region ]['seasons'] ?? array();
		return is_array( $seasons ) && in_array( $season, $seasons, true );
	}

	/**
	 * Reject partial pages and mismatched datasets. The provider may store ties.
	 *
	 * @param array<string,mixed>      $data API data.
	 * @param array<string,int|string> $query Board request.
	 */
	public static function valid( array $data, array $query ): bool {
		if ( ( $data['board']['mode'] ?? null ) !== $query['mode']
			|| ( $data['board']['region'] ?? null ) !== $query['region']
			|| ( $data['board']['season_id'] ?? null ) !== $query['season'] ) {
			return false;
		}
		$total = $data['total'] ?? null;
		$time  = $data['snapshot']['captured_at'] ?? null;
		$rows  = $data['rows'] ?? null;
		if ( ! is_int( $total ) || $total < 0 || ! is_string( $time ) || ! strtotime( $time ) || ! is_array( $rows ) || count( $rows ) !== min( (int) $query['limit'], max( 0, $total - (int) $query['offset'] ) ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			if ( ! self::valid_row( $row ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check a single leaderboard entry.
	 *
	 * @param mixed $row One entry from a table.
	 */
	private static function valid_row( $row ): bool {
		$rank     = $row['rank'] ?? null;
		$previous = $row['previous_rank'] ?? null;
		$rating   = $row['rating'] ?? null;
		return is_int( $rank ) && $rank > 0 && '' !== self::name( $row['name'] ?? null )
			&& ( null === $previous || ( is_int( $previous ) && $previous > 0 ) )
			&& ( null === $rating || is_float( $rating ) || is_int( $rating ) );
	}
}
