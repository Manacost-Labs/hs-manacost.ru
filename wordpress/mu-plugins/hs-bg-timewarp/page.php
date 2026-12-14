<?php
/**
 * Battlegrounds timewarp: the public /battleground/timewarp/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Virtual page without a WordPress post, routed like /battleground/games/: the request is mapped to a
 * private query var before the main query, so no 404, guessed redirect or queried object leaks in.
 */
final class HS_BG_Timewarp_Page {

	public const VERSION        = '1.0.0';
	public const PATH           = '/battleground/timewarp/';
	public const DISABLE_OPTION = 'hs_bg_timewarp_disabled';

	private const QUERY_VAR = 'hs_bg_timewarp';

	/**
	 * Markup built in prepare() and printed by template.php.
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
		// such as an attachment slugged like the page.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Before SEO plugins print their head (IndexPilot hooks it on template_redirect, priority 10).
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the other virtual pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'dequeue_unused' ), 999 );
		// The 3 KB Belwe subset renders the group headings: preload it so it arrives before first paint.
		add_action( 'wp_head', array( self::class, 'preload' ), 2 );
		HS_BG_Timewarp_Seo::register();
		// Tiles open the full card in the site lightbox.
		add_filter( 'hs_manacost_lightbox_should_enqueue', static fn( $enqueue ): bool => (bool) $enqueue || self::current() );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		// Filters must answer the first click, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		// Card art below the fold keeps the browser's own lazy loading: WP Rocket's script
		// lazy-load starts too late, and its exclusions would strip loading="lazy".
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
	}

	/**
	 * Native lazy loading for images on the page, whatever the site-wide WP Rocket mode.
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
	 * Whether a request path is the page.
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function matches( string $path ): bool {
		return 1 === preg_match( '#^/battleground/timewarp/?$#D', $path );
	}

	/**
	 * Public URL of the page for a slice; the default slice has no query string.
	 *
	 * @param string $mmr    Public MMR value.
	 * @param string $period Public period value.
	 */
	public static function url( string $mmr = HS_BG_Timewarp_Data::DEFAULT_MMR, string $period = HS_BG_Timewarp_Data::DEFAULT_PERIOD ): string {
		$args = array();
		if ( HS_BG_Timewarp_Data::DEFAULT_MMR !== $mmr ) {
			$args['mmr'] = $mmr;
		}
		if ( HS_BG_Timewarp_Data::DEFAULT_PERIOD !== $period ) {
			$args['period'] = $period;
		}
		$url = home_url( self::PATH );
		return array() === $args ? $url : add_query_arg( $args, $url );
	}

	/**
	 * Slice chosen by the query string; unknown values fall back to the defaults.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 * @return array{mmr: string, period: string}
	 */
	public static function selection( array $query ): array {
		$mmr    = is_string( $query['mmr'] ?? null ) ? $query['mmr'] : '';
		$period = is_string( $query['period'] ?? null ) ? $query['period'] : '';
		return array(
			'mmr'    => isset( HS_BG_Timewarp_Data::MMR[ $mmr ] ) ? $mmr : HS_BG_Timewarp_Data::DEFAULT_MMR,
			'period' => isset( HS_BG_Timewarp_Data::PERIODS[ $period ] ) ? $period : HS_BG_Timewarp_Data::DEFAULT_PERIOD,
		);
	}

	/**
	 * Slice of the current request.
	 *
	 * @return array{mmr: string, period: string}
	 */
	public static function current_selection(): array {
		return self::selection( self::current() ? wp_unslash( $_GET ) : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing arguments, validated against allowlists.
	}

	/** Whether the current request shows the default slice. */
	public static function is_default(): bool {
		$selection = self::current_selection();
		return HS_BG_Timewarp_Data::DEFAULT_MMR === $selection['mmr'] && HS_BG_Timewarp_Data::DEFAULT_PERIOD === $selection['period'];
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
	 * No database query for the page.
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

	/** Build the page; the path without the trailing slash redirects to the canonical one. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		if ( self::request_path() !== self::PATH ) {
			// Slice and campaign arguments survive the redirect.
			$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through unchanged to a same-site relative redirect.
			wp_safe_redirect( self::PATH . ( '' === $query ? '' : '?' . $query ), 301 );
			exit;
		}
		$selection  = self::current_selection();
		$snapshot   = HS_BG_Timewarp_Data::snapshot();
		$slice      = HS_BG_Timewarp_Data::slice( $selection['mmr'], $selection['period'] );
		$available  = array_keys( $snapshot['slices'] );
		self::$body = HS_BG_Timewarp_Render::page( $slice, $selection, $available );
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

	/**
	 * Markup built in prepare(), escaped while building; switching slices swaps it in place (hs-soft-nav.php).
	 */
	public static function body(): string {
		$body = self::$body ?? '';
		return '' !== $body && class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::region( 'bg-timewarp', $body ) : $body;
	}

	/** Forget the built page and cached snapshot (tests and long CLI runs). */
	public static function forget(): void {
		self::$body = null;
		HS_BG_Timewarp_Data::forget();
	}

	/** Preload the Belwe title font subset so headings paint without a late font swap. */
	public static function preload(): void {
		if ( ! self::current() ) {
			return;
		}
		printf(
			'<link rel="preload" as="font" type="font/woff2" href="%s" crossorigin>' . "\n",
			esc_url( self::asset( 'belwe-subset.woff2' ) )
		);
	}

	/** Drop third-party styles and scripts that this full-width virtual page never renders. */
	public static function dequeue_unused(): void {
		if ( ! self::current() ) {
			return;
		}
		foreach ( array( 'dlm-frontend', 'khs-poll-style', 'manacost-smart-sidebar' ) as $style ) {
			wp_dequeue_style( $style );
		}
		foreach ( array( 'dlm-xhr', 'khs-poll-script', 'manacost-smart-sidebar', 'tdSmartSidebar' ) as $script ) {
			wp_dequeue_script( $script );
		}
	}

	/** Scoped styles and the filter script on the page only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		HS_Category_Archive::enqueue_style();
		wp_enqueue_style( 'hs-bg-timewarp', plugin_dir_url( __FILE__ ) . 'timewarp.css', array(), self::version( 'timewarp.css' ) );
		wp_enqueue_script(
			'hs-bg-timewarp',
			plugin_dir_url( __FILE__ ) . 'timewarp.js',
			class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::dependency() : array(),
			self::version( 'timewarp.js' ),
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
	 * Public URL of a bundled in-game icon.
	 *
	 * @param string $file File name in the assets folder.
	 */
	public static function asset( string $file ): string {
		return plugin_dir_url( __FILE__ ) . 'assets/' . $file;
	}

	/**
	 * Keep the page styles whole (hidden views use selectors absent from the first paint)
	 * and the filter script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_asset( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-bg-timewarp/';
		return array_values( array_unique( $exclusions ) );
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
			$urls[] = 'https://art.hearthstonejson.com';
		}
		return $urls;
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
			$classes[] = 'hs-bg-timewarp-page';
		}
		return $classes;
	}

	/** Drop cached copies of the page after an import, on the primary host and its mirror. */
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
