<?php
/**
 * Arena card tier list: the public /arena/card-tier-list/ page and its class pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual pages without a WordPress post: the request is mapped to a private query var before the
 * main query, so no 404, guessed redirect or unrelated queried object leaks in.
 */
final class HS_Arena_Card_Tiers_Page {

	public const VERSION        = '1.0.1';
	public const PATH           = '/arena/card-tier-list/';
	public const DISABLE_OPTION = 'hs_arena_card_tiers_disabled';

	private const QUERY_VAR = 'hs_arena_card_tiers';
	private const ROUTE     = '#^/arena/card-tier-list(?:/([a-z-]{3,20}))?/?$#D';

	/**
	 * Markup of the page, built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * Filter state of the request, read once in prepare().
	 *
	 * @var array<string, string>|null
	 */
	private static $state = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		// After Newspaper's tagdiv_pre_handle_404 (10), which turns a path url_to_postid() resolves into a 404.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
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
		// Filters and sorting must answer the first tap, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		// WP Rocket decides on stored above-the-fold preloads when it boots; the page has no hero image
		// worth preloading, so its image preloads are removed from the buffer (priority 17 adds them).
		add_filter( 'rocket_above_the_fold_optimization', array( self::class, 'above_the_fold' ) );
		add_filter( 'rocket_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_filter( 'rocket_performance_hints_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
		HS_Arena_Card_Tiers_Seo::register();
	}

	/** Whether the pages and their import are switched off without a deploy. */
	public static function disabled(): bool {
		// Autoloaded options only: the switch is read on every request (job scheduling, site menu,
		// Arena hub) and must cost no query; switched() keeps it autoloaded.
		$options = wp_load_alloptions();
		return ! empty( $options[ self::DISABLE_OPTION ] );
	}

	/**
	 * The switch changed: keep it autoloaded, drop the booked job (the next request books it again
	 * when the pages are on) and the cached pages.
	 */
	public static function switched(): void {
		if ( false !== get_option( self::DISABLE_OPTION ) ) {
			wp_set_option_autoload( self::DISABLE_OPTION, true );
		}
		wp_clear_scheduled_hook( HS_Arena_Card_Tiers_Sync::HOOK );
		self::purge();
	}

	/**
	 * Page key of a request path: 'all' for the overview, a class slug, or null for other paths.
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function match( string $path ): ?string {
		if ( 1 !== preg_match( self::ROUTE, $path, $found ) ) {
			return null;
		}
		$key = $found[1] ?? '';
		if ( '' === $key ) {
			return 'all';
		}
		return isset( HS_Arena_Card_Tiers_Data::CLASSES[ $key ] ) ? $key : null;
	}

	/**
	 * Canonical path of a page.
	 *
	 * @param string $key 'all' or a class slug.
	 */
	public static function path( string $key ): string {
		return 'all' === $key ? self::PATH : self::PATH . $key . '/';
	}

	/**
	 * Public URL of a page.
	 *
	 * @param string $key 'all' or a class slug.
	 */
	public static function url( string $key = 'all' ): string {
		return home_url( self::path( $key ) );
	}

	/**
	 * Replace whatever the rewrite rules matched for the page paths.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		$path = self::request_path();
		// Other paths never read the switch: no extra option lookup on every page of the site.
		$key = str_starts_with( $path, '/arena/card-tier-list' ) ? self::match( $path ) : null;
		if ( null === $key || self::disabled() ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ] );
			}
			return $query_vars;
		}
		return array( self::QUERY_VAR => $key );
	}

	/** Page key of the main query, or '' when it is not one of these pages. */
	public static function key(): string {
		global $wp_query;
		if ( ! $wp_query instanceof WP_Query || ! $wp_query->is_main_query() || $wp_query->is_404() ) {
			return '';
		}
		$key = (string) $wp_query->get( self::QUERY_VAR );
		return '' !== $key && ( 'all' === $key || isset( HS_Arena_Card_Tiers_Data::CLASSES[ $key ] ) ) && ! self::disabled() ? $key : '';
	}

	/** Whether the main query is one of the pages. */
	public static function current(): bool {
		return '' !== self::key();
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
		if ( ! $query->get( self::QUERY_VAR ) ) {
			return $handled;
		}
		// Undo a theme that already flagged the request (Newspaper at priority 10).
		$query->is_404 = false;
		return true;
	}

