<?php
/**
 * Visibility of public deck lists and article embeds.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** A public feed can contain a shortcode for a second, editable deck. */
final class Unified_HS_Deck_Visibility {

	/**
	 * Article embeds can outlive a deck's publication. Editors can still preview it.
	 *
	 * @param int $id Deck post ID.
	 */
	public static function can_show( int $id ): bool {
		$deck = $id > 0 ? get_post( $id ) : null;
		if ( ! $deck || ! in_array( $deck->post_type, array( 'hs_deck', 'top_deck_legend' ), true ) ) {
			return false;
		}
		return ( 'publish' === $deck->post_status && '' === $deck->post_password ) || current_user_can( 'edit_post', $id );
	}

	/**
	 * A password unlocks only the post itself. Never put its content in a public embed.
	 *
	 * @param int $id Deck post ID.
	 */
	public static function can_show_panel( int $id ): bool {
		if ( self::can_show( $id ) ) {
			return true;
		}
		$deck = $id > 0 ? get_post( $id ) : null;
		return $deck && 'hs_deck' === $deck->post_type && 'publish' === $deck->post_status
			&& '' !== $deck->post_password && ! post_password_required( $deck );
	}

	/**
	 * Narrow the results of a public, password-free post query without individual meta queries.
	 *
	 * @param array $post_ids       Candidate IDs.
	 * @param bool  $exclude_random Exclude decks not eligible for random selection.
	 * @return list<int>
	 */
	public static function feed_ids( array $post_ids, bool $exclude_random = false ): array {
		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( ! $post_ids ) {
			return array();
		}
		update_meta_cache( 'post', $post_ids );
		$filtered = array();
		foreach ( $post_ids as $id ) {
			if ( '1' === get_post_meta( $id, '_hide_from_feed', true ) || '1' === get_post_meta( $id, '_hs_deck_archived', true ) ) {
				continue;
			}
			if ( $exclude_random && '1' === get_post_meta( $id, '_exclude_from_random', true ) ) {
				continue;
			}
			$filtered[] = $id;
		}
		return $filtered;
	}

	/**
	 * A rendered shortcode can include a private preview. Only anonymous requests
	 * read and write shared HTML, including AJAX responses and archive wrappers.
	 *
	 * @param mixed $ttl     Configured cache duration.
	 * @param array $filters Active feed filters.
	 */
	public static function cache_ttl( $ttl, array $filters = array() ): int {
		if ( is_user_logged_in() ) {
			return 0;
		}
		$sort = sanitize_key( (string) ( $filters['sort'] ?? '' ) );
		return in_array( $sort, array( 'likes', 'dislikes' ), true ) ? min( (int) $ttl, 5 * MINUTE_IN_SECONDS ) : (int) $ttl;
	}
}
