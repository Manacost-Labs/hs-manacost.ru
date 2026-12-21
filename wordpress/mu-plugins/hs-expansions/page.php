<?php
/**
 * Hearthstone expansions: the public /expansions/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var before
 * the main query, so no 404, guessed redirect or unrelated queried object leaks in.
 */
final class HS_Expansions_Page {

	public const VERSION      = '1.0.0';
	public const PATH         = '/expansions/';
	public const SEASONS_PATH = '/battleground/seasons/';

	/** Page key => canonical path: the expansions and the Battlegrounds seasons. */
	public const PATHS          = array(
		'sets'    => self::PATH,
		'seasons' => self::SEASONS_PATH,
		'patches' => '/patches/',
	);
	public const DISABLE_OPTION = 'hs_expansions_disabled';

	private const QUERY_VAR = 'hs_expansions';

	/**
	 * Markup of the page, built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * Set tags being edited, by term id (see tag_editing()).
	 *
	 * @var array<int, true>
	 */
	private static $editing = array();

	/**
	 * Tag links of this request, built once for the page and its schema.
	 *
	 * @var array<string, string>|null
	 */
	private static $links = null;

	/** Hook registration. */
	public static function register(): void {
		require_once __DIR__ . '/patches.php';
		add_filter( 'hs_manacost_lightbox_should_enqueue', array( HS_Patch_Archive::class, 'lightbox' ) );
		add_shortcode( 'hs_patch', array( HS_Patch_Archive::class, 'shortcode' ) );
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		// After Newspaper's tagdiv_pre_handle_404 (10): it answers false for any URL url_to_postid() resolves,
		// and at the same priority it would run later and turn the page into the theme's 404.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Canonical redirect before anything else runs; SEO plugins hook their head output on template_redirect.
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Art and logos keep real addresses and the browser's lazy loading instead of WP Rocket's
		// data-lazy-src placeholders and noscript copies.
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		// The page marks its own largest image (the newest set's art, preloaded in head()); WP Rocket's
		// stored above-the-fold preloads are applied at boot, before the request is known, so the
		// preload it adds in its buffer (priority 17) is removed right after.
		add_filter( 'rocket_above_the_fold_optimization', array( self::class, 'above_the_fold' ) );
		add_filter( 'rocket_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_filter( 'rocket_performance_hints_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		// Switching the page off or on, a set's tag appearing, being renamed, gaining its first post or
		// losing its last, or going, must not leave cached copies of the old state.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		add_action( 'created_post_tag', array( self::class, 'tag_changed' ) );
		// A rename away from a set's slug: the old slug is noted before the edit, the purge runs after it.
		add_action( 'edit_terms', array( self::class, 'tag_editing' ), 10, 2 );
		add_action( 'edited_post_tag', array( self::class, 'tag_edited' ) );
		// A post count change is written by _update_post_term_count; edited_term_taxonomy is the only hook after that write.
		add_action( 'edited_term_taxonomy', array( self::class, 'tag_counted' ), 10, 2 );
		add_action( 'delete_post_tag', array( self::class, 'tag_deleted' ), 10, 3 );
		HS_Expansions_Seo::register();
	}

	/** Whether the page is switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Which page a request path is (with or without the trailing slash): sets, seasons or ''.
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function page_for( string $path ): string {
		if ( '' !== HS_Patch_Archive::version( $path ) ) {
			return 'patches';
		}
		foreach ( self::PATHS as $page => $canonical ) {
			if ( rtrim( $canonical, '/' ) === $path || $canonical === $path ) {
				return $page;
			}
		}
		return '';
	}

	/**
	 * Whether a request path is one of the pages.
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function matches( string $path ): bool {
		return '' !== self::page_for( $path );
	}

	/**
	 * Public URL of a page.
	 *
	 * @param string $page sets (default) or seasons.
	 */
	public static function url( string $page = 'sets' ): string {
		return home_url( self::path( $page ) );
	}

	/** Canonical path, including a validated release when requested.
	 *
	 * @param string $page Page key.
	 */
	private static function path( string $page ): string {
		$version = 'patches' === $page ? self::patch() : '';
		return '' !== $version ? '/patches/' . $version . '/' : ( self::PATHS[ $page ] ?? self::PATH );
	}

	/** Current release or the archive root. */
	public static function patch(): string {
		return HS_Patch_Archive::version( self::request_path() );
	}

	/**
	 * Replace whatever the rewrite rules matched for the page path.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		$page = self::page_for( self::request_path() );
		if ( self::disabled() || '' === $page ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ] );
			}
			return $query_vars;
		}
		return array( self::QUERY_VAR => $page );
	}

	/** Whether the main query is one of the pages. */
	public static function current(): bool {
		return '' !== self::current_page();
	}

	/** Which page the main query is: sets, seasons or ''. */
	public static function current_page(): string {
		global $wp_query;
		if ( ! $wp_query instanceof WP_Query || ! $wp_query->is_main_query() || $wp_query->is_404() || self::disabled() ) {
			return '';
		}
		$page = $wp_query->get( self::QUERY_VAR );
		return is_string( $page ) && isset( self::PATHS[ $page ] ) ? $page : '';
	}

	/**
	 * The page is neither home, archive nor 404.
	 *
	 * @param WP_Query $query Query being parsed.
	 */
	public static function parse_query( WP_Query $query ): void {
		if ( ! $query->is_main_query() || ! $query->get( self::QUERY_VAR ) ) {
			return;
		}
		$query->is_home     = false;
		$query->is_archive  = false;
		$query->is_404      = false;
		$query->is_singular = false;
		$query->is_page     = false;
	}

	/**
	 * No database query for the page request.
	 *
	 * @param mixed    $posts Short-circuit value.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( self::QUERY_VAR ) ? array() : $posts;
	}

	/**
	 * The empty main query of the page is not a 404.
	 *
	 * @param mixed    $handled Short-circuit value.
	 * @param WP_Query $query   Main query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( self::QUERY_VAR ) ? true : $handled;
	}

	/** Redirect variants of the path to the canonical one and build the page. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		$page = self::current_page();
		$path = self::path( $page );
		if ( self::request_path() !== $path ) {
			// Campaign tags (utm, yclid, gclid) survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( $path . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		if ( 'patches' === $page ) {
			self::$body = HS_Expansions_Render::patches_page();
			status_header( 200 );
			return;
		}
		self::$body = 'seasons' === $page ? HS_Expansions_Render::seasons_page( self::tag_links() ) : HS_Expansions_Render::page( self::tag_links() );
		status_header( 200 );
	}

	/**
	 * Addresses of the site tags of the sets and their mini-sets or class sets that exist and have
	 * posts, by tag slug: one term query.
	 *
	 * @return array<string, string>
	 */
	public static function tag_links(): array {
		if ( null !== self::$links ) {
			return self::$links;
		}
		$slugs = self::tag_slugs();
		if ( array() === $slugs ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'               => 'post_tag',
				'slug'                   => $slugs,
				'hide_empty'             => true,
				'update_term_meta_cache' => false,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$links = array();
		foreach ( $terms as $term ) {
			$link = get_term_link( $term );
			if ( is_string( $link ) && '' !== $link ) {
				$links[ $term->slug ] = $link;
			}
		}
		self::$links = $links;
		return $links;
	}

	/**
	 * Tag slugs named by the sets, their extra sets and the seasons.
	 *
	 * @return list<string>
	 */
	public static function tag_slugs(): array {
		return array_keys( HS_Expansions_Band::tag_keys() );
	}

	/**
	 * Theme template of the page.
	 *
	 * @param string $template Template chosen by WordPress and the theme.
	 */
	public static function template( string $template ): string {
		return null !== self::$body && self::current() ? __DIR__ . '/template.php' : $template;
	}

	/** Markup built in prepare(), escaped while building. */
	public static function body(): string {
		return self::$body ?? '';
	}

	/** Forget the built page and its tag links (tests and long CLI runs). */
	public static function forget(): void {
		self::$body  = null;
		self::$links = null;
	}

	/** Scoped styles on the page only; only the archive has controls. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && is_singular() && has_shortcode( $post->post_content, 'hs_patch' ) ) {
				HS_Patch_Archive::assets();
			}
			return;
		}
		if ( 'patches' === self::current_page() ) {
			HS_Patch_Archive::assets( array( 'hs-expansions' ) );
		}
		$time = filemtime( __DIR__ . '/expansions.css' );
		wp_enqueue_style( 'hs-expansions', plugin_dir_url( __FILE__ ) . 'expansions.css', array(), self::VERSION . '.' . ( false === $time ? '0' : (string) $time ) );
	}

	/**
	 * Body class of the page.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public static function body_class( $classes ) {
		if ( is_array( $classes ) && self::current() ) {
			$classes   = array_values( array_diff( $classes, array( 'home', 'blog', 'error404' ) ) );
			$classes[] = 'hs-expansions-page';
			$classes[] = 'hs-expansions-page--' . self::current_page();
		}
		return $classes;
	}

	/**
	 * Native lazy loading for the page's images, whatever the site-wide WP Rocket mode.
	 *
	 * @param mixed $native Site-wide choice.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() || (bool) $native;
	}

	/**
	 * No WP Rocket above-the-fold image pass on the page.
	 *
	 * @param mixed $allowed Site-wide choice.
	 */
	public static function above_the_fold( $allowed ): bool {
		return ! self::current() && (bool) $allowed;
	}

	/**
	 * The page without WP Rocket's image preloads (its own preload has no data-rocket-preload
	 * mark and stays; font and style preloads stay too).
	 *
	 * @param mixed $html Page markup in WP Rocket's buffer.
	 * @return mixed
	 */
	public static function drop_rocket_preloads( $html ) {
		if ( ! is_string( $html ) || ! self::current() ) {
			return $html;
		}
		return preg_replace( '/<link(?=[^>]*\bdata-rocket-preload\b)(?=[^>]*\bas=["\']image["\'])[^>]*>\s*/i', '', $html ) ?? $html;
	}

	/** Preload of the page's header art, the largest image of the first screen. */
	public static function head(): void {
		$page = self::current_page();
		if ( 'patches' === $page && self::patch() ) {
			$cover = HS_Patch_Archive::current()['cover'][0];
			echo '<link rel="preload" as="image" href="' . esc_url( plugin_dir_url( __FILE__ ) . $cover ) . '" fetchpriority="high">' . "\n";
			return;
		}
		$art = '' === $page ? null : HS_Expansions_Render::band_art( $page );
		if ( null === $art ) {
			return;
		}
		echo '<link rel="preload" as="image" href="' . esc_url( $art['src'] ) . '" imagesrcset="' . esc_attr( $art['srcset'] ) . '" imagesizes="' . esc_attr( $art['sizes'] ) . '" fetchpriority="high">' . "\n";
	}

	/**
	 * Keep the page styles whole: hover and focus states use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-expansions/expansions.css';
		$exclusions[] = '/wp-content/mu-plugins/hs-expansions/patches.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * A set's tag was created or edited: its card may gain, lose or move its link.
	 *
	 * @param int $term_id Tag id.
	 */
	public static function tag_changed( $term_id ): void {
		$term = get_term( (int) $term_id, 'post_tag' );
		if ( $term instanceof WP_Term && in_array( $term->slug, self::tag_slugs(), true ) ) {
			self::purge();
		}
	}

	/**
	 * A tag is about to be edited: when it is a set's tag, note it, so a new slug still purges.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy of the term.
	 */
	public static function tag_editing( $term_id, $taxonomy = '' ): void {
		$term = 'post_tag' === $taxonomy ? get_term( (int) $term_id, 'post_tag' ) : null;
		if ( $term instanceof WP_Term && in_array( $term->slug, self::tag_slugs(), true ) ) {
			self::$editing[ (int) $term_id ] = true;
		}
	}

	/**
	 * A tag was edited: purge when it is a set's tag now or was one before the edit.
	 *
	 * @param int $term_id Tag id.
	 */
	public static function tag_edited( $term_id ): void {
		if ( isset( self::$editing[ (int) $term_id ] ) ) {
			unset( self::$editing[ (int) $term_id ] );
			self::purge();
			return;
		}
		self::tag_changed( $term_id );
	}

	/**
	 * A tag's post count changed (or the tag was edited): a set's card links only while its tag has posts.
	 *
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy of the term.
	 */
	public static function tag_counted( $tt_id, $taxonomy = '' ): void {
		if ( 'post_tag' !== $taxonomy ) {
			return;
		}
		$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, 'post_tag' );
		if ( $term instanceof WP_Term && in_array( $term->slug, self::tag_slugs(), true ) ) {
			self::purge();
		}
	}

	/**
	 * A set's tag was deleted: its card is no longer a link.
	 *
	 * @param int   $term_id      Tag id.
	 * @param int   $tt_id        Term taxonomy id.
	 * @param mixed $deleted_term Copy of the deleted tag.
	 */
	public static function tag_deleted( $term_id, $tt_id, $deleted_term ): void {
		unset( $term_id, $tt_id );
		if ( $deleted_term instanceof WP_Term && in_array( $deleted_term->slug, self::tag_slugs(), true ) ) {
			self::purge();
		}
	}

	/** Drop cached copies of both pages on the primary host and its mirror. */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$primary = defined( 'MANACOST_PRIMARY_HOST' ) ? (string) MANACOST_PRIMARY_HOST : 'hs-manacost.ru';
		$mirror  = defined( 'MANACOST_MIRROR_HOST' ) ? (string) MANACOST_MIRROR_HOST : 'hs-manacost.com';
		$ours    = in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( $primary, $mirror ), true );
		$urls    = array();
		foreach ( self::PATHS as $page => $path ) {
			$urls[] = self::url( $page );
			if ( $ours ) {
				$urls[] = 'https://' . $primary . $path;
				$urls[] = 'https://' . $mirror . $path;
			}
		}
		rocket_clean_files( array_values( array_unique( $urls ) ) );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against the strict route pattern and the canonical path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