	/** Redirect variants of the path to the canonical one and build the page. */
	public static function prepare(): void {
		$key = self::key();
		if ( '' === $key ) {
			return;
		}
		if ( self::request_path() !== self::path( $key ) ) {
			// Filters and campaign tags survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( self::path( $key ) . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		$stored     = HS_Arena_Card_Tiers_Sync::stored();
		self::$body = HS_Arena_Card_Tiers_Render::page( $key, $stored, self::state() );
		status_header( 200 );
	}

	/**
	 * Filter state from the query string, only known values (read-only GET filters, no nonce needed).
	 *
	 * @return array<string, string>
	 */
	public static function state(): array {
		if ( null === self::$state ) {
			$query       = array_map( static fn( $value ): string => is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '', $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only filters.
			self::$state = HS_Arena_Card_Tiers_Render::state( $query, self::key() );
		}
		return self::$state;
	}

	/**
	 * Theme template of the page.
	 *
	 * @param string $template Template chosen by WordPress and the theme.
	 */
	public static function template( string $template ): string {
		return null !== self::$body && self::current() ? __DIR__ . '/template.php' : $template;
	}

	/**
	 * Markup built in prepare(), escaped while building; switching slices swaps it in place (hs-soft-nav.php).
	 */
	public static function body(): string {
		$body = self::$body ?? '';
		return '' !== $body && class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::region( 'arena-card-tiers', $body ) : $body;
	}

	/** Forget the built page and the request state (tests and long CLI runs). */
	public static function forget(): void {
		self::$body  = null;
		self::$state = null;
	}

	/** Scoped styles and the filter script on the pages only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		HS_Card_Tile::enqueue();
		wp_enqueue_style( 'hs-arena-card-tiers', plugin_dir_url( __FILE__ ) . 'card-tiers.css', array(), self::version( 'card-tiers.css' ) );
		wp_enqueue_script(
			'hs-arena-card-tiers',
			plugin_dir_url( __FILE__ ) . 'card-tiers.js',
			class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::dependency() : array(),
			self::version( 'card-tiers.js' ),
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
			$classes[] = 'hs-arena-card-tiers-page';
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
	 * The page without WP Rocket's image preloads.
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

	/** Heading art preload (the largest image of the first screen); without JavaScript, the plain form button. */
	public static function head(): void {
		if ( self::current() ) {
			$art = HS_Arena_Card_Tiers_Render::band_sources();
			if ( null !== $art ) {
				echo '<link rel="preload" as="image" href="' . esc_url( $art['small'] ) . '" imagesrcset="' . esc_attr( HS_Arena_Card_Tiers_Render::band_srcset( $art ) ) . '" imagesizes="' . esc_attr( HS_Arena_Card_Tiers_Render::BAND_SIZES ) . '" fetchpriority="high">' . "\n";
			}
			echo '<noscript><style>#hs-arena-card-tiers [data-js]{display:none!important}#hs-arena-card-tiers [data-nojs]{display:inline-flex!important}</style></noscript>' . "\n";
		}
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
			$urls[] = HS_Arena_Card_Tiers_Render::ART_HOST;
		}
		return $urls;
	}

	/**
	 * Load the site lightbox on the page.
	 *
	 * @param mixed $enqueue Default decision.
	 */
	public static function lightbox( $enqueue ): bool {
		return (bool) $enqueue || self::current();
	}

	/**
	 * Keep the page styles whole: filtered states use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-card-tiers/card-tiers.css';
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
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-card-tiers/card-tiers.js';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * All page paths: the overview and every class page.
	 *
	 * @return list<string>
	 */
	public static function paths(): array {
		$paths = array( self::PATH );
		foreach ( array_keys( HS_Arena_Card_Tiers_Data::CLASSES ) as $key ) {
			$paths[] = self::path( $key );
		}
		return $paths;
	}

	/**
	 * Drop cached copies of the pages (and of the Arena overview, which shows the best cards) on the
	 * primary host and its mirror, whichever of them the request or cron run came through.
	 */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$hosts   = array( home_url() );
		$primary = defined( 'MANACOST_PRIMARY_HOST' ) ? (string) MANACOST_PRIMARY_HOST : 'hs-manacost.ru';
		$mirror  = defined( 'MANACOST_MIRROR_HOST' ) ? (string) MANACOST_MIRROR_HOST : 'hs-manacost.com';
		// Keep staging invalidation local.
		if ( in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( $primary, $mirror ), true ) ) {
			$hosts = array( 'https://' . $primary, 'https://' . $mirror );
		}
		$urls = array();
		foreach ( $hosts as $host ) {
			foreach ( array_merge( self::paths(), array( '/arena/' ) ) as $path ) {
				$urls[] = untrailingslashit( $host ) . $path;
			}
		}
		rocket_clean_files( array_values( array_unique( $urls ) ) );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against the strict route pattern and the canonical paths.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
