<?php
/**
 * Public cosmetics routes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/query.php';
require_once __DIR__ . '/render.php';

/** Resolve only the cosmetics namespace. */
final class HS_Cosmetics {
	use HS_Virtual_Page_Query;
	use HS_Cosmetics_Sync;

	private const QUERY_VAR = 'hs_cosmetics';

	/**
	 * Resolved request state.
	 *
	 * @var array<string,mixed>
	 */
	public static array $view = array();

	/** Register virtual pages and scheduled updates. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_filter( 'hs_class_hero_art', array( HS_Cosmetics_Data::class, 'class_art' ), 10, 3 );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'hs_cosmetics_sync', array( self::class, 'sync' ) );
		add_action( 'hs_cosmetics_translate', array( self::class, 'translate' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . 'hs_cosmetics_disabled', array( self::class, 'switched' ) );
		}
	}

	/** Shared with the site menu. */
	public static function disabled(): bool {
		return (bool) get_option( 'hs_cosmetics_disabled', false );
	}

	/**
	 * Reserve matching paths before WordPress looks for posts.
	 *
	 * @param mixed $vars WordPress query variables.
	 * @return mixed
	 */
	public static function request( $vars ) {
		$path = self::request_path();
		if ( ! preg_match( '#^/cosmetics(?:/|$)#i', $path ) ) {
			return $vars;
		}
		if ( self::disabled() || ! preg_match( '#^/cosmetics(?:/(heroes|coins|pets)(?:/([A-Za-z0-9_-]{1,100}))?)?/?$#iD', $path, $matches ) ) {
			return array( 'error' => '404' );
		}
		return array( self::QUERY_VAR => array( strtolower( $matches[1] ?? '' ), $matches[2] ?? '' ) );
	}

	/** Select data before IndexPilot starts. */
	public static function prepare(): void {
		global $wp_query;
		$route = get_query_var( self::QUERY_VAR );
		if ( ! is_array( $route ) ) {
			return;
		}
		list($kind, $id) = $route;
		$filters         = HS_Cosmetics_Data::filters( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$view            = HS_Cosmetics_Data::view( $kind, $id, $filters );
		remove_action( 'template_redirect', 'redirect_canonical' );
		if ( 404 === $view['status'] ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		if ( self::request_path() !== $view['path'] ) {
			wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', $filters ), $view['path'] ), 301, 'Manacost' );
			exit;
		}
		self::$view = $view;
		status_header( $view['status'] );
		if ( 503 === $view['status'] ) {
			nocache_headers();
			header( 'Retry-After: 300' );
		}
		add_filter( 'template_include', static fn(): string => __DIR__ . '/template.php', 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );
		add_filter( 'hs_manacost_lightbox_should_enqueue', '__return_true' );
		foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ) as $hook ) {
			add_filter( $hook, static fn( $rules ) => is_array( $rules ) ? array_merge( $rules, array( '/hs-cosmetics/' ) ) : $rules );
		}
		HS_Cosmetics_Seo::metadata();
	}

	/** Styles and enhancement for this section only. */
	public static function enqueue(): void {
		HS_Category_Archive::enqueue_style();
		wp_enqueue_style( 'hs-cosmetics', plugin_dir_url( __FILE__ ) . 'cosmetics.css', array(), (string) filemtime( __DIR__ . '/cosmetics.css' ) );
		do_action( 'hs_enqueue_tool_controls', 'hs-cosmetics' );
		wp_enqueue_script(
			'hs-cosmetics',
			plugin_dir_url( __FILE__ ) . 'cosmetics.js',
			HS_Soft_Nav::dependency(),
			(string) filemtime( __DIR__ . '/cosmetics.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		if ( defined( 'HS_SMART_TOOLTIP_VERSION' ) && defined( 'HS_SMART_TOOLTIP_FRONTEND_SCRIPT' ) ) {
			$assets = plugins_url( 'hs-tooltip/assets/' );
			wp_enqueue_style( 'hs-smart-tooltip', $assets . 'hs-tooltip.css', array(), HS_SMART_TOOLTIP_VERSION );
			wp_enqueue_script( 'hs-smart-tooltip', $assets . HS_SMART_TOOLTIP_FRONTEND_SCRIPT, array(), HS_SMART_TOOLTIP_VERSION, true );
		}
	}
}
