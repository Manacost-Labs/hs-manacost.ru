<?php
/**
 * Keep real Newspaper latest-post pages distinct and reject empty continuations.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the two reviewed, unfiltered latest-post loops. */
final class HS_Manacost_SEO_Pagination {

	private const PATHS = array(
		12323 => '/predstoyashhie-turniry/',
		18313 => '/mhl/ladder/',
	);

	/** Use the same page size as td_data_source::shortcode_to_args without running the loop twice. */
	public static function resolve(): void {
		$page = (int) get_query_var( 'paged' );
		if ( $page < 2 || is_feed() || is_preview() || is_user_logged_in() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! isset( self::PATHS[ $post->ID ] ) || 'page' !== $post->post_type
			|| 'publish' !== $post->post_status || '' !== $post->post_password || ! is_page_template( 'page-pagebuilder-latest.php' ) ) {
			return;
		}
		$path   = self::PATHS[ $post->ID ] . 'page/' . $page . '/';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare against exact known paths only.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! is_string( $uri ) || explode( '?', $uri, 2 )[0] !== $path || ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return;
		}

		$settings = get_post_meta( $post->ID, 'td_homepage_loop', true );
		$settings = '' === $settings ? array() : $settings;
		if ( ! is_array( $settings ) || array_diff( array_keys( $settings ), array( 'limit' ) ) ) {
			return;
		}
		$limit = empty( $settings['limit'] ) ? get_option( 'posts_per_page' ) : $settings['limit'];
		if ( ! is_numeric( $limit ) || (int) $limit < 1 ) {
			return;
		}
		// The status count is an upper bound. Public listings also exclude link-only posts.
		$count = (int) ( wp_count_posts()->publish ?? 0 );
		$posts = array();
		if ( $page <= ceil( $count / (int) $limit ) ) {
			$posts = get_posts(
				array(
					'post_type'        => 'post',
					'post_status'      => 'publish',
					'fields'           => 'ids',
					'numberposts'      => 1,
					'offset'           => ( $page - 1 ) * (int) $limit,
					'suppress_filters' => false,
				)
			);
		}
		if ( array() === $posts ) {
			HS_Manacost_SEO_Audit::not_found();
			return;
		}

		$canonical = static fn(): string => 'https://hs-manacost.ru' . $path;
		add_filter( 'indexpilot_canonical', $canonical, 20 );
		add_filter(
			'get_canonical_url',
			static fn( string $url, WP_Post $subject ): string => $subject->ID === $post->ID ? $canonical() : $url,
			20,
			2
		);
	}
}
