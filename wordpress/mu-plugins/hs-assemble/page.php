<?php
/**
 * Assemble: the public /standard/assemble/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var before
 * the main query, so no 404, guessed redirect or
 * unrelated queried object leaks in.
 */
final class HS_Assemble_Page {

	use HS_Virtual_Page_Route;

	public const VERSION        = '1.0.1';
	public const PATH           = '/standard/assemble/';
	public const DISABLE_OPTION = 'hs_assemble_disabled';

	private const QUERY_VAR = 'hs_assemble';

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
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		// Card portraits loads lazily through the browser, not WP Rocket's script.
		add_filter( 'rocket_use_native_lazyload_images', array( self::class, 'native_lazyload' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		// Selection controls must answer the first tap, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		// Switching the page off or on must not leave cached copies of the old state.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'purge' ) );
		}
		HS_Assemble_Seo::register();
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

	/** Public URL of the page. */
	public static function url(): string {
		return home_url( self::PATH );
	}

	/** Redirect variants of the path to the canonical one and build the page. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		self::$body = HS_Assemble_Render::page();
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

	/** Scoped styles and the selection script on the page only. */
	public static function enqueue(): void {
		if ( ! self::current() ) {
			return;
		}
		HS_Category_Archive::enqueue_style();
		wp_enqueue_style( 'hs-assemble', plugin_dir_url( __FILE__ ) . 'assemble.css', array(), self::version( 'assemble.css' ) );
		wp_enqueue_script(
			'hs-assemble',
			plugin_dir_url( __FILE__ ) . 'assemble.js',
			array(),
			self::version( 'assemble.js' ),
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
			$classes[] = 'hs-assemble-page';
		}
		return $classes;
	}

	/**
	 * Keep the page styles whole: selection states and comparisons use selectors absent from the first paint.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-assemble/assemble.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Keep the selection script out of optimizer delay.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-assemble/assemble.js';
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
		rocket_clean_files( array_values( array_unique( $urls ) ) );
	}
}
