<?php
/**
 * WP-CLI only. Bind each reviewed archetype to a specific published deck code.
 *
 * wp --user=<admin> eval-file ops/wp-cli/repair-deck-titles.php deck-titles dry-run "$(cat plan.json)"
 * Repeat with apply or rollback and the same private plan. Each batch is a checkpoint.
 * Pin site (home_url), at (local MySQL time), and up to 50 rows with id, host,
 * sha256 of the raw code, en (reviewed archetype), ru (dictionary label), and
 * before = [title, source, auto, status, translated_at]. Use null for absent
 * fields. Only public labels, IDs, code hashes and translation state belong here.
 */
defined( 'WP_CLI' ) && WP_CLI || exit;

final class HS_Deck_Title_Repair {
	private const META = array(
		'_hs_english_title_source',
		'_hs_english_title_auto',
		'_hs_english_title_status',
		'_hs_english_title_translated_at',
	);

	/** @return int[] IDs changed or proposed, in plan order. */
	public static function run( array $plan, string $mode = 'dry-run' ): array {
		global $wpdb;
		$rows = $plan['rows'] ?? null;
		$at   = $plan['at'] ?? '';
		if ( ! current_user_can( 'manage_options' ) || ( $plan['site'] ?? '' ) !== home_url()
			|| ! in_array( $mode, array( 'dry-run', 'apply', 'rollback' ), true )
			|| ! is_array( $rows ) || ! array_is_list( $rows ) || ! $rows || count( $rows ) > 50
			|| ! is_string( $at ) || ! $at || mysql2date( 'Y-m-d H:i:s', $at, false ) !== $at ) {
			throw new RuntimeException( 'Invalid deck batch, site or permissions.' );
		}
		$write = 'dry-run' !== $mode;
		$engines = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (%s,%s) AND engine = 'InnoDB'",
			$wpdb->posts, $wpdb->postmeta
		) );
		// wpdb retries a lost connection on a fresh session, which would lose the
		// transaction and its row locks. Pin a single mysqli handle for this batch.
		$db = $wpdb->dbh;
		if ( 2 !== (int) $engines || ! $db instanceof mysqli || ! $db->begin_transaction( $write ? 0 : MYSQLI_TRANS_START_READ_ONLY ) ) {
			throw new RuntimeException( 'Transactional deck tables required.' );
		}
		$changes = array();
		$seen    = array();
		try {
			foreach ( $rows as $row ) {
				$id = $row['id'] ?? null;
				if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) || ! current_user_can( 'edit_post', $id ) ) {
					throw new RuntimeException( 'Invalid, duplicate or uneditable deck.' );
				}
				$seen[ $id ] = true;
				$before = $row['before'] ?? null;
				$after  = array( $row['ru'] ?? '', $row['en'] ?? '', $row['ru'] ?? '', 'resolved', $at );
				self::validate_labels( $id, $before, $after, $mode );
				$current = self::snapshot( $db, $id, $row, $write );
				list( $from, $to ) = 'rollback' === $mode ? array( $after, $before ) : array( $before, $after );
				if ( $current === $to ) {
					continue;
				}
				if ( $current !== $from ) {
					throw new RuntimeException( "Deck $id changed since review." );
				}
				if ( $write ) {
					self::write( $db, $id, $from, $to );
					if ( self::snapshot( $db, $id, $row, true ) !== $to ) {
						throw new RuntimeException( "Deck $id did not match the plan." );
					}
				}
				$changes[] = $id;
			}
			if ( ! $db->commit() ) {
				throw new RuntimeException( 'Deck commit failed. Recheck before retrying.' );
			}
		} catch ( Throwable $error ) {
			$db->rollback();
			throw $error;
		}
		if ( $write && $changes ) {
			foreach ( $changes as $id ) {
				clean_post_cache( $id );
			}
			update_option( 'hs_decks_cache_version', HS_Decks_Manager::get_decks_cache_version() + 1, false );
			if ( is_callable( array( 'Manacost_Cache_Purge', 'execute_decks_listing_cache_purge' ) ) ) {
				Manacost_Cache_Purge::execute_decks_listing_cache_purge();
			}
		}
		return $changes;
	}

	private static function validate_labels( int $id, mixed $before, array $after, string $mode ): void {
		if ( ! is_array( $before ) || ! array_is_list( $before ) || count( $before ) !== 5 || empty( $before[0] )
			|| ( null !== $before[2] && $before[2] !== $before[0] ) ) {
			throw new RuntimeException( 'Incomplete snapshot or editorial title.' );
		}
		foreach ( array_merge( $before, $after ) as $value ) {
			if ( null !== $value && ( ! is_string( $value ) || strlen( $value ) > 500 || sanitize_text_field( $value ) !== $value || is_serialized( $value ) ) ) {
				throw new RuntimeException( 'Invalid deck title field.' );
			}
		}
		// Legacy imports can predate the auto-title marker. Never infer consent to
		// overwrite a custom title merely because a translation timestamp exists.
		if ( 'rollback' !== $mode && null === $before[2] && $before[1] !== $before[0] ) {
			$terms = wp_get_object_terms( $id, 'deck_archetype', array( 'fields' => 'names' ) );
			if ( ( null !== $before[1] && ( 'resolved' !== $before[3] || ! $before[4] ) )
				|| ! is_array( $terms ) || count( $terms ) !== 1
				|| Unified_HS_Archetype_Translations::label_key( $terms[0] ) !== Unified_HS_Archetype_Translations::label_key( $before[0] ) ) {
				throw new RuntimeException( "Unverified legacy title on deck $id." );
			}
		}
		if ( ! Unified_HS_Archetype_Translations::looks_english( $after[1] )
			|| ! Unified_HS_Archetype_Translations::has_cyrillic( $after[0] )
			|| ( 'rollback' !== $mode && Unified_HS_Archetype_Translations::lookup( $after[1] ) !== $after[0] ) ) {
			throw new RuntimeException( 'Missing or changed translation.' );
		}
	}

	/** Read locked scalar values directly, avoiding stale persistent object cache entries. */
	private static function snapshot( mysqli $db, int $id, array $row, bool $lock ): array {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$post = $db->execute_query(
			"SELECT post_title FROM {$wpdb->posts} WHERE ID = ? AND post_type = 'hs_deck' AND post_status = 'publish'" . $suffix,
			array( $id )
		);
		$keys = array_merge( self::META, array( '_deck_code', '_deck_source_url', '_hide_from_feed', '_hs_deck_archived' ) );
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '?' ) );
		$fields = $db->execute_query(
			"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = ? AND meta_key IN ($placeholders)" . $suffix,
			array_merge( array( $id ), $keys )
		);
		if ( ! $post || ! $fields ) {
			throw new RuntimeException( "Deck $id snapshot failed." );
		}
		$title = $post->fetch_column();
		$values = $fields->fetch_all( MYSQLI_ASSOC );
		$meta = array_column( $values, 'meta_value', 'meta_key' );
		$host = wp_parse_url( $meta['_deck_source_url'] ?? '', PHP_URL_HOST );
		$code = $meta['_deck_code'] ?? '';
		$deck = Unified_HS_Deckstring_Helper::decode( $code );
		if ( ! $title || count( $values ) !== count( $meta ) || '1' === ( $meta['_hide_from_feed'] ?? '' )
			|| '1' === ( $meta['_hs_deck_archived'] ?? '' ) || ! in_array( $host, array( 'hsreplay.net', 'www.hsguru.com' ), true )
			|| $host !== ( $row['host'] ?? '' ) || hash( 'sha256', $code ) !== ( $row['sha256'] ?? '' )
			|| is_wp_error( $deck ) || ! $deck['hero_class'] || ! in_array( array_sum( $deck['cards'] ), array( 20, 30, 40 ), true ) ) {
			throw new RuntimeException( "Deck $id is out of scope or its code changed." );
		}
		$state = array( $title );
		foreach ( self::META as $key ) {
			$state[] = $meta[ $key ] ?? null;
		}
		return $state;
	}

	/** Avoid re-running import, auto-tagging and activity hooks on a historical deck. */
	private static function write( mysqli $db, int $id, array $from, array $to ): void {
		global $wpdb;
		if ( $to[0] !== $from[0] && ! $db->execute_query(
			"UPDATE {$wpdb->posts} SET post_title = ? WHERE ID = ?", array( $to[0], $id )
		) ) {
			throw new RuntimeException( "Could not update deck $id." );
		}
		foreach ( self::META as $index => $key ) {
			$value = $to[ $index + 1 ];
			$old   = $from[ $index + 1 ];
			if ( $value === $old ) {
				continue;
			}
			if ( null === $value ) {
				$result = $db->execute_query(
					"DELETE FROM {$wpdb->postmeta} WHERE post_id = ? AND meta_key = ?", array( $id, $key )
				);
			} elseif ( null === $old ) {
				$result = $db->execute_query(
					"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (?, ?, ?)", array( $id, $key, $value )
				);
			} else {
				$result = $db->execute_query(
					"UPDATE {$wpdb->postmeta} SET meta_value = ? WHERE post_id = ? AND meta_key = ?", array( $value, $id, $key )
				);
			}
			if ( ! $result || 1 !== $db->affected_rows ) {
				throw new RuntimeException( "Could not update deck $id metadata." );
			}
		}
	}
}

if ( 'deck-titles' === ( $args[0] ?? '' ) ) {
	try {
		$plan = json_decode( $args[2] ?? '', true, 12, JSON_THROW_ON_ERROR );
		$ids = HS_Deck_Title_Repair::run( $plan, $args[1] ?? 'dry-run' );
		WP_CLI::line( wp_json_encode( array( 'mode' => $args[1], 'count' => count( $ids ), 'ids' => $ids ) ) );
	} catch ( Throwable $error ) {
		WP_CLI::error( $error->getMessage() );
	}
}
