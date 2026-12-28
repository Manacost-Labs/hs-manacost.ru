<?php
/**
 * Off-meta deck selections. Only the cron worker contacts the provider.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Store only public fields used by the shared deck renderer. */
final class HS_Fun_Decks_Data {
	public const OPTION = 'hs_fun_decks_snapshot';

	private const SORTS = array( 'score', 'games', 'winrate' );

	/** Reject stale, empty or malformed replacements. */
	public static function sync(): void {
		if ( get_option( 'hs_fun_decks_disabled' ) || ! class_exists( 'Manacost_Koloda_API' ) ) {
			return;
		}
		$response = Manacost_Koloda_API::get( '/datasets/hsguru_fun_decks' );
		if ( is_wp_error( $response ) || ! empty( $response['stale'] ) ) {
			return;
		}
		$data = $response['data'];
		$time = HS_Archetypes_Values::time( $data['fetched_at'] ?? null );
		$raw  = $data['data']['structured']['rows'] ?? null;
		$old  = get_option( self::OPTION, array() );
		if ( 'ok' !== ( $data['state'] ?? '' ) || ! is_array( $raw ) || $time <= ( $old['time'] ?? 0 ) || $time > time() + 300 ) {
			return;
		}
		$rows = array();
		foreach ( array_slice( $raw, 0, 500 ) as $item ) {
			$row = is_array( $item ) ? self::normalize( $item ) : null;
			if ( null === $row ) {
				continue;
			}
			$code = (string) $row['code'];
			if ( ! isset( $rows[ $code ] ) || self::prefer( $row, $rows[ $code ] ) ) {
				$rows[ $code ] = $row;
			}
		}
		$rows = self::name_by_code( $rows );
		if ( $rows && update_option(
			self::OPTION,
			array(
				'time' => $time,
				'rows' => array_values( $rows ),
			),
			false
		) ) {
			HS_Archetypes_Page::purge( array( '/fun-decks/' ) );
		}
	}

	/**
	 * Name builds after the archetype of their code (hs-morph). Others keep the provider's title.
	 *
	 * @param array<string,array<string,mixed>> $rows Builds by code.
	 * @return array<string,array<string,mixed>>
	 */
	private static function name_by_code( array $rows ): array {
		$names = (array) apply_filters( 'hs_morph_deck_names', array(), array_column( $rows, 'code' ) );
		foreach ( $rows as $code => $row ) {
			$known = $names[ $row['code'] ] ?? null;
			if ( is_array( $known ) && in_array( $known['class'], array( '', $row['class'] ), true ) ) {
				$rows[ $code ]['title'] = $known['name'];
				$rows[ $code ]['label'] = $known['label'];
			}
		}
		return $rows;
	}

	/**
	 * Prefer the duplicate with a larger sample, then higher fun score.
	 *
	 * @param array<string,mixed> $candidate Incoming row.
	 * @param array<string,mixed> $existing  Previously kept row.
	 */
	private static function prefer( array $candidate, array $existing ): bool {
		return array( (int) $candidate['games'], (float) $candidate['score'] )
			> array( (int) $existing['games'], (float) $existing['score'] );
	}

	/**
	 * Validate the code against its listed format and optional decoder hero class.
	 *
	 * @param array<string,mixed> $item Dataset row.
	 * @return array<string,mixed>|null
	 */
	private static function normalize( array $item ): ?array {
		$hero   = HS_Archetypes_Values::normalize_class( $item['class'] ?? null );
		$mode   = strtolower( HS_Archetypes_Values::name( $item['format'] ?? null ) );
		$code   = is_string( $item['deck_code'] ?? null ) ? trim( $item['deck_code'] ) : '';
		$deck   = HS_Archetypes_Values::decode( $code );
		$format = array(
			'standard' => 2,
			'wild'     => 1,
		);
		if ( ! $hero || ! isset( $format[ $mode ] ) || ! $deck || $format[ $mode ] !== $deck['format'] ) {
			return null;
		}
		if ( ! self::matches_decoded_hero( $code, $hero ) ) {
			return null;
		}
		$title = HS_Archetypes_Values::name( $item['title'] ?? null );
		return array(
			'title'      => '' === $title ? HS_Archetypes_Values::CLASSES[ $hero ] : $title,
			'class'      => $hero,
			'class_name' => HS_Archetypes_Values::CLASSES[ $hero ],
			'code'       => $code,
			'mode'       => $mode,
			'games'      => HS_Archetypes_Values::count( $item['games'] ?? null ) ?? 0,
			'winrate'    => HS_Archetypes_Values::number( $item['win_rate'] ?? null, 0, 100 ),
			'score'      => HS_Archetypes_Values::number( $item['fun_score'] ?? null, 0, 10000 ) ?? 0,
			'streamer'   => HS_Archetypes_Values::name( $item['streamer'] ?? null ),
		);
	}

