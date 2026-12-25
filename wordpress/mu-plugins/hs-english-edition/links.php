<?php
/**
 * English edition: hreflang in the head and the link after the article.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells search engines and readers about the English translation of an open article.
 */
final class HS_English_Edition_Links {

	private const SITE   = 'https://hs-manacost.ru/';
	private const MARKER = '<p class="hs-english-edition">';

	/** Same rule as the export for translation: closed text is never offered in English. */
	private const CLOSED = '/\[(?:vip_locker|panelVIP|svl)|wp:svl\/|svl-locker/i';

	/**
	 * Canonical that IndexPilot printed for the open article; null when it printed none.
	 *
	 * @var string|null
	 */
	private static ?string $canonical = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'indexpilot_canonical', array( self::class, 'remember_canonical' ), PHP_INT_MAX, 2 );
		// Right after the head of IndexPilot (priority 1), which resolves the canonical.
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		// Last in the article: after the end banner (30) and the Google block (40), so nothing moves.
		add_filter( 'the_content', array( self::class, 'append' ), 45 );
	}

	/**
	 * Remember the final canonical of the open article.
	 *
	 * @param mixed $canonical Canonical after every other filter.
	 * @param mixed $context   IndexPilot page context.
	 * @return mixed The canonical, unchanged.
	 */
	public static function remember_canonical( $canonical, $context = null ) {
		if (
			is_object( $context )
			&& 'post' === ( $context->type ?? '' )
			&& get_queried_object_id() === (int) ( $context->object_id ?? 0 )
		) {
			self::$canonical = is_string( $canonical ) ? $canonical : '';
		}
		return $canonical;
	}

	/** Print the pair of language versions on the canonical host. */
	public static function head(): void {
		$english = self::english_url();
		if ( '' === $english ) {
			return;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return;
		}
		$post      = get_queried_object();
		$permalink = $post instanceof WP_Post ? (string) get_permalink( $post ) : '';
		$canonical = self::$canonical ?? ( $post instanceof WP_Post ? (string) wp_get_canonical_url( $post ) : '' );
		// An article that names another page as canonical has no language pair of its own.
		if ( $canonical !== $permalink || ! str_starts_with( $canonical, self::SITE ) || self::is_closed_from_search() ) {
			return;
		}
		foreach (
			array(
				'ru'        => $canonical,
				'en'        => $english,
				'x-default' => $english,
			) as $language => $url
		) {
			echo '<link rel="alternate" hreflang="' . esc_attr( $language ) . '" href="' . esc_url( $url ) . '">' . "\n";
		}
	}

	/**
	 * Append the link to the main article body once.
	 *
	 * @param mixed $content Filtered post content.
	 * @return mixed
	 */
	public static function append( $content ) {
		if (
			! is_string( $content )
			|| ! in_the_loop()
			|| ! is_main_query()
			|| get_the_ID() !== get_queried_object_id()
			|| doing_filter( 'get_the_excerpt' )
			|| str_contains( $content, self::MARKER )
		) {
			return $content;
		}
		$english = self::english_url();
		if ( '' === $english ) {
			return $content;
		}
		return $content . self::MARKER . '<a href="' . esc_url( $english ) . '" hreflang="en" lang="en">Read in English</a></p>';
	}

	/**
	 * Whether the page prints noindex. This is the value WordPress puts into the robots tag:
	 * IndexPilot and the site modules join the same filter, and it works without IndexPilot too.
	 */
	private static function is_closed_from_search(): bool {
		$robots = apply_filters( 'wp_robots', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the core filter itself.
		return is_array( $robots ) && ( ! empty( $robots['noindex'] ) || ! empty( $robots['none'] ) );
	}

	/**
	 * Whether an article is published by link only: such an article is not meant to be found.
	 *
	 * @param int $post_id Post id.
	 */
	private static function is_link_only( int $post_id ): bool {
		return class_exists( 'HS_Link_Only_Posts' ) && HS_Link_Only_Posts::is_link_only( $post_id );
	}

	/**
	 * Address of the translation when the request shows a reader the first page of an open,
	 * published article that has one.
	 */
	private static function english_url(): string {
		if (
			is_admin()
			|| is_feed()
			|| is_embed()
			|| is_preview()
			|| wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| defined( 'MANACOST_GUIDE_PDF_RENDERING' )
			|| ! is_singular( 'post' )
			|| (int) get_query_var( 'page' ) > 1
			|| (int) get_query_var( 'cpage' ) > 0
		) {
			return '';
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return '';
		}
		$english = HS_English_Edition_Sync::url( $post->ID );
		if ( '' === $english || self::is_link_only( $post->ID ) || has_term( 'vip', 'category', $post ) || 1 === preg_match( self::CLOSED, $post->post_content ) ) {
			return '';
		}
		return $english;
	}
}
