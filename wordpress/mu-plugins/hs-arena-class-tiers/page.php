<?php
/**
 * Arena class tier list: the public /arena/class-tier-list/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var before
 * the main query, so no 404, guessed redirect (/arena/ redirects to an old attachment) or
 * unrelated queried object leaks in.
 */
final class HS_Arena_Class_Tiers_Page {

	public const VERSION        = '1.0.0';
	public const HUB_PATH       = '/arena/';
	public const PATH           = '/arena/class-tier-list/';
	public const DISABLE_OPTION = 'hs_arena_class_tiers_disabled';

	private const QUERY_VAR = 'hs_arena_class_tiers';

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
		// After Newspaper's tagdiv_pre_handle_404 (10): it answers false for any URL url_to_postid() resolves,
		// which turned the sibling virtual pages into 404s on production.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Canonical redirect before anything else runs; SEO plugins hook their head output on template_redirect.
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		// Deck cards on the overview open their sheet in the site lightbox, whatever other Arena pages do.
		add_filter( 'hs_manacost_lightbox_should_enqueue', array( self::class, 'lightbox' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		// Class art below the tier list loads lazily through the browser, not WP Rocket's script.
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Chart controls must answer the first tap, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		// Switching the page off or on must not leave cached copies of the old state.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		HS_Arena_Class_Tiers_Seo::register();
	}

	/**
	 * Native lazy loading for the images of the page, whatever the site-wide WP Rocket mode.
	 *
	 * @param mixed $native Site-wide choice.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() || (bool) $native;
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
		return 1 === preg_match( '#^/arena/class-tier-list/?$#D', $path );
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
		// The path first: other pages, wp-admin included, never read the switch (an option that usually does
		// not exist costs a query).
		$path = self::request_path();
		$hub  = self::HUB_PATH === $path || '/arena' === $path;
		if ( ( ! $hub && ! self::matches( $path ) ) || self::disabled() ) {
			if ( is_array( $query_vars ) ) {
				unset( $query_vars[ self::QUERY_VAR ] );
			}
			return $query_vars;
		}
		return array( self::QUERY_VAR => $hub ? 2 : 1 );
	}

	/** The two virtual pages share the private query variable and the theme frame. */
	public static function hub(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && 2 === $wp_query->get( self::QUERY_VAR );
	}

	/** URL for head tags, independent of the permanent link to the tier list. */
	public static function current_url(): string {
		return self::hub() ? home_url( self::HUB_PATH ) : self::url();
	}

	/** Whether the main query is the page. */
	public static function current(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404() && (bool) $wp_query->get( self::QUERY_VAR ) && ! self::disabled();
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
		$path = self::hub() ? self::HUB_PATH : self::PATH;
		if ( self::request_path() !== $path ) {
			// Campaign tags (utm, yclid, gclid) survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( $path . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		$stored = HS_Arena_Class_Tiers_Sync::stored();
		if ( self::hub() ) {
			require_once __DIR__ . '/hub.php';
			self::$body = HS_Arena_Hub::page( $stored );
		} else {
			self::$body = HS_Arena_Class_Tiers_Render::page( $stored );
		}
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

	/**
	 * Load the site lightbox on the overview.
	 *
	 * @param mixed $enqueue Default decision.
	 */
	public static function lightbox( $enqueue ): bool {
		return (bool) $enqueue || ( self::hub() && self::current() );
	}

	/** Scoped styles and the chart script on the page only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		$asset  = self::hub() ? 'hub' : 'tiers';
		$handle = self::hub() ? 'hs-arena-hub' : 'hs-arena-class-tiers';
		$base   = plugin_dir_url( __FILE__ ) . $asset;
		if ( self::hub() ) {
			foreach ( array( 'decks', 'groups' ) as $module ) {
				wp_enqueue_script(
					'hs-arena-hub-' . $module,
					$base . '-' . $module . '.js',
					array( $handle ),
					self::version( 'hub-' . $module . '.js' ),
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
		}
		wp_enqueue_style( $handle, $base . '.css', array(), self::version( $asset . '.css' ) );
		wp_enqueue_script(
			$handle,
			$base . '.js',
			array(),
			self::version( $asset . '.js' ),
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
			$classes[] = self::hub() ? 'hs-arena-hub-page' : 'hs-arena-class-tiers-page';
		}
		return $classes;
	}

	/**
	 * Keep the page styles whole: chart states and sorted tables use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/tiers.css';
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/hub.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Keep the chart script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/tiers.js';
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/hub.js';
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/hub-decks.js';
		$exclusions[] = '/wp-content/mu-plugins/hs-arena-class-tiers/hub-groups.js';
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
