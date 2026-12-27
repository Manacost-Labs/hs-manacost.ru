<?php
/**
 * Resolve a historical collision when reading a public archetype archive.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** Limit the preference for populated terms to public archive reads. */
final class HS_Decks_Archive_Terms {

	/** Register the archive lookup alongside the other deck filters. */
	public static function init(): void {
		add_filter( 'get_terms_args', array( self::class, 'prefer_populated_archive' ), 10, 2 );
	}

	/**
	 * Older archives can share their slug with an empty term. Both get_term_by()
	 * and WP_Tax_Query request a single match without specifying an order.
	 *
	 * @param array<string, mixed> $args       Parsed term query arguments.
	 * @param string[]             $taxonomies Queried taxonomies.
	 * @return array<string, mixed>
	 */
	public static function prefer_populated_archive( array $args, array $taxonomies ): array {
		if ( array( 'deck_archetype' ) !== $taxonomies || empty( $args['slug'] )
			|| 1 !== count( (array) $args['slug'] ) || 1 !== (int) $args['number']
			|| 'all' !== $args['get'] || 'all' !== $args['fields'] || 'none' !== $args['orderby'] ) {
			return $args;
		}

		if ( self::is_archive_read() ) {
			$args['orderby'] = 'count';
			$args['order']   = 'DESC';
		}
		return $args;
	}

	/**
	 * Core uses the same lookup to detect conflicts when editing terms. Native
	 * feeds render the raw query and don't pass through the deck visibility rules.
	 */
	private static function is_archive_read(): bool {
		if ( wp_doing_cron() || wp_is_rest_endpoint() ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			return doing_action( 'wp_ajax_hs_decks_filter' ) || doing_action( 'wp_ajax_nopriv_hs_decks_filter' );
		}
		return did_action( 'parse_request' ) && ! is_admin() && ! is_feed()
			&& in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true );
	}
}
