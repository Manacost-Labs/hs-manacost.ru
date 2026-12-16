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
			if ( ! self::write_chunk( $data['chunks'][ $at ][0], $set, $take, self::held( $data, $set, $part, (int) $at ) ) ) {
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
	 * Cards a chunk holds according to the saved rebuild state; a freshly opened chunk holds none, so
	 * whatever an interrupted step left under its name is overwritten, never merged.
	 *
	 * @param array<string, mixed> $data Collection state.
	 * @param string               $set  Collection.
	 * @param string               $part Partition.
	 * @param int                  $at   Chunk position.
	 * @return array<int, true>
	 */
	private static function held( array $data, string $set, string $part, int $at ): array {
		if ( 0 === $data['chunks'][ $at ][2] ) {
			return array();
		}
		$index = 'cards' === $set ? $data['index'] : ( $data['index'][ $part ] ?? array() );
		$held  = array();
		foreach ( $index as $dbf => $position ) {
			if ( $position === $at ) {
				$held[ (int) $dbf ] = true;
			}
		}
		return $held;
	}

	/**
	 * Add rows to one chunk; constructed chunks keep their texts and search forms next to them.
	 *
	 * @param string                           $name Chunk option.
	 * @param string                           $set  Collection.
	 * @param array<int, array<string, mixed>> $take Rows keyed by dbf.
	 * @param array<int, true>                 $held Rows the chunk already holds.
	 */
	private static function write_chunk( string $name, string $set, array $take, array $held ): bool {
		$rows = self::stored( $name, $held );
		if ( 'bg' === $set ) {
			return HS_Card_Library_Store::put( $name, $take + $rows );
		}
		$texts  = self::stored( $name . '_t', $held );
		$search = self::stored( $name . '_s', $held );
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
	 * Rows of a stored chunk limited to the ones the rebuild state lists.
	 *
	 * @param string           $name Option name.
	 * @param array<int, true> $held Rows to keep.
	 * @return array<int|string, mixed>
	 */
	private static function stored( string $name, array $held ): array {
		if ( array() === $held ) {
			return array();
		}
		$value = get_option( $name, array() );
		return is_array( $value ) ? array_intersect_key( $value, $held ) : array();
	}

	/**
	 * Trim every chunk to the rows the rebuild state lists. A step that died after writing but before
	 * its state was saved may have added rows to chunks that the replayed step never opens again.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 * @param string               $set Collection.
	 * @return bool False when a chunk lacks rows the state lists or cannot be rewritten.
	 */
	private static function settle( array $job, string $set ): bool {
		$data = $job[ $set ];
		foreach ( $data['chunks'] as $at => $chunk ) {
			$rows = get_option( $chunk[0], array() );
			$rows = is_array( $rows ) ? $rows : array();
			HS_Card_Library_Store::release();
			if ( count( $rows ) === $chunk[2] ) {
				continue;
			}
			$held = self::held( $data, $set, (string) $chunk[1], (int) $at );
			$rows = array_intersect_key( $rows, $held );
			if ( count( $rows ) !== $chunk[2] || ! HS_Card_Library_Store::put( $chunk[0], $rows ) ) {
				return false;
			}
			if ( 'cards' === $set && ! ( HS_Card_Library_Store::put( $chunk[0] . '_t', self::stored( $chunk[0] . '_t', $held ) ) && HS_Card_Library_Store::put( $chunk[0] . '_s', self::stored( $chunk[0] . '_s', $held ) ) ) ) {
				return false;
			}
		}
		return true;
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
		// A rebuild already published by a pass whose state was lost: its options are live, keep them.
		HS_Card_Library_Store::drop( array_values( array_diff( self::written( $job ), self::live() ) ) );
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
	 * Only the import reads all names. Keep a suffix only for ambiguous names, keyed by
	 * kind and dbf because a regular and a timewarped minion can share a number.
	 *
	 * @param array<int, array<int, mixed>> $chunks Published chunks, including retained kinds.
	 * @param bool                          $bg     Battlegrounds also disambiguates against the constructed catalog.
	 * @return array<string, string>|null
	 */
	private static function variants( array $chunks, bool $bg ): ?array {
		$groups = array();
		$types  = array();
		if ( $bg ) {
			$cards = get_option( HS_Card_Library_Snapshot::CARDS_OPTION, array() );
			foreach ( $cards['chunks'] ?? array() as $chunk ) {
				$rows = get_option( $chunk[0], array() );
				if ( ! is_array( $rows ) || count( $rows ) !== $chunk[2] ) {
					HS_Card_Library_Store::release();
					return null;
				}
				foreach ( $rows as $row ) {
					$groups[ $row['name'] ]['constructed'] = '';
				}
				HS_Card_Library_Store::release();
			}
			foreach ( HS_Card_Library_Data::BG_KINDS as $info ) {
				$groups[ $info[3] ]['category'] = '';
			}
		}
		foreach ( $chunks as $chunk ) {
			$rows = get_option( $chunk[0], array() );
			if ( ! is_array( $rows ) || count( $rows ) !== $chunk[2] ) {
				HS_Card_Library_Store::release();
				return null;
			}
			foreach ( $rows as $row ) {
				$kind = $row['kind'] ?? 'card';
				$key  = $kind . ':' . $row['dbf'];
				if ( ! $bg && ! empty( $row['set'] ) ) {
					$types[ $key ] = $row['type'];
				}
				$groups[ $row['name'] ][ $key ] = self::variant_label( $row );
			}
			HS_Card_Library_Store::release();
		}
		return self::distinct_labels( $groups, $types );
	}

	/**
	 * Disambiguate only names shared by several entries.
	 *
	 * @param array<string, array<string, string>> $groups Labels by name and key.
	 * @param array<string, string>                $types  Card types by key.
	 * @return array<string, string>
	 */
	private static function distinct_labels( array $groups, array $types ): array {
		$variants = array();
		foreach ( $groups as $group ) {
			if ( count( $group ) < 2 ) {
				continue;
			}
			unset( $group['constructed'], $group['category'] );
			$counts = array_count_values( $group );
			foreach ( $group as $key => $label ) {
				if ( $counts[ $label ] > 1 && isset( $types[ $key ] ) ) {
					$type          = HS_Card_Library_Data::slug_of( HS_Card_Library_Data::TYPES, $types[ $key ] );
					$group[ $key ] = $label . ', ' . ( HS_Card_Library_Data::TYPES[ $type ][1] ?? 'Карта' );
				}
			}
			$counts = array_count_values( $group );
			foreach ( $group as $key => $label ) {
				$variants[ $key ] = $label . ( $counts[ $label ] > 1 ? ' №' . explode( ':', $key )[1] : '' );
			}
		}
		return $variants;
	}

	/**
	 * Describe the set or Battlegrounds tier.
	 *
	 * @param array<string, mixed> $row Card row.
	 */
	private static function variant_label( array $row ): string {
		if ( ! isset( $row['kind'] ) ) {
			$type = HS_Card_Library_Data::slug_of( HS_Card_Library_Data::TYPES, $row['type'] );
			$set  = HS_Card_Library_Data::set_name( $row['set'] );
			return $set ? $set : ( HS_Card_Library_Data::TYPES[ $type ][1] ?? 'Карта' );
		}
		$slug  = HS_Card_Library_Data::bg_kind_slug( $row['kind'] );
		$label = HS_Card_Library_Data::BG_KINDS[ $slug ][2];
		if ( 'trinket' === $row['kind'] ) {
			return array(
				'lesser'  => 'Малый аксессуар',
				'greater' => 'Большой аксессуар',
			)[ $row['group'] ] ?? $label;
		}
		return $label . ( isset( $row['tier'] ) ? ', ур. ' . $row['tier'] : '' );
	}

	/**
	 * Publish the constructed cards when the rebuild is complete and no smaller than expected.
	 *
	 * @param array<string, mixed> $job          Finished rebuild.
	 * @param int                  $min_cards    Fewest cards of a complete catalog.
	 * @param int                  $min_standard Fewest Standard cards of a complete catalog.
	 * @return array{0: bool, 1: list<string>} Whether it was published, and the retired options, which
	 *                                         readers of the previous manifest may still open.
	 */
	public static function commit_cards( array $job, int $min_cards, int $min_standard ): array {
		$old   = HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::CARDS_OPTION );
		$count = count( $job['cards']['index'] );
		// Already published by a pass whose state was not saved: nothing to switch or retire.
		if ( 'hs_card_library_ci' . $job['id'] === $old['index'] ) {
			return array( false, array() );
		}
		$fresh = array();
		foreach ( $job['cards']['chunks'] as $chunk ) {
			array_push( $fresh, $chunk[0], $chunk[0] . '_t', $chunk[0] . '_s' );
		}
		if ( $count < max( $min_cards, (int) floor( $old['count'] * 0.9 ) ) || $job['std'] < $min_standard || ! self::settle( $job, 'cards' ) ) {
			HS_Card_Library_Store::drop( $fresh );
			return array( false, array() );
		}
		$index                = 'hs_card_library_ci' . $job['id'];
		$ids                  = 'hs_card_library_cd' . $job['id'];
		$manifest             = array(
			'version' => 2,
			'fetched' => time(),
			'count'   => $count,
			'std'     => (int) $job['std'],
			'index'   => $index,
			'ids'     => $ids,
			'chunks'  => $job['cards']['chunks'],
		);
		$manifest['variants'] = self::variants( $manifest['chunks'], false );
		if ( null === $manifest['variants'] || ! HS_Card_Library_Store::put( $index, $job['cards']['index'] ) || ! HS_Card_Library_Store::put( $ids, $job['ids'] ) || ! HS_Card_Library_Store::put( HS_Card_Library_Snapshot::CARDS_OPTION, $manifest ) ) {
			HS_Card_Library_Store::drop( array_merge( $fresh, array( $index, $ids ) ) );
			return array( false, array() );
		}
		return array( true, array_values( array_diff( self::manifest_names( $old, true ), array_merge( $fresh, array( $index, $ids ) ) ) ) );
	}

	/**
	 * Publish each Battlegrounds kind that came back whole; an empty or much smaller kind keeps its
	 * previous chunks.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 * @return array{0: bool, 1: list<string>} Whether anything was published, and the retired options.
	 */
	public static function commit_bg( array $job ): array {
		$old = HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::BG_OPTION );
		if ( 'hs_card_library_bi' . $job['id'] === $old['index'] ) {
			return array( false, array() );
		}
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
		if ( ! $changed || ! self::settle( $job, 'bg' ) ) {
			HS_Card_Library_Store::drop( $fresh );
			return array( false, array() );
		}
		$manifest['variants'] = self::variants( $manifest['chunks'], true );
		if ( null === $manifest['variants'] || ! HS_Card_Library_Store::put( $manifest['index'], $index ) || ! HS_Card_Library_Store::put( HS_Card_Library_Snapshot::BG_OPTION, $manifest ) ) {
			HS_Card_Library_Store::drop( array_merge( $fresh, array( $manifest['index'] ) ) );
			return array( false, array() );
		}
		// New chunks of kinds that kept their old cards were never published: remove them now.
		HS_Card_Library_Store::drop( array_values( array_intersect( $unused, $fresh ) ) );
		return array( true, array_values( array_filter( array_merge( array_diff( $unused, $fresh ), array( $old['index'] ) ), static fn( string $name ): bool => '' !== $name && $name !== $manifest['index'] ) ) );
	}

	/**
	 * Remove generation options (chunks, indexes, statistics parts) that nothing references: leftovers
	 * of a step that died before its state was saved.
	 *
	 * @param string[] $keep Options still referenced (live manifests, retired names, a running rebuild).
	 * @return list<string> Removed options.
	 */
	public static function sweep( array $keep ): array {
		global $wpdb;
		$names   = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'hs_card_library_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- finds unreferenced generations once per published rebuild; no cache can list options.
		$pattern = '/^hs_card_library_(?:[cb][0-9a-f]{10}_[0-9]+(?:_[ts])?|(?:ci|cd|bi)[0-9a-f]{10}|stats_[a-z]+_[a-z]+_[0-9a-f]{10}_[0-9]+)$/D';
		$orphans = array_values( array_diff( (array) preg_grep( $pattern, array_map( 'strval', (array) $names ) ), $keep ) );
		HS_Card_Library_Store::drop( $orphans );
		return $orphans;
	}

	/**
	 * Every option the live manifests reference.
	 *
	 * @return list<string>
	 */
	public static function live(): array {
		HS_Card_Library_Snapshot::forget();
		$names = array_merge(
			self::manifest_names( HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::CARDS_OPTION ), true ),
			self::manifest_names( HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::BG_OPTION ), false )
		);
		foreach ( HS_Card_Library_Snapshot::stats_parts() as $part ) {
			$names[] = $part;
		}
		return $names;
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
