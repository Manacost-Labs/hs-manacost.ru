<?php
/**
 * Battlegrounds strategy guides.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Normalize only public composition IDs, roles and cards. Ignore upstream prose. */
final class Sources {
	/**
	 * Fresh, internally consistent data only.
	 *
	 * @return array<string,mixed>
	 */
	public static function read(): array {
		$hs   = \HS_BG_Strategies_Sync::hs_ratings();
		$fs   = \HS_BG_Strategies_Sync::fetch( '/datasets/firestone_bg_composition_strategies' );
		$list = $fs['data']['structured'] ?? array();
		if ( ! ( $hs['at'] ?? 0 ) || ! is_array( $hs['items'] ) ||
			! \HS_BG_Strategies_Sync::stamp( $fs['fetched_at'] ?? null ) ||
			'firestone_bg_snapshot' !== ( $list['type'] ?? null ) ||
			'composition_strategies' !== ( $list['feed'] ?? null ) || ! is_array( $list['payload'] ?? null ) ) {
			return array();
		}
		$feeds = self::parse( $hs['items'], $list['payload'] );
		return $feeds['hs'] && $feeds['fs'] ? $feeds : array();
	}

	/**
	 * Extract both feeds independently.
	 *
	 * @param array<mixed> $hs HSReplay.
	 * @param array<mixed> $fs Firestone.
	 * @return array<string,mixed>
	 */
	public static function parse( array $hs, array $fs ): array {
		$feeds = array(
			'hs' => array(),
			'fs' => array(),
		);
		foreach ( array(
			'hs' => $hs,
			'fs' => $fs,
		) as $source => $items ) {
			foreach ( array_slice( $items, 0, 100 ) as $item ) {
				$entry = is_array( $item ) ? self::entry( $item, 'hs' === $source ) : array();
				if ( $entry ) {
					$feeds[ $source ][ $entry['id'] ] = $entry;
				}
			}
		}
		return $feeds;
	}

	/**
	 * Use provider identities, never translated names, for updates.
	 *
	 * @param array<mixed> $item Composition.
	 * @param bool         $hs HSReplay format.
	 * @return array<string,mixed>
	 */
	private static function entry( array $item, bool $hs ): array {
		$id = $item[ $hs ? 'comp_id' : 'compId' ] ?? null;
		if ( $hs ? ! is_int( $id ) || $id < 1 : ! is_string( $id ) || ! preg_match( "/^[a-z][a-z0-9_'-]{1,79}$/D", $id ) ) {
			return array();
		}
		$rating = \HS_BG_Strategies_Sync::rating(
			$hs ? $item : array(
				'metrics' => array(
					'power_level' => $item['powerLevel'] ?? '',
					'difficulty'  => $item['difficulty'] ?? '',
				),
			),
			$hs
		);
		$ids    = self::ids( $item, $hs, true );
		if ( ! $rating || ! $ids || count( $ids ) > 7 ) {
			return array();
		}
		$extra = array_values( array_diff( self::ids( $item, $hs, false ), $ids ) );
		$tribe = $hs && is_string( $item['name'] ?? null ) ? $item['name'] : '';
		return $rating + compact( 'id', 'ids', 'extra', 'tribe' );
	}

