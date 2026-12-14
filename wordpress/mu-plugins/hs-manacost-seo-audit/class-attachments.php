<?php
/**
 * Narrow exceptions to the core attachment-to-file redirect for missing legacy media.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the reviewed page URLs, never uploads, REST endpoints or arbitrary attachment IDs. */
final class HS_Manacost_SEO_Attachments {

	/**
	 * Reviewed legacy attachment URLs mapped to [attachment_id, expected_parent_id, optional_target_path].
	 * Entries without a target path redirect to their verified published parent (or 404 when parent=0),
	 * except orphan deck attachments 22933 (/top-decks/) and 122469 (/hearthstone-meta/) which resolve to page 77308.
	 *
	 * @var array<string, array{0: int, 1: int, 2?: string}>
	 */
	private const PAGES = array(
		'/hearthstone-meta/'                              => array( 122469, 0 ),
		'/top-decks/'                                     => array( 22933, 0 ),
		'/random-v-hearthstone/random-hearthstone-2/'     => array( 42506, 42484 ),
		'/boss-novogo-dopolneniya-chernaya-gora/1-boss-hs-manacost/' => array( 4975, 4973 ),
		'/luchshie-kolody-s-mexa-ktunom/ktun-chernoknizhnik/' => array( 91494, 91490 ),
		'/kolody-volnogo-rezhima-ijul/wild/'              => array( 36488, 36470 ),
		'/kolody-tretego-dnya-rastaxanovyx-igrishh/odd-paladin-hs-replay/' => array( 102231, 102207 ),
		'/podborka-volniy-proekt-bumnogo-dnya/zhrec-na-predsmertnyx-xripax/' => array( 92978, 92969 ),
		'/podborka-interesnyh-kolod-kik/jogg-saron-mag-ot-valash/' => array( 77104, 77101 ),
		'/10-fan-kolod-hearthstone/'                      => array( 24935, 0 ),
		'/0-1/'                                           => array( 24871, 0 ),
		// High-traffic GSC parented attachment URLs rescued from raw-image / S3 403 redirects.
		'/meta-ot-tempostorm-standard/tempo-meta-2/'      => array( 34223, 34217 ),
		'/obzor-izmenenij-kucha/1-619/'                   => array( 33415, 33235 ),
		'/top-kolody-volnogo-1/volnyyreg1/'               => array( 50309, 50268 ),
		'/kak-igrat-zveryami-na-polyax-srazhenij/hearthstone-battlegrounds-g/' => array( 138618, 138609 ),
		'/deck/mediv-zhrec/mediv-zhrec/'                  => array( 295666, 295665 ),
		'/top-kolody-ekspedicii-ungoro/shaman-na-elementalyax/' => array( 58931, 58918 ),
		'/gajd-proxozhdeniya-tretiego-kvartala-vecherinka-v-karazhane/manastorm-217x300/' => array( 40973, 40964 ),
		'/kolody-tretego-dnya-rastaxanovyx-igrishh/mexa-ktun-otk-druid-hsreplay/' => array( 102238, 102207 ),
		'/arthanis-karty-protossov-hearthstone-starcraft/anons3-6/' => array( 280128, 280126 ),
		'/2-years-on-youtube/34481-2/'                    => array( 34485, 34481 ),
		'/manacost-35-open/manacost-open/'                => array( 43313, 43308 ),
		// High-traffic GSC orphan and legacy-class attachment URLs with verified single-hop HTML destinations.
		'/tavern-brawl/'                                  => array( 23467, 0, '/category/pot/' ),
		'/koloda-potasovka/'                              => array( 29312, 0, '/category/pot/' ),
		'/meta-bg/'                                       => array( 21629, 0, '/battleground/strategies/' ),
		'/bg/'                                            => array( 47069, 0, '/battleground/strategies/' ),
		'/bg-nerf/'                                       => array( 187850, 0, '/category/polya-srazhenij/' ),
		'/patch-v-igre/'                                  => array( 162099, 0, '/category/novosti/' ),
		'/priest/'                                        => array( 1334, 0, '/hearthstone-top-decks/zhrec/' ),
		'/standard/'                                      => array( 27879, 0, '/hearthstone-top-decks/' ),
		'/hs/'                                            => array( 11466, 0, '/' ),
		'/hs-manacost-ru/'                                => array( 301018, 0, '/' ),
		'/manakost/'                                      => array( 23472, 0, '/' ),
		'/hearthstone-vk/'                                => array( 107020, 0, '/' ),
		'/top-kolody/top-kolody-maga/mag-na-elementalyax-ot-blizzard/' => array( 86646, 1833, '/hearthstone-top-decks/mag/' ),
		'/top-kolody/top-kolody-maga/secret-mag/'         => array( 60675, 1833, '/hearthstone-top-decks/mag/' ),
		'/top-kolody/top-koloda-druida/koloda-druid-6-2/' => array( 73499, 1802, '/hearthstone-top-decks/druid/' ),
		'/top-kolody/top-kolody-zhreca/quest-priest/'     => array( 58768, 1827, '/hearthstone-top-decks/zhrec/' ),
		'/top-kolody/top-kolody-shamana/kthun-shaman/'    => array( 33716, 1814, '/hearthstone-top-decks/shaman/' ),
	);

	/** Run before redirect_canonical sends the visitor to the missing file. */
	public static function resolve(): void {
		if ( ! is_attachment() || is_feed() || is_preview() || get_option( 'wp_attachment_pages_enabled' ) ) {
			return;
		}

		$path = self::request_path();
		if ( '' === $path ) {
			return;
		}

		if ( ! isset( self::PAGES[ $path ] ) ) {
			self::resolve_query_attachment();
			return;
		}

		$spec        = self::PAGES[ $path ];
		$id          = $spec[0];
		$parent      = $spec[1];
		$target_path = $spec[2] ?? '';
		if ( ! self::matches_attachment( get_queried_object(), $id, $parent, $path ) ) {
			return;
		}

		if ( '' !== $target_path ) {
			self::redirect_url( home_url( $target_path ) );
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
	 * Extracts the normalized request path for GET/HEAD attachment requests, or empty string otherwise.
	 *
	 * @return string
	 */
	private static function request_path(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return '';
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared to an exact allowlist only.
		$path = is_string( $uri ) ? explode( '?', $uri, 2 )[0] : '';
		return '/hearthstone-meta' === $path ? '/hearthstone-meta/' : $path;
	}

	/**
	 * Verifies that the queried object matches the reviewed attachment ID, parent, status and slug.
	 *
	 * @param mixed  $image     Queried object.
	 * @param int    $id        Expected attachment ID.
	 * @param int    $parent_id Expected post_parent ID.
	 * @param string $path      Request path.
	 * @return bool
	 */
	private static function matches_attachment( $image, int $id, int $parent_id, string $path ): bool {
		return $image instanceof WP_Post
			&& $id === (int) $image->ID
			&& $parent_id === (int) $image->post_parent
			&& 'inherit' === $image->post_status
			&& '' === $image->post_password
			&& basename( $path ) === $image->post_name;
	}

	/**
	 * Issues a single-hop 301 redirect while preserving active domain mirror rules.
	 *
	 * @param string $url Target canonical URL.
	 */
	private static function redirect_url( string $url ): void {
		if ( class_exists( 'Manacost_Domain_Mirror' ) ) {
			$url = Manacost_Domain_Mirror::mirror_url( $url );
		}
		if ( wp_safe_redirect( $url, 301, 'HS Manacost SEO' ) ) {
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
