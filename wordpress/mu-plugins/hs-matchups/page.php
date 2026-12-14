<?php
/**
 * Virtual routes for /matchups/ and /matchups/wild/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Virtual Standard and Wild pages inside Newspaper. */
final class HS_Matchups_Page {
	public const BASE           = '/matchups/';
	public const DISABLE_OPTION = 'hs_matchups_disabled';
	private const QUERY_VAR     = 'hs_matchups';
	private const DEFAULTS      = array(
		'rank'      => 'legend',
		'period'    => 'patch',
		'min_games' => '100',
		'deck'      => '',
		'group'     => '1',
		'row_group' => '1',
	);

	/**
	 * Prepared once for the head and the body.
	 *
	 * @var array<string,mixed>
	 */
	private static array $view = array();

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
		// including old attachments with the same slug.
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Before SEO plugins print their head (IndexPilot hooks template_redirect at 10).
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the other virtual pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		HS_Matchups_Seo::register();
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		// Keyboard navigation and the filters must answer the first tap.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
	}

	/** Whether the section and its import are switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/** Purge only these routes and stop the job immediately on disable. */
	public static function switched(): void {
		if ( self::disabled() ) {
			wp_clear_scheduled_hook( HS_Matchups_Sync::HOOK );
		}
		self::purge();
	}

	/**
	 * Native lazy loading on this route.
	 *
	 * @param mixed $native Site setting.
	 */
	public static function native_lazyload( $native ): bool {
		return self::current() || (bool) $native;
	}

	/**
	 * Public path.
	 *
	 * @param string $format Format.
	 */
	public static function path( string $format ): string {
		return 'wild' === $format ? self::BASE . 'wild/' : self::BASE;
	}

	/**
	 * Only non-default query values appear in links.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Selection.
	 */
	public static function url( string $format, array $args = array() ): string {
		return add_query_arg( array_diff_assoc( $args, self::DEFAULTS ), home_url( self::path( $format ) ) );
	}

	/**
	 * Match only the two routes, before consulting options.
	 *
	 * @param mixed $vars Parsed request.
	 * @return mixed
	 */
	public static function request( $vars ) {
		$path = strtolower( self::request_path() );
		if ( '/matchups' !== $path && ! str_starts_with( $path, self::BASE ) ) {
			return $vars;
		}
		if ( ! preg_match( '#^/matchups(?:/(wild))?/?$#D', $path, $match ) || self::disabled() ) {
			return array( 'error' => '404' );
		}
		return array( self::QUERY_VAR => $match[1] ?? 'standard' );
	}

	/** Is this the main query for a matrix? */
	public static function current(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404()
			&& in_array( $wp_query->get( self::QUERY_VAR ), array( 'standard', 'wild' ), true );
	}

	/** Current route format. */
	public static function format(): string {
		global $wp_query;
		return 'wild' === $wp_query->get( self::QUERY_VAR ) ? 'wild' : 'standard';
	}

	/**
	 * Filter allowlists. Wild has no diamond dataset.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $input Query.
	 * @return array<string,string>
	 */
	public static function selection( string $format, array $input ): array {
		$args = self::DEFAULTS;
		foreach ( array(
			'rank'      => HS_Matchups_Data::RANKS,
			'period'    => HS_Matchups_Data::PERIODS,
			'min_games' => HS_Matchups_Data::MINIMUMS,
		) as $key => $allowed ) {
			if ( is_string( $input[ $key ] ?? null ) && isset( $allowed[ $input[ $key ] ] ) ) {
				$args[ $key ] = $input[ $key ];
			}
		}
		if ( 'wild' === $format ) {
			$args['rank'] = 'legend';
		}
		if ( is_string( $input['deck'] ?? null ) && HS_Archetypes_Data::valid_slug( $input['deck'] ) ) {
			$args['deck'] = $input['deck'];
		}
		foreach ( array( 'group', 'row_group' ) as $key ) {
			if ( is_string( $input[ $key ] ?? null ) && preg_match( '/^[1-9][0-9]?$/D', $input[ $key ] ) ) {
				$args[ $key ] = $input[ $key ];
			}
		}
		return $args;
	}

	/**
	 * Current data for SEO.
	 *
	 * @return array<string,mixed>
	 */
	public static function view(): array {
		return self::$view;
	}

	/**
	 * The pages are neither home, archive nor 404.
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
	 * No database query for the pages.
	 *
	 * @param mixed    $posts Short-circuit value.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function posts_pre_query( $posts, WP_Query $query ) {
		return $query->is_main_query() && $query->get( self::QUERY_VAR ) ? array() : $posts;
	}

	/**
	 * The empty main query of the pages is not a 404.
	 *
	 * @param mixed    $handled Short-circuit value.
	 * @param WP_Query $query   Main query.
	 * @return mixed
	 */
	public static function pre_handle_404( $handled, WP_Query $query ) {
		return $query->get( self::QUERY_VAR ) ? true : $handled;
	}

	/** Select the snapshot before SEO plugins build their metadata. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		$format = self::format();
		$args   = self::selection( $format, wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters validated against allowlists.
		if ( self::request_path() !== self::path( $format ) ) {
			wp_safe_redirect( wp_make_link_relative( self::url( $format, $args ) ), 301, 'Manacost' );
			exit;
		}
		self::$view = HS_Matchups_Data::view( $format, $args );
		self::$body = HS_Matchups_Render::page( $format, $args, self::$view );
		status_header( 200 );
	}

	/**
	 * Theme template of the pages.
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

	/** Scoped styles and the small table script on the pages only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		if ( class_exists( 'HS_Category_Archive' ) ) {
			HS_Category_Archive::enqueue_style();
		}
		wp_enqueue_style( 'hs-matchups', plugin_dir_url( __FILE__ ) . 'matchups.css', array(), self::version( 'matchups.css' ) );
		wp_enqueue_script(
			'hs-matchups',
			plugin_dir_url( __FILE__ ) . 'matchups.js',
			HS_Soft_Nav::dependency(),
			self::version( 'matchups.js' ),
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
		return ( false === $time ? '0' : (string) $time );
	}

	/**
	 * Keep the page styles whole and the table script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_asset( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-matchups/';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Body class of the pages.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public static function body_class( $classes ) {
		if ( is_array( $classes ) && self::current() ) {
			$classes   = array_values( array_diff( $classes, array( 'home', 'blog', 'error404' ) ) );
			$classes[] = 'hs-matchups-page';
		}
		return $classes;
	}

	/**
	 * Drop cached copies of the given paths on the primary host and its mirror.
	 */
	public static function purge(): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$urls   = array();
		$mirror = 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( array( self::BASE, self::path( 'wild' ) ) as $path ) {
			$urls[] = home_url( $path );
			if ( $mirror ) {
				$urls[] = 'https://hs-manacost.com' . $path;
			}
		}
		rocket_clean_files( $urls );
	}

	/** Normalized request path without the query string. */
	public static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only against strict route patterns.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
