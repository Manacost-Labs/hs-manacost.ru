<?php
/**
 * Arena legendary groups: the public /arena/legendary-groups/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var before
 * the main query, so no 404, guessed redirect (/arena/ redirects to an old attachment) or
 * unrelated queried object leaks in.
 */
final class HS_Arena_Legendaries_Page {

	public const VERSION        = '1.1.0';
	public const PATH           = '/arena/legendary-groups/';
	public const DISABLE_OPTION = 'hs_arena_legendaries_disabled';

	private const QUERY_VAR = 'hs_arena_legendaries';

	/**
	 * Markup of the page, built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 10, 2 );
		// Canonical redirect before anything else runs; SEO plugins hook their head output on template_redirect.
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		// Cards open full size in the site lightbox, which loads on posts only by default.
		add_filter( 'hs_manacost_lightbox_should_enqueue', array( self::class, 'lightbox' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Filters must answer the first tap, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		// Card art keeps real addresses and the browser's lazy loading instead of WP Rocket's
		// data-lazy-src placeholders and noscript copies; no image waits for its lazy-load script.
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		// WP Rocket's measured above-the-fold pass took a faded group backdrop for the main image and
		// preloaded it first; the page marks its own: the heading art, preloaded in head(). The context
		// filter keeps WP Rocket's lazy-load exclusions and beacon off the page, but WP Rocket decides
		// whether to apply stored preloads when it boots, before the request is known, so the preload
		// it adds in its buffer (priority 17) is removed right after.
		add_filter( 'rocket_above_the_fold_optimization', array( self::class, 'above_the_fold' ) );
		add_filter( 'rocket_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_filter( 'rocket_performance_hints_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		// Switching the page off or on must not leave cached copies of the old state.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		HS_Arena_Legendaries_Seo::register();
	}

	/** Whether the page and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/**
	 * Whether a request path is the page (with or without the trailing slash).
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function matches( string $path ): bool {
		return 1 === preg_match( '#^/arena/legendary-groups/?$#D', $path );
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
		$stored     = HS_Arena_Legendaries_Sync::stored();
		self::$body = HS_Arena_Legendaries_Render::page( $stored['groups'], $stored['fetched_at'] );
		status_header( 200 );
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

	/** Forget the built page (tests and long CLI runs). */
	public static function forget(): void {
		self::$body = null;
	}

	/** Scoped styles and the filter script on the page only. */
	public static function enqueue(): void {
		if ( ! self::current() && ! self::on_hub() ) {
			return;
		}
		HS_Card_Tile::enqueue();
		wp_enqueue_style( 'hs-arena-tiles', plugin_dir_url( __FILE__ ) . 'tiles.css', array( HS_Card_Tile::HANDLE ), self::version( 'tiles.css' ) );
		if ( ! self::current() ) {
			return;
		}
		wp_enqueue_style( 'hs-arena-legendaries', plugin_dir_url( __FILE__ ) . 'legendaries.css', array(), self::version( 'legendaries.css' ) );
		wp_enqueue_script(
			'hs-arena-legendaries',
			plugin_dir_url( __FILE__ ) . 'legendaries.js',
			array(),
			self::version( 'legendaries.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Asset version that changes with the file.
	 *
	 * @param string $file File name in the plugin folder.
	 */
	private static function version( string $file ): string {
		$time = filemtime( __DIR__ . '/' . $file );
		return self::VERSION . '.' . ( false === $time ? '0' : (string) $time );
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
			$classes[] = 'hs-arena-legendaries-page';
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
	 * The page without WP Rocket's image preloads (its own preload of the heading art has no
	 * data-rocket-preload mark and stays; font and style preloads stay too).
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

	/**
	 * Heading art preload (the largest image of the first screen) and, without JavaScript, no
	 * filter controls that could not work.
	 */
	public static function head(): void {
		if ( ! self::current() ) {
			return;
		}
		$art = HS_Arena_Legendaries_Render::band_sources();
		if ( null !== $art ) {
			echo '<link rel="preload" as="image" href="' . esc_url( $art['small'] ) . '" imagesrcset="' . esc_attr( HS_Arena_Legendaries_Render::band_srcset( $art ) ) . '" imagesizes="' . esc_attr( HS_Arena_Legendaries_Render::BAND_SIZES ) . '" fetchpriority="high">' . "\n";
		}
		echo '<noscript><style>#hs-arena-legendaries [data-controls]{display:none!important}</style></noscript>' . "\n";
	}

	/**
	 * Early connection to the card art host.
	 *
	 * @param mixed  $urls     Hint URLs.
	 * @param string $relation Hint type.
	 * @return mixed
	 */
	public static function resource_hints( $urls, string $relation ) {
		if ( 'preconnect' === $relation && is_array( $urls ) && self::current() ) {
			$urls[] = HS_Arena_Legendaries_Render::ART_HOST;
		}
		return $urls;
	}

	/**
	 * Load the site lightbox on the page.
	 *
	 * @param mixed $enqueue Default decision.
	 */
	public static function lightbox( $enqueue ): bool {
		return (bool) $enqueue || self::current() || self::on_hub();
	}

	/** The overview uses the same tiles and lightbox when groups are enabled. */
	private static function on_hub(): bool {
		return class_exists( HS_Arena_Class_Tiers_Page::class ) && HS_Arena_Class_Tiers_Page::hub() && HS_Arena_Class_Tiers_Page::current() && ! self::disabled();
	}

	/**
	 * Keep the page styles whole: filtered-out groups and preview states use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-legendaries/legendaries.css';
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-legendaries/tiles.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Keep the filter script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-legendaries/legendaries.js';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Drop cached copies of the page on the primary host and its mirror, whichever of them the
	 * request or cron run that changed the data came through.
	 */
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
		// The Arena overview embeds these figures too. Keep staging invalidation local.
		foreach ( $urls as $url ) {
			$urls[] = substr( $url, 0, -strlen( self::PATH ) ) . '/arena/';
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
