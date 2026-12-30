<?php
/**
 * Virtual leaderboard route.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';

/** Virtual leaderboards inside Newspaper. */
final class HS_Leaderboards_Page {

	use HS_Virtual_Page_Route;

	public const PATH           = '/leaderboards/';
	public const DISABLE_OPTION = 'hs_leaderboards_disabled';
	public const QUERY_VAR      = 'hs_leaderboards';

	/**
	 * Escaped page HTML.
	 *
	 * @var string|null
	 */
	private static ?string $body = null;

	/**
	 * Current board.
	 *
	 * @var array<string,mixed>
	 */
	public static array $view = array();

	/**
	 * Whether the leaders of all regions are shown side by side.
	 *
	 * @var bool
	 */
	public static bool $overview = false;

	/**
	 * Nickname on the page of one player, or an empty string.
	 *
	 * @var string
	 */
	public static string $player = '';

	/**
	 * Whether the decks of the leaders are shown instead of the table.
	 *
	 * @var bool
	 */
	public static bool $decks = false;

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
		HS_Leaderboards_Seo::register();
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		// Keyboard navigation and the filters must answer the first tap.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_asset' ) );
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
			wp_clear_scheduled_hook( HS_Leaderboards_Sync::HOOK );
		}
		self::purge();
		do_action( 'hs_leaderboards_places_changed' );
	}

	/** Resolve the requested board without contacting a remote service. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		$input          = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public filters.
		$args           = HS_Leaderboards_Data::selection( $input );
		self::$player   = (string) $args['player'];
		self::$overview = HS_Leaderboards_Data::overview( $input );
		self::$decks    = '' === self::$player && '' !== $args['view'];
		self::$view     = HS_Leaderboards_Data::local( $args );
		self::$body     = HS_Leaderboards_Render::page( $args, self::$view );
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
		wp_enqueue_style( 'hs-leaderboards', plugin_dir_url( __FILE__ ) . 'leaderboards.css', array(), hs_static_asset_version( __DIR__ . '/leaderboards.css', '1' ) );
		if ( '' !== self::$player || self::$decks ) {
			HS_Card_Tile::enqueue();
			wp_enqueue_style( 'hs-leaderboards-player', plugin_dir_url( __FILE__ ) . 'player.css', array( 'hs-leaderboards' ), hs_static_asset_version( __DIR__ . '/player.css', '1' ) );
		}
		HS_Soft_Nav::enqueue_controls( 'hs-leaderboards' );
		wp_enqueue_script(
			'hs-leaderboards',
			plugin_dir_url( __FILE__ ) . 'leaderboards.js',
			HS_Soft_Nav::dependency(),
			hs_static_asset_version( __DIR__ . '/leaderboards.js', '1' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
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
		$exclusions[] = '/wp-content/mu-plugins/hs-leaderboards/';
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
			$classes[] = 'hs-leaderboards-page';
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
		$urls = array( home_url( self::PATH ) );
		if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			$urls[] = 'https://hs-manacost.com' . self::PATH;
		}
		rocket_clean_files( $urls );
	}
}
