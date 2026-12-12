<?php
/**
 * Narrow exceptions to the core attachment-to-file redirect for missing legacy media.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the reviewed page URLs, never uploads, REST endpoints or arbitrary attachment IDs. */
final class HS_Manacost_SEO_Attachments {

	/** Original attachment, original parent, verified replacement and its exact path. */
	private const PAGES = array(
		'/top-decks/'                                 => array( 22933, 0, 77308, '/hearthstone-top-decks/' ),
		'/random-v-hearthstone/random-hearthstone-2/' => array( 42506, 42484, 42484, '/random-v-hearthstone/' ),
		'/0-1/'                                       => array( 24871, 0, 0, '' ),
	);

	/** Run before redirect_canonical sends the visitor to the missing file. */
	public static function resolve(): void {
		if ( ! is_attachment() || is_feed() || is_preview() || get_option( 'wp_attachment_pages_enabled' ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared to an exact allowlist only.
		$path   = is_string( $uri ) ? explode( '?', $uri, 2 )[0] : '';
		if ( ! isset( self::PAGES[ $path ] ) || ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return;
		}

		list( $id, $parent, $target, $destination ) = self::PAGES[ $path ];
		$image                                      = get_queried_object();
		if ( ! $image instanceof WP_Post || $id !== (int) $image->ID || $parent !== (int) $image->post_parent
			|| 'inherit' !== $image->post_status || '' !== $image->post_password || basename( $path ) !== $image->post_name ) {
			return;
		}

		if ( 0 === $target ) {
			// No parent, public references or equivalent replacement. Use the normal theme error page.
			global $wp_query;
			remove_action( 'template_redirect', 'redirect_canonical' );
			remove_action( 'template_redirect', 'wp_old_slug_redirect' );
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}

		$post = get_post( $target );
		$url  = home_url( $destination );
		if ( class_exists( 'Manacost_Domain_Mirror' ) ) {
			$url = Manacost_Domain_Mirror::mirror_url( $url );
		}
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password
			&& get_permalink( $post ) === $url && wp_safe_redirect( $url, 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}
}
