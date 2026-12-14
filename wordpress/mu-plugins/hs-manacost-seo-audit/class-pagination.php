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

		$post = self::queried_public_page();
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! isset( self::PATHS[ $post->ID ] ) || ! is_page_template( 'page-pagebuilder-latest.php' ) ) {
			self::redirect_unpaginated_static_page( $post );
			return;
		}

		self::resolve_latest_loop_page( $post, $page );
	}

	/**
	 * Returns the queried public page on GET/HEAD requests, or null.
	 *
	 * @return WP_Post|null
	 */
	private static function queried_public_page(): ?WP_Post {
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'page' !== $post->post_type
			|| 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		return in_array( $method, array( 'get', 'head' ), true ) ? $post : null;
	}

	/**
	 * Resolves canonicals and 404 boundaries on the two reviewed latest-post loops.
	 *
	 * @param WP_Post $post Queried page.
	 * @param int     $page Current page number (>= 2).
	 */
	private static function resolve_latest_loop_page( WP_Post $post, int $page ): void {
		$path = self::PATHS[ $post->ID ] . 'page/' . $page . '/';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare against exact known paths only.
		if ( ! is_string( $uri ) || explode( '?', $uri, 2 )[0] !== $path ) {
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

	/**
	 * Redirects /page/N/ requests on ordinary static pages that do not paginate posts or content,
	 * closing the WordPress infinite-pagination crawl trap.
	 *
	 * @param WP_Post $post Queried static page.
	 */
	private static function redirect_unpaginated_static_page( WP_Post $post ): void {
		if ( is_front_page() || is_page_template( 'page-pagebuilder-latest.php' ) ) {
			return;
		}
		if ( ( class_exists( 'HS_Site_Feed' ) && HS_Site_Feed::is_feed_page() )
			|| ( class_exists( 'HS_Category_Archive_Hubs' ) && HS_Category_Archive_Hubs::is_request() ) ) {
			return;
		}
		if ( ! self::should_redirect_static_paged( (string) $post->post_content ) ) {
			return;
		}
		$url = (string) get_permalink( $post );
		if ( '' === $url ) {
			return;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) ) {
			$url = (string) Manacost_Domain_Mirror::mirror_url( $url );
		}
		if ( wp_safe_redirect( $url, 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}

	/**
	 * Returns true when static page content contains neither <!--nextpage--> nor a paginated feed shortcode.
	 *
	 * @param string $content Raw post_content.
	 * @return bool
	 */
	public static function should_redirect_static_paged( string $content ): bool {
		if ( false !== strpos( $content, '<!--nextpage-->' ) ) {
			return false;
		}
		return 1 !== preg_match( '/\[(?:hs_decks|manacost_arena_decks|hs_arena_decks|td_block_[a-z0-9_]+|td_flex_block_[a-z0-9_]+|tdb_loop[a-z0-9_]*)\b/i', $content );
	}
}
