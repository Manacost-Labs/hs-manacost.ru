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

	public const VERSION        = '1.0.0';
	public const PATH           = '/expansions/';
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
		// Mini-cards link «all cards» posts. wp_after_insert_post fires for inserts, updates, trash and
		// scheduled publishing (wp_publish_post), with the post before the change; deleted_post after a delete.
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 10, 4 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		HS_Expansions_Seo::register();
	}

	/** Whether the page is switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Whether a request path is the page (with or without the trailing slash).
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function matches( string $path ): bool {
		return 1 === preg_match( '#^/expansions/?$#D', $path );
	}

	/** Public URL of the page. */
	public static function url(): string {
		return home_url( self::PATH );
	}

	/**
	 * Replace whatever the rewrite rules matched for the page path.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		if ( self::disabled() || ! self::matches( self::request_path() ) ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ] );
			}
			return $query_vars;
		}
		return array( self::QUERY_VAR => 1 );
	}

	/** Whether the main query is the page. */
	public static function current(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404() && ! self::disabled() && (bool) $wp_query->get( self::QUERY_VAR );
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
		if ( self::request_path() !== self::PATH ) {
			// Campaign tags (utm, yclid, gclid) survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( self::PATH . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		self::$body = HS_Expansions_Render::page( self::tag_links(), self::post_links() );
		status_header( 200 );
	}

	/**
	 * Addresses of the sets' site tags that exist and have posts, by tag slug: one term query.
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
	 * Addresses of the published «all cards» posts of the extra sets, by post slug: one query.
	 *
	 * @return array<string, string>
	 */
	public static function post_links(): array {
		$slugs = self::post_slugs();
		if ( array() === $slugs ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'post_name__in'          => $slugs,
				'numberposts'            => count( $slugs ),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'ignore_sticky_posts'    => true,
			)
		);
		$links = array();
		foreach ( $posts as $post ) {
			$link = (string) get_permalink( $post ); // false (no permalink) becomes no link.
			if ( '' !== $link ) {
				$links[ $post->post_name ] = $link;
			}
		}
		return $links;
	}

	/**
	 * Post slugs of the extra sets' «all cards» posts.
	 *
	 * @return list<string>
	 */
	public static function post_slugs(): array {
		$slugs = array();
		foreach ( HS_Expansions_Data::sets() as $set ) {
			if ( null !== $set['extra'] ) {
				$slugs[] = $set['extra']['post'];
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Tag slugs named by the sets.
	 *
	 * @return list<string>
	 */
	public static function tag_slugs(): array {
		return array_values( array_unique( array_filter( array_column( HS_Expansions_Data::sets(), 'tag' ) ) ) );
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

	/** Scoped styles on the page only; the page needs no script. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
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

	/** Preload of the newest set's art, the largest image of the first screen. */
	public static function head(): void {
		if ( ! self::current() ) {
			return;
		}
		echo '<link rel="preload" as="image" href="' . esc_url( HS_Expansions_Render::lead_art()['url'] ) . '" fetchpriority="high">' . "\n";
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

	/**
	 * A post was inserted, updated, trashed or published on schedule: when it is (or was, before a
	 * rename) an extra set's «all cards» post, its mini-card may gain, lose or change its link.
	 *
	 * @param int   $post_id     Post id.
	 * @param mixed $post        Post after the change.
	 * @param bool  $update      Whether an existing post was updated.
	 * @param mixed $post_before Post before the change, null for a new post.
	 */
	public static function post_saved( $post_id, $post, $update = false, $post_before = null ): void {
		unset( $post_id, $update );
		$slugs = self::post_slugs();
		foreach ( array( $post, $post_before ) as $one ) {
			if ( $one instanceof WP_Post && 'post' === $one->post_type && in_array( $one->post_name, $slugs, true ) ) {
				self::purge();
				return;
			}
		}
	}

	/**
	 * An extra set's «all cards» post was deleted.
	 *
	 * @param int   $post_id Post id.
	 * @param mixed $post    Deleted post.
	 */
	public static function post_deleted( $post_id, $post = null ): void {
		self::post_saved( $post_id, $post );
	}

	/** Drop cached copies of the page on the primary host and its mirror. */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls    = array( self::url() );
		$primary = defined( 'MANACOST_PRIMARY_HOST' ) ? (string) MANACOST_PRIMARY_HOST : 'hs-manacost.ru';
		$mirror  = defined( 'MANACOST_MIRROR_HOST' ) ? (string) MANACOST_MIRROR_HOST : 'hs-manacost.com';
		if ( in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( $primary, $mirror ), true ) ) {
			$urls[] = 'https://' . $primary . self::PATH;
			$urls[] = 'https://' . $mirror . self::PATH;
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
