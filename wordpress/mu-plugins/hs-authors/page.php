<?php
/**
 * Virtual page «Авторы Манакоста».
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';
require_once __DIR__ . '/../common-virtual-page/full-width-assets.php';

/** Route, assets and cache of /avtory/ inside Newspaper. */
final class HS_Authors_Page {

	use HS_Virtual_Page_Route;

	public const PATH           = '/avtory/';
	public const DISABLE_OPTION = 'hs_authors_disabled';
	public const QUERY_VAR      = 'hs_authors';

	/**
	 * Escaped page HTML.
	 *
	 * @var string|null
	 */
	private static ?string $body = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		// After Newspaper's tagdiv_pre_handle_404 (10).
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		// Before SEO plugins print their head (IndexPilot hooks template_redirect at 10).
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		// After tdc_template_include (99), like the other virtual pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_asset' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_asset' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ), 10, 0 );
		}
	}

	/** Whether the page is switched off without a deploy. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/** Build before wp_head: metadata depends on the authors. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		$view       = HS_Authors_Data::get();
		self::$body = HS_Authors_Render::page( $view );
		HS_Authors_Seo::register( $view );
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

	/** Shared controls and the layout of the cards. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		HS_Full_Width_Assets::dequeue_unused();
		HS_Category_Archive::enqueue_style();
		wp_enqueue_style( 'hs-authors', plugin_dir_url( __FILE__ ) . 'authors.css', array(), hs_static_asset_version( __DIR__ . '/authors.css', '1' ) );
		HS_Soft_Nav::enqueue_controls( 'hs-authors' );
	}

	/**
	 * Keep the page styles whole.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_asset( $exclusions ) {
		if ( is_array( $exclusions ) ) {
			$exclusions[] = '/wp-content/mu-plugins/hs-authors/';
		}
		return $exclusions;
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
			$classes[] = 'hs-authors-page';
		}
		return $classes;
	}

	/** Drop cached copies on the primary host and its mirror. */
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
