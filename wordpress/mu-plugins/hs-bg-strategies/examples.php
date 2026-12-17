<?php
/**
 * Battlegrounds strategy guides.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Display a matching recorded game, or clearly label a suggested lineup. */
final class Examples {
	/**
	 * A generated suggestion must not hide a matching editorial or recorded final board.
	 *
	 * @param string                    $slug Strategy key.
	 * @param array<string,mixed>       $row Strategy.
	 * @param array<string,mixed>       $cards Portrait dictionary.
	 * @param list<array<string,mixed>> $boards Editorial gallery.
	 * @return list<array<string,mixed>>
	 */
	public static function recorded( string $slug, array $row, array $cards, array $boards ): array {
		if ( ! $boards ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Public game snapshots shipped with the catalog.
			$archive = json_decode( (string) file_get_contents( __DIR__ . '/recorded-boards.json' ), true );
			$boards  = $archive[ $slug ] ?? array();
		}
		$core    = array_unique( array_merge( ...array_column( $row['sources'], 'ids' ) ) );
		$matches = array();
		foreach ( $boards as $board ) {
			$ids = array_column( $board['members'], 'k' );
			if ( count( $ids ) >= 5 && ! array_diff_key( array_flip( $ids ), $cards )
				&& count( array_intersect( $core, $ids ) ) >= max( 2, ceil( count( $core ) * 0.6 ) ) ) {
				$matches[] = $board;
			}
		}
		return $matches;
	}

	/**
	 * Prefer a real final board when it can be rendered in full.
	 *
	 * @param array<string,mixed> $row Strategy.
	 * @param array<string,mixed> $cards Available minions.
	 * @param array<string,mixed> $previous Previous gallery and core.
	 * @return list<array<string,mixed>>
	 */
	public static function boards( array $row, array $cards, array $previous ): array {
		$core = array_unique( array_merge( ...array_column( $row['sources'], 'ids' ) ) );
		if ( ! empty( $previous['boards'] ) && 'example' !== $previous['boards'][0]['code'] ) {
			$prior = array_unique( array_merge( ...array_column( $previous['sources'], 'ids' ) ) );
			if ( count( $core ) === count( $prior ) && ! array_diff( $core, $prior ) ) {
				return $previous['boards'];
			}
		}
		$all = array_unique( array_merge( $core, ...array_column( $row['sources'], 'extra' ) ) );
		if ( class_exists( \HS_BG_Games_Sync::class ) ) {
			foreach ( \HS_BG_Games_Sync::feed()['games'] as $game ) {
				$ids = array_column( $game['final'], 'id' );
				if ( count( $ids ) >= 5 && ! array_diff( $ids, array_keys( $cards ) ) && count( array_intersect( $core, $ids ) ) >= max( 2, ceil( count( $core ) * 0.6 ) ) ) {
					return array( self::game( $game ) );
				}
			}
		}
		return array(
			array(
				'code'    => 'example',
				'hero'    => 'Пример расстановки',
				'url'     => '',
				'members' => array_map( static fn( $id ) => array( 'k' => $id ), array_slice( $all, 0, 7 ) ),
			),
		);
	}

	/**
	 * Only public hero and board information is included.
	 *
	 * @param array<string,mixed> $game Public game summary.
	 * @return array<string,mixed>
	 */
	private static function game( array $game ): array {
		$code    = substr( $game['id'], 0, 8 );
		$members = array();
		foreach ( $game['final'] as $piece ) {
			$members[] = array(
				'k'     => $piece['id'],
				'stats' => array( (string) $piece['a'], (string) $piece['h'] ),
			);
		}
		return array(
			'code'    => $code,
			'hero'    => \HS_BG_Games_Render::hero_name( $game ),
			'url'     => '',
			'members' => $members,
			'rating'  => number_format( $game['rating'], 0, ',', ' ' ),
			'label'   => 'Ход ' . $game['turns'],
		);
	}
}
