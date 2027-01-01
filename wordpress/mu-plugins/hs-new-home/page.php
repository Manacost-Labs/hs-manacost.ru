<?php
/**
 * Address, cache and assets of the new home page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';
require_once __DIR__ . '/../common-virtual-page/list-seo.php';
require_once __DIR__ . '/../common-static-assets/version.php';
require_once __DIR__ . '/labels.php';
require_once __DIR__ . '/posts.php';
require_once __DIR__ . '/today.php';
require_once __DIR__ . '/promo.php';
require_once __DIR__ . '/parts.php';
require_once __DIR__ . '/render.php';

/** The page lives at its own address, so shared caches never mix it with the present home page. */
final class HS_New_Home_Page {
	use HS_Virtual_Page_Route;
	use HS_Virtual_List_Seo;

	public const PATH           = '/glavnaya/';
	public const QUERY_VAR      = 'hs_new_home';
	public const DISABLE_OPTION = 'hs_new_home_disabled';
	public const CRON           = 'hs_new_home_refresh';

	private const VERSION = '1.0.0';

	/**
	 * Escaped page content.
	 *
	 * @var string
	 */
	private static string $content = '';

	/** Register the virtual page and its hourly refresh. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_filter( 'template_include', static fn( string $file ): string => self::current() ? __DIR__ . '/template.php' : $file, 100 );
		add_action( self::CRON, array( self::class, 'purge' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
		foreach ( array( 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets', 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( self::class, 'exclude' ) );
		}
	}

	/** Operational switch. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLE_OPTION );
	}

	/** Statistics, events and the date change without a new post: the cached page is renewed every hour. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) && ! self::disabled() ) {
			wp_schedule_event( time(), 'hourly', self::CRON );
		}
	}

	/** Every page carries the menu switch, so turning the page on or off clears the whole page cache. */
	public static function switched(): void {
		if ( self::disabled() ) {
			wp_clear_scheduled_hook( self::CRON );
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		// The regional edges drop pages only in a full purge; this one is deferred, never lost, when another just ran.
		if ( class_exists( 'Manacost_Cache_Purge' ) ) {
			Manacost_Cache_Purge::purge_after_ad_slots_change();
		}
	}

	/** Drop cached copies of the page on both hosts. */
	public static function purge(): void {
		if ( class_exists( 'HS_Archetypes_Page' ) ) {
			HS_Archetypes_Page::purge( array( self::PATH ) );
		}
	}

	/** Build before wp_head so the first cover can be announced early. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		// The present home page stays the one in search until the owner chooses between them.
		self::list_meta(
			'Hearthstone: колоды, гайды и новости | Манакост',
			'Свежие гайды, колоды дня, мета и новости Hearthstone на новой главной странице Манакоста.',
			'https://hs-manacost.ru' . self::PATH,
			self::asset( 'img/addon.webp' ),
			true,
			array( 800, 400 )
		);
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );
		self::$content = HS_New_Home_Render::page();
		status_header( 200 );
	}

	/** Styles and behaviour of this page only. */
	public static function enqueue(): void {
		wp_enqueue_style( 'hs-new-home', self::asset( 'home.css' ), array(), hs_static_asset_version( __DIR__ . '/home.css', self::VERSION ) );
		wp_enqueue_script(
			'hs-new-home',
			self::asset( 'home.js' ),
			array(),
			hs_static_asset_version( __DIR__ . '/home.js', self::VERSION ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Address of a bundled file.
	 *
	 * @param string $file Path inside the module.
	 */
	public static function asset( string $file ): string {
		return plugin_dir_url( __FILE__ ) . $file;
	}

	/** Escaped page content. */
	public static function body(): string {
		return self::$content;
	}

	/**
	 * Keep the stylesheet whole and the script immediate on the first tap.
	 *
	 * @param mixed $rules Optimizer rules.
	 * @return mixed
	 */
	public static function exclude( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = '/hs-new-home/';
		}
		return $rules;
	}
}