	/**
	 * Reject codes whose verified hero class conflicts with the provider label.
	 *
	 * @param string $code Deck code.
	 * @param string $hero Normalized class key.
	 */
	private static function matches_decoded_hero( string $code, string $hero ): bool {
		$decoded = apply_filters( 'hs_archetypes_decode_deck', null, $code );
		if ( null === $decoded ) {
			return true;
		}
		if ( ! is_array( $decoded ) || empty( $decoded['complete'] ) || ! is_array( $decoded['heroes'] ?? null ) || 1 !== count( $decoded['heroes'] ) ) {
			return false;
		}
		$actual = HS_Archetypes_Values::normalize_class( $decoded['hero_class'] ?? null );
		return '' === $actual || $actual === $hero;
	}

	/**
	 * Snapshot payload from WordPress options.
	 *
	 * @return array{time: int, rows: list<array<string,mixed>>}
	 */
	private static function snapshot(): array {
		$data = get_option( self::OPTION, array() );
		if ( ! is_array( $data ) ) {
			return array(
				'time' => 0,
				'rows' => array(),
			);
		}
		$rows = array();
		foreach ( is_array( $data['rows'] ?? null ) ? $data['rows'] : array() as $row ) {
			if ( is_array( $row ) && is_string( $row['code'] ?? null ) && is_string( $row['mode'] ?? null ) && is_string( $row['class'] ?? null ) ) {
				$rows[] = $row;
			}
		}
		return array(
			'time' => (int) ( $data['time'] ?? 0 ),
			'rows' => $rows,
		);
	}

	/** Snapshot update timestamp (Unix seconds), or 0 when empty. */
	public static function updated_at(): int {
		return self::snapshot()['time'];
	}

	/** Total number of stored decks across all formats. */
	public static function total_count(): int {
		return count( self::snapshot()['rows'] );
	}

	/**
	 * Deck counts by class for a format, with '' holding the format total.
	 *
	 * @param string $mode Standard or Wild.
	 * @return array<string, int>
	 */
	public static function class_counts( string $mode ): array {
		$counts = array( '' => 0 );
		foreach ( array_keys( HS_Archetypes_Values::CLASSES ) as $hero ) {
			$counts[ $hero ] = 0;
		}
		foreach ( self::snapshot()['rows'] as $row ) {
			if ( $mode !== $row['mode'] ) {
				continue;
			}
			++$counts[''];
			$hero = (string) $row['class'];
			if ( isset( $counts[ $hero ] ) ) {
				++$counts[ $hero ];
			}
		}
		return $counts;
	}

	/**
	 * Select builds without loading any remote data.
	 *
	 * @param string $mode Standard or Wild.
	 * @param string $hero Optional class.
	 * @param string $sort Ranking metric.
	 * @return list<array<string,mixed>>
	 */
	public static function rows( string $mode, string $hero, string $sort = 'score' ): array {
		$metric = in_array( $sort, self::SORTS, true ) ? $sort : 'score';
		$rows   = array_values(
			array_filter(
				self::snapshot()['rows'],
				static fn( array $row ): bool => $mode === $row['mode'] && ( '' === $hero || $row['class'] === $hero )
			)
		);
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $metric ): int {
				$cmp = self::sort_key( $b, $metric ) <=> self::sort_key( $a, $metric );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = strcmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
				return 0 !== $cmp ? $cmp : strcmp( (string) ( $a['code'] ?? '' ), (string) ( $b['code'] ?? '' ) );
			}
		);
		return $rows;
	}

	/**
	 * Descending sort tuple that always ranks missing winrates below 0%.
	 *
	 * @param array<string,mixed> $row    Stored build.
	 * @param string              $metric Primary ranking metric.
	 * @return array<int, float|int>
	 */
	private static function sort_key( array $row, string $metric ): array {
		$score  = (float) ( $row['score'] ?? 0 );
		$games  = (int) ( $row['games'] ?? 0 );
		$has_wr = isset( $row['winrate'] ) && is_numeric( $row['winrate'] ) ? 1 : 0;
		$wr     = $has_wr ? (float) $row['winrate'] : -1.0;

		if ( 'games' === $metric ) {
			return array( $games, $has_wr, $wr, $score );
		}
		if ( 'winrate' === $metric ) {
			return array( $has_wr, $wr, $games, $score );
		}
		return array( $score, $games, $has_wr, $wr );
	}
}
