<?php
/**
 * Card library: the chunked catalog rebuild.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * A rebuild writes each provider page straight into new chunk options (one partition per format
 * group and class, or per Battlegrounds kind), so neither a step nor the commit holds the whole
 * catalog. The commit only switches the manifest to the new chunks and removes the old ones; a
 * rebuild that fails its checks removes its own chunks and leaves the library as it was.
 */
final class HS_Card_Library_Build {

	/** Cards per chunk option (about 150 KB of constructed cards). */
	public const CHUNK = 250;

	/**
	 * State of a new rebuild.
	 *
	 * @return array<string, mixed>
	 */
	public static function start(): array {
		$empty = array(
			'chunks' => array(),
			'open'   => array(),
			'index'  => array(),
		);
		return array(
			'started' => time(),
			'id'      => substr( md5( uniqid( '', true ) ), 0, 10 ),
			'source'  => 0,
			'page'    => 1,
			'cards'   => $empty,
			'bg'      => $empty,
			'ids'     => array(),
			'std'     => 0,
		);
	}

	/**
	 * Add parsed constructed cards; the first copy of a card wins.
	 *
	 * @param array<string, mixed>              $job    Rebuild state.
	 * @param list<array<string, array<mixed>>> $parsed Parsed rows: card and texts.
	 * @return array<string, mixed> Updated state; «failed» is set when a write failed.
	 */
	public static function add_cards( array $job, array $parsed ): array {
		$groups = array();
		foreach ( $parsed as $item ) {
			$dbf = (int) $item['card']['dbf'];
			if ( isset( $job['cards']['index'][ $dbf ] ) ) {
				continue;
			}
			$groups[ ( $item['card']['std'] ? 'std:' : 'wild:' ) . $item['card']['class'] ][ $dbf ] = $item;
			$job['ids'][ strtoupper( (string) $item['card']['id'] ) ]                               = $dbf;
			$job['std'] += $item['card']['std'] ? 1 : 0;
		}
		foreach ( $groups as $part => $items ) {
			$job = self::append( $job, 'cards', (string) $part, $items );
			if ( ! empty( $job['failed'] ) ) {
				break;
			}
		}
		return $job;
	}

