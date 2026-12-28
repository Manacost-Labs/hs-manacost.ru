<?php
/**
 * Morph: database access of the pass over the decks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Reads past the object cache what other processes change, and the lock that keeps a pass alone. */
final class HS_Morph_Store {

	/**
	 * Published decks after an id.
	 *
	 * @param int    $cursor   Last processed deck.
	 * @param int    $size     Batch size.
	 * @param string $meta_key Only decks with this meta, in any status.
	 * @return list<int>
	 */
	public static function decks_after( int $cursor, int $size, string $meta_key = '' ): array {
		global $wpdb;
		if ( '' !== $meta_key ) {
			$sql = $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d", $meta_key, $cursor, $size );
		} else {
			$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'hs_deck' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $cursor, $size );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- both queries are prepared above; WP_Query has no "after this id".
		return array_values( array_map( 'intval', $wpdb->get_col( $sql ) ) );
	}

	/**
	 * Archetype term ids of a deck past every cache: another process can have changed them a second ago.
	 *
	 * @param int $id Deck.
	 * @return int[]
	 */
	public static function terms( int $id ): array {
		global $wpdb;
		$sql = "SELECT tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared here; the object cache is what must be avoided.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $id, HS_Morph_Terms::TAXONOMY ) ) );
	}

	/**
	 * Code of a deck past every cache: an editor can have changed it while the service was answering.
	 *
	 * @param int $id Deck.
	 */
	public static function code( int $id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the object cache is what must be avoided.
		return HS_Morph_Client::code( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_deck_code' ORDER BY meta_id LIMIT 1", $id ) ) );
	}

	/**
	 * Count again the decks of archetypes whose number is wrong. WordPress counts them at the end of a batch, and
	 * a killed batch never gets there.
	 */
	public static function recount(): void {
		global $wpdb;
		$sql = "SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt
			LEFT JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
			LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'hs_deck' AND p.post_status = 'publish'
			WHERE tt.taxonomy = %s GROUP BY tt.term_taxonomy_id, tt.count HAVING tt.count <> COUNT(p.ID)";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared here; the stored numbers are what is checked.
		$wrong = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, HS_Morph_Terms::TAXONOMY ) ) );
		if ( $wrong ) {
			wp_update_term_count_now( $wrong, HS_Morph_Terms::TAXONOMY );
		}
	}

	/**
	 * An option as it is in the database now: a pass and its stop are different processes.
	 *
	 * @param string $name Option.
	 * @return mixed Null when there is none.
	 */
	public static function option( string $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the cached value can be older than the change this waits for.
		return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
	}

	/** Name of the lock, own for every site of the database server. */
	private static function lock_name(): string {
		global $wpdb;
		return 'hs_morph_' . substr( hash( 'sha256', constant( 'DB_NAME' ) . ':' . $wpdb->prefix . HS_Morph_Backfill::STATE ), 0, 48 );
	}

	/**
	 * Take the lock of the pass and the undo. The database gives it back by itself when the process dies.
	 *
	 * @param int $wait Seconds to wait.
	 */
	public static function lock( int $wait ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock of this connection, never cached.
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), $wait ) );
	}

	/** Give the lock back. */
	public static function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the lock taken above.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}
}
