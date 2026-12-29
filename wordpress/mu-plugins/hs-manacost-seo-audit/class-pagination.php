<?php
/**
 * Close the endless /page/N/ addresses of ordinary static pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A page without a paginated list has one address. */
final class HS_Manacost_SEO_Pagination {

	/** Send a visitor of a continuation to the page itself. */
	public static function resolve(): void {
		if ( (int) get_query_var( 'paged' ) < 2 || is_feed() || is_preview() || is_user_logged_in() ) {
			return;
		}

		$post = self::queried_public_page();
		if ( $post instanceof WP_Post ) {
			self::redirect_unpaginated_static_page( $post );
		}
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
	 * Redirects /page/N/ requests on ordinary static pages that do not paginate posts or content,
	 * closing the WordPress infinite-pagination crawl trap.
	 *
	 * @param WP_Post $post Queried static page.
	 */
	private static function redirect_unpaginated_static_page( WP_Post $post ): void {
		// A page of hs-text-pages shows its text only, even when the theme template of the stored page lists the latest posts.
		$text = class_exists( 'HS_Text_Pages_List' ) && null !== HS_Text_Pages_List::find( (string) get_page_uri( $post ) );
		if ( is_front_page() || ( ! $text && is_page_template( 'page-pagebuilder-latest.php' ) ) ) {
			return;
		}
		if ( ( class_exists( 'HS_Site_Feed' ) && HS_Site_Feed::is_feed_page() )
			|| ( class_exists( 'HS_Category_Archive_Hubs' ) && HS_Category_Archive_Hubs::is_request() ) ) {
			return;
		}
		if ( ! $text && ! self::should_redirect_static_paged( (string) $post->post_content ) ) {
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
