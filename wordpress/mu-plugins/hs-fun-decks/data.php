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
			if ( null !== $row ) {
				$rows[ $row['code'] ] = $row;
			}
		}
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
	 * Validate the code against its listed format.
	 *
	 * @param array<string,mixed> $item Dataset row.
	 * @return array<string,mixed>|null
	 */
	private static function normalize( array $item ): ?array {
		$hero   = HS_Archetypes_Values::normalize_class( $item['class'] ?? null );
		$mode   = strtolower( HS_Archetypes_Values::name( $item['format'] ?? null ) );
		$code   = is_string( $item['deck_code'] ?? null ) ? $item['deck_code'] : '';
		$deck   = HS_Archetypes_Values::decode( $code );
		$format = array(
			'standard' => 2,
			'wild'     => 1,
		);
		if ( ! $hero || ! isset( $format[ $mode ] ) || ! $deck || $format[ $mode ] !== $deck['format'] ) {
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
			'score'      => HS_Archetypes_Values::number( $item['fun_score'] ?? null, 0, 100 ) ?? 0,
			'streamer'   => HS_Archetypes_Values::name( $item['streamer'] ?? null ),
		);
	}

	/**
	 * Select builds without loading any remote data.
	 *
	 * @param string $mode  Standard or Wild.
	 * @param string $hero Optional class.
	 * @param string $sort  Ranking metric.
	 * @return list<array<string,mixed>>
	 */
	public static function rows( string $mode, string $hero, string $sort = 'score' ): array {
		$data = get_option( self::OPTION, array() );
		$rows = array_filter(
			$data['rows'] ?? array(),
			static fn( array $row ): bool => $mode === $row['mode'] && ( '' === $hero || $row['class'] === $hero )
		);
		usort( $rows, static fn( array $a, array $b ): int => $b[ $sort ] <=> $a[ $sort ] );
		return $rows;
	}
}