	/**
	 * Add parsed Battlegrounds cards of one kind; pool sources come first, so their copy wins.
	 *
	 * @param array<string, mixed>       $job  Rebuild state.
	 * @param string                     $kind Kind key.
	 * @param list<array<string, mixed>> $rows Parsed cards.
	 * @return array<string, mixed> Updated state; «failed» is set when a write failed.
	 */
	public static function add_bg( array $job, string $kind, array $rows ): array {
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $job['bg']['index'][ $kind ][ $row['dbf'] ] ) ) {
				$items[ (int) $row['dbf'] ] = $row;
			}
		}
		return array() === $items ? $job : self::append( $job, 'bg', $kind, $items );
	}

	/**
	 * Append rows to the open chunk of a partition, opening new chunks as they fill.
	 *
	 * @param array<string, mixed>             $job   Rebuild state.
	 * @param string                           $set   Collection: cards or bg.
	 * @param string                           $part  Partition.
	 * @param array<int, array<string, mixed>> $items Rows keyed by dbf.
	 * @return array<string, mixed>
	 */
	private static function append( array $job, string $set, string $part, array $items ): array {
		$data = $job[ $set ];
		while ( array() !== $items ) {
			$at = $data['open'][ $part ] ?? null;
			if ( null === $at || $data['chunks'][ $at ][2] >= self::CHUNK ) {
				$at                    = count( $data['chunks'] );
				$data['chunks'][]      = array( 'hs_card_library_' . ( 'cards' === $set ? 'c' : 'b' ) . $job['id'] . '_' . $at, $part, 0 );
				$data['open'][ $part ] = $at;
			}
			$take  = array_slice( $items, 0, self::CHUNK - $data['chunks'][ $at ][2], true );
			$items = array_slice( $items, count( $take ), null, true );
			if ( ! self::write_chunk( $data['chunks'][ $at ][0], $set, $take ) ) {
				$job[ $set ]   = $data;
				$job['failed'] = true;
				return $job;
			}
			foreach ( array_keys( $take ) as $dbf ) {
				if ( 'cards' === $set ) {
					$data['index'][ $dbf ] = $at;
				} else {
					$data['index'][ $part ][ $dbf ] = $at;
				}
			}
			$data['chunks'][ $at ][2] += count( $take );
		}
		$job[ $set ] = $data;
		return $job;
	}

	/**
	 * Merge rows into one chunk; constructed chunks keep their texts and search forms next to them.
	 *
	 * @param string                           $name Chunk option.
	 * @param string                           $set  Collection.
	 * @param array<int, array<string, mixed>> $take Rows keyed by dbf.
	 */
	private static function write_chunk( string $name, string $set, array $take ): bool {
		$rows = self::stored( $name );
		if ( 'bg' === $set ) {
			return HS_Card_Library_Store::put( $name, $take + $rows );
		}
		$texts  = self::stored( $name . '_t' );
		$search = self::stored( $name . '_s' );
		foreach ( $take as $dbf => $item ) {
			$rows[ $dbf ] = $item['card'];
			$text         = array_filter( $item['texts'] );
			if ( array() !== $text ) {
				$texts[ $dbf ] = $text;
			}
			if ( '' !== ( $text['text'] ?? '' ) ) {
				$search[ $dbf ] = HS_Card_Library_Data::fold( (string) $text['text'] );
			}
		}
		return HS_Card_Library_Store::put( $name, $rows ) && HS_Card_Library_Store::put( $name . '_t', $texts ) && HS_Card_Library_Store::put( $name . '_s', $search );
	}

	/**
	 * Stored array option or an empty one.
	 *
	 * @param string $name Option name.
	 * @return array<int|string, mixed>
	 */
	private static function stored( string $name ): array {
		$value = get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Every option a rebuild wrote.
	 *
	 * @param array<string, mixed> $job Rebuild state.
	 * @return list<string>
	 */
	public static function written( array $job ): array {
		$names = array();
		foreach ( $job['cards']['chunks'] ?? array() as $chunk ) {
			array_push( $names, $chunk[0], $chunk[0] . '_t', $chunk[0] . '_s' );
		}
		foreach ( $job['bg']['chunks'] ?? array() as $chunk ) {
			$names[] = $chunk[0];
		}
		return $names;
	}

	/**
	 * Remove the options of a rebuild that is dropped.
	 *
	 * @param array<string, mixed> $job Rebuild state.
	 */
	public static function abandon( array $job ): void {
		HS_Card_Library_Store::drop( self::written( $job ) );
	}

	/**
	 * Option names of a manifest's chunks and indexes.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param bool                 $texts    Whether chunks carry text and search options.
	 * @return list<string>
	 */
	private static function manifest_names( array $manifest, bool $texts ): array {
		$names = array_values( array_filter( array( (string) $manifest['index'], (string) $manifest['ids'] ) ) );
		foreach ( $manifest['chunks'] as $chunk ) {
			$names[] = $chunk[0];
			if ( $texts ) {
				array_push( $names, $chunk[0] . '_t', $chunk[0] . '_s' );
			}
		}
		return $names;
	}

	/**
	 * Publish the constructed cards when the rebuild is complete and no smaller than expected.
	 *
	 * @param array<string, mixed> $job          Finished rebuild.
	 * @param int                  $min_cards    Fewest cards of a complete catalog.
	 * @param int                  $min_standard Fewest Standard cards of a complete catalog.
	 */
	public static function commit_cards( array $job, int $min_cards, int $min_standard ): bool {
		$old   = HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::CARDS_OPTION );
		$count = count( $job['cards']['index'] );
		$fresh = array();
		foreach ( $job['cards']['chunks'] as $chunk ) {
			array_push( $fresh, $chunk[0], $chunk[0] . '_t', $chunk[0] . '_s' );
		}
		if ( $count < max( $min_cards, (int) floor( $old['count'] * 0.9 ) ) || $job['std'] < $min_standard ) {
			HS_Card_Library_Store::drop( $fresh );
			return false;
		}
		$index    = 'hs_card_library_ci' . $job['id'];
		$ids      = 'hs_card_library_cd' . $job['id'];
		$manifest = array(
			'version' => 2,
			'fetched' => time(),
			'count'   => $count,
			'std'     => (int) $job['std'],
			'index'   => $index,
			'ids'     => $ids,
			'chunks'  => $job['cards']['chunks'],
		);
		if ( ! HS_Card_Library_Store::put( $index, $job['cards']['index'] ) || ! HS_Card_Library_Store::put( $ids, $job['ids'] ) || ! HS_Card_Library_Store::put( HS_Card_Library_Snapshot::CARDS_OPTION, $manifest ) ) {
			HS_Card_Library_Store::drop( array_merge( $fresh, array( $index, $ids ) ) );
			return false;
		}
		HS_Card_Library_Store::drop( array_diff( self::manifest_names( $old, true ), array_merge( $fresh, array( $index, $ids ) ) ) );
		return true;
	}

	/**
	 * Publish each Battlegrounds kind that came back whole; an empty or much smaller kind keeps its
	 * previous chunks.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 */
	public static function commit_bg( array $job ): bool {
		$old       = HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::BG_OPTION );
		$old_index = '' === $old['index'] ? array() : get_option( $old['index'], array() );
		$sides     = array(
			'new' => array( $job['bg']['chunks'], $job['bg']['index'] ),
			'old' => array( $old['chunks'], is_array( $old_index ) ? $old_index : array() ),
		);
		$manifest  = array(
			'version' => 2,
			'fetched' => time(),
			'counts'  => array(),
			'index'   => 'hs_card_library_bi' . $job['id'],
			'chunks'  => array(),
		);
		$index     = array();
		$unused    = array();
		$changed   = false;
		foreach ( HS_Card_Library_Data::BG_KINDS as $info ) {
			$kind  = $info[0];
			$fresh = count( $job['bg']['index'][ $kind ] ?? array() );
			$use   = $fresh > 0 && $fresh >= (int) floor( ( $old['counts'][ $kind ] ?? 0 ) * 0.8 ) ? 'new' : 'old';
			$kept  = self::keep_kind( $sides, $use, $kind, $manifest['chunks'] );
			if ( array() !== $kept[1] ) {
				$index[ $kind ] = $kept[1];
			}
			$unused                      = array_merge( $unused, $kept[0] );
			$manifest['counts'][ $kind ] = count( $kept[1] );
			$changed                     = $changed || 'new' === $use;
		}
		$fresh = array_column( $job['bg']['chunks'], 0 );
		if ( ! $changed ) {
			HS_Card_Library_Store::drop( $fresh );
			return false;
		}
		if ( ! HS_Card_Library_Store::put( $manifest['index'], $index ) || ! HS_Card_Library_Store::put( HS_Card_Library_Snapshot::BG_OPTION, $manifest ) ) {
			HS_Card_Library_Store::drop( array_merge( $fresh, array( $manifest['index'] ) ) );
			return false;
		}
		HS_Card_Library_Store::drop( array_values( array_filter( array_merge( $unused, array( $old['index'] ) ), static fn( string $name ): bool => '' !== $name && $name !== $manifest['index'] ) ) );
		return true;
	}

	/**
	 * Move the chunks of one kind from the chosen side into the new manifest and renumber its index.
	 *
	 * @param array<string, array{0: array<int, array<int, mixed>>, 1: array<mixed>}> $sides  New and old chunks and indexes.
	 * @param string                                                                  $keep   Side to keep.
	 * @param string                                                                  $kind   Kind key.
	 * @param array<int, array<int, mixed>>                                           $chunks Manifest chunks, extended in place.
	 * @return array{0: list<string>, 1: array<int, int>} Chunks of the other side, and the kind's index.
	 */
	private static function keep_kind( array $sides, string $keep, string $kind, array &$chunks ): array {
		$unused = array();
		$moved  = array();
		foreach ( $sides as $side => list( $list ) ) {
			foreach ( $list as $at => $chunk ) {
				if ( $chunk[1] !== $kind ) {
					continue;
				}
				if ( $side !== $keep ) {
					$unused[] = (string) $chunk[0];
					continue;
				}
				$moved[ $at ] = count( $chunks );
				$chunks[]     = $chunk;
			}
		}
		$index = array();
		$rows  = is_array( $sides[ $keep ][1][ $kind ] ?? null ) ? $sides[ $keep ][1][ $kind ] : array();
		foreach ( $rows as $dbf => $at ) {
			if ( isset( $moved[ $at ] ) ) {
				$index[ (int) $dbf ] = $moved[ $at ];
			}
		}
		return array( $unused, $index );
	}
}