	/**
	 * Read only the requested role and reject malformed IDs.
	 *
	 * @param array<mixed> $item Composition.
	 * @param bool         $hs HSReplay format.
	 * @param bool         $core Include only core cards.
	 * @return list<string>
	 */
	private static function ids( array $item, bool $hs, bool $core ): array {
		$set   = $hs ? ( $core ? 'main_cards' : 'additional_cards' ) : 'cards';
		$cards = $item[ $set ] ?? null;
		if ( ! is_array( $cards ) || count( $cards ) > 80 ) {
			return array();
		}
		$ids = array();
		foreach ( $cards as $card ) {
			if ( ! $hs && ( $core ? 'CORE' : 'ADDON' ) !== ( $card['status'] ?? null ) ) {
				continue;
			}
			$id = $card[ $hs ? 'card_id' : 'cardId' ] ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[a-zA-Z0-9_]{2,64}$/D', $id ) ) {
				return array();
			}
			$ids[ $id ] = $id;
		}
		return array_values( $ids );
	}

	/**
	 * Reuse existing slugs, including cross-provider editorial matches.
	 *
	 * @param array<string,mixed> $rows Published entries.
	 * @param array<string,mixed> $feeds Fresh sources.
	 * @param array<string,mixed> $cards Available minions.
	 * @return array<string,mixed>
	 */
	public static function candidates( array $rows, array $feeds, array $cards ): array {
		$known  = array();
		$tribes = array_column( $rows, 'game', 'tribe' );
		foreach ( \HS_BG_Games_Render::TRIBES as $type => $labels ) {
			$tribes[ $labels[0] ] = strtolower( $type );
		}
		$names = array_flip( $tribes );
		foreach ( $rows as $slug => $row ) {
			foreach ( $row['sources'] as $src => $entry ) {
				$known[ $src ][ $entry['id'] ] = $slug;
			}
		}
		$out = array();
		foreach ( $feeds as $src => $items ) {
			foreach ( $items as $entry ) {
				$slug                            = $known[ $src ][ $entry['id'] ] ?? self::slug( $src, $entry, $out + $rows );
				$game                            = $tribes[ $entry['tribe'] ] ?? explode( '_', (string) $entry['id'] )[0];
				$game                            = isset( $names[ $game ] ) ? $game : 'mixed';
				$out[ $slug ]                  ??= $rows[ $slug ] ?? array(
					'game'  => $game,
					'tribe' => $names[ $game ] ?? 'Зверинец',
					'alias' => $slug,
				);
				$out[ $slug ]['sources'][ $src ] = self::merge( $entry, $out[ $slug ]['sources'][ $src ] ?? array(), $cards );
			}
		}
		return self::active( $out, $feeds, $cards );
	}

	/**
	 * Keep missing provider metadata through brief outages unless its cards have rotated out.
	 *
	 * @param array<string,mixed> $rows Candidates.
	 * @param array<string,mixed> $feeds Current snapshots.
	 * @param array<string,mixed> $cards Available minions.
	 * @return array<string,mixed>
	 */
	private static function active( array $rows, array $feeds, array $cards ): array {
		foreach ( $rows as $slug => $row ) {
			foreach ( $row['sources'] as $src => $entry ) {
				if ( ! isset( $feeds[ $src ][ $entry['id'] ] ) && array_diff( array_merge( $entry['ids'], $entry['extra'] ), array_keys( $cards ) ) ) {
					unset( $rows[ $slug ]['sources'][ $src ] );
				}
			}
		}
		return $rows;
	}

	/**
	 * Merge identical cross-provider cores without changing published URLs.
	 *
	 * @param string              $src Provider.
	 * @param array<string,mixed> $entry Source.
	 * @param array<string,mixed> $rows Known catalog.
	 */
	private static function slug( string $src, array $entry, array $rows ): string {
		foreach ( $rows as $slug => $row ) {
			if ( isset( $row['sources'][ $src ] ) ) {
				continue;
			}
			foreach ( $row['sources'] as $other ) {
				if ( count( $other['ids'] ) === count( $entry['ids'] ) && ! array_diff( $other['ids'], $entry['ids'] ) ) {
					return $slug;
				}
			}
		}
		$slug = $src . '-' . str_replace( array( '_', "'" ), array( '-', '' ), (string) $entry['id'] );
		return isset( $rows[ $slug ] ) ? $slug . '-' . substr( hash( 'sha256', (string) $entry['id'] ), 0, 10 ) : $slug;
	}

	/**
	 * Prefer current support cards and keep curated HSReplay extras when absent.
	 *
	 * @param array<string,mixed> $entry Fresh feed.
	 * @param array<string,mixed> $old Existing source.
	 * @param array<string,mixed> $cards Current pool.
	 * @return array<string,mixed>
	 */
	private static function merge( array $entry, array $old, array $cards ): array {
		$extra = $entry['extra'];
		if ( ! $extra && is_int( $entry['id'] ) && ! array_diff( $entry['ids'], $old['ids'] ?? array() ) ) {
			$extra = $old['extra'] ?? array();
		}
		$active = array_intersect( $extra, array_keys( $cards ) );
		$keep   = array_intersect( $old['extra'] ?? array(), $active );
		$added  = array_diff( $active, $keep );
		sort( $added, SORT_STRING );
		$entry['extra'] = array_slice( array_merge( $keep, $added ), 0, 4 );
		unset( $entry['tribe'] );
		return $entry + $old;
	}
}
