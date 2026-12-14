<?php
/**
 * Narrow exceptions to the core attachment-to-file redirect for legacy media.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the reviewed page URLs, never uploads, REST endpoints or arbitrary attachment IDs. */
final class HS_Manacost_SEO_Attachments {

	/** Original attachment and original parent. Two orphans have a verified deck destination. */
	private const PAGES = array(
		'/hearthstone-meta/'                          => array( 122469, 0 ),
		'/top-decks/'                                 => array( 22933, 0 ),
		'/random-v-hearthstone/random-hearthstone-2/' => array( 42506, 42484 ),
		'/boss-novogo-dopolneniya-chernaya-gora/1-boss-hs-manacost/' => array( 4975, 4973 ),
		'/luchshie-kolody-s-mexa-ktunom/ktun-chernoknizhnik/' => array( 91494, 91490 ),
		'/kolody-volnogo-rezhima-ijul/wild/'          => array( 36488, 36470 ),
		'/kolody-tretego-dnya-rastaxanovyx-igrishh/odd-paladin-hs-replay/' => array( 102231, 102207 ),
		'/podborka-volniy-proekt-bumnogo-dnya/zhrec-na-predsmertnyx-xripax/' => array( 92978, 92969 ),
		'/podborka-interesnyh-kolod-kik/jogg-saron-mag-ot-valash/' => array( 77104, 77101 ),
		'/10-fan-kolod-hearthstone/'                  => array( 24935, 0 ),
		'/0-1/'                                       => array( 24871, 0 ),
	);

	/** Run before redirect_canonical sends the visitor to the missing file. */
	public static function resolve(): void {
		if ( ! is_attachment() || is_feed() || is_preview() || get_option( 'wp_attachment_pages_enabled' ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared to an exact allowlist only.
		$path   = is_string( $uri ) ? explode( '?', $uri, 2 )[0] : '';
		if ( ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return;
		}

		if ( '/hearthstone-meta' === $path ) {
			$path .= '/';
		}
		if ( ! isset( self::PAGES[ $path ] ) ) {
			self::resolve_query_attachment();
			return;
		}

		list( $id, $parent ) = self::PAGES[ $path ];
		$image               = get_queried_object();
		if ( ! $image instanceof WP_Post || $id !== (int) $image->ID || $parent !== (int) $image->post_parent
			|| 'inherit' !== $image->post_status || '' !== $image->post_password || basename( $path ) !== $image->post_name ) {
			return;
		}

		$target = in_array( $id, array( 22933, 122469 ), true ) ? 77308 : $parent;
		if ( 0 === $target ) {
			// No parent, public references or equivalent replacement. Use the normal theme error page.
			HS_Manacost_SEO_Audit::not_found();
			return;
		}

		$post = get_post( $target );
		$url  = home_url( $parent ? dirname( $path ) . '/' : '/hearthstone-top-decks/' );
		if ( class_exists( 'Manacost_Domain_Mirror' ) ) {
			$url = Manacost_Domain_Mirror::mirror_url( $url );
		}
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password
			&& get_permalink( $post ) === $url && wp_safe_redirect( $url, 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}

	/**
	 * Resolves ?attachment_id=NNN URLs when WordPress attachment pages are disabled.
	 * WordPress core redirect_canonical() can leave query-based attachment URLs on HTTP 200
	 * when the parent post belongs to a non-public post type.
	 */
	private static function resolve_query_attachment(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only public attachment canonicalization.
		if ( ! isset( $_GET['attachment_id'] ) ) {
			return;
		}

		$image = get_queried_object();
		if ( ! $image instanceof WP_Post || 'attachment' !== $image->post_type
			|| 'inherit' !== $image->post_status || '' !== $image->post_password ) {
			return;
		}

		$parent_url = '';
		if ( $image->post_parent > 0 ) {
			$parent = get_post( $image->post_parent );
			if ( ! $parent instanceof WP_Post || 'publish' !== $parent->post_status || '' !== $parent->post_password ) {
				HS_Manacost_SEO_Audit::not_found();
				return;
			}
			if ( is_post_type_viewable( $parent->post_type ) ) {
				$parent_url = (string) get_permalink( $parent );
			}
		}

		$file_url = (string) wp_get_attachment_url( $image->ID );
		$target   = self::query_attachment_target( $file_url, $parent_url );
		if ( '' !== $target && class_exists( 'Manacost_Domain_Mirror' ) ) {
			$target = (string) Manacost_Domain_Mirror::mirror_url( $target );
		}

		$validated = '' !== $target ? (string) wp_validate_redirect( $target, '' ) : '';
		if ( '' === $validated && '' !== $parent_url ) {
			$fallback  = class_exists( 'Manacost_Domain_Mirror' ) ? (string) Manacost_Domain_Mirror::mirror_url( $parent_url ) : $parent_url;
			$validated = (string) wp_validate_redirect( $fallback, '' );
		}

		if ( '' === $validated ) {
			HS_Manacost_SEO_Audit::not_found();
			return;
		}

		if ( wp_safe_redirect( $validated, 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}

	/**
	 * Pure target selector for query-based ?attachment_id= URLs.
	 * Rejects self-referencing attachment_id= URLs to prevent redirect loops.
	 *
	 * @param string $file_url   Direct media URL.
	 * @param string $parent_url Public parent post permalink.
	 * @return string
	 */
	public static function query_attachment_target( string $file_url, string $parent_url ): string {
		$file_url = trim( $file_url );
		if ( '' !== $file_url && false === stripos( $file_url, 'attachment_id=' ) ) {
			return $file_url;
		}
		$parent_url = trim( $parent_url );
		if ( '' !== $parent_url && false === stripos( $parent_url, 'attachment_id=' ) ) {
			return $parent_url;
		}
		return '';
	}
}
