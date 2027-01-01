<?php
/**
 * Arena legendary groups: the public /arena/legendary-groups/ page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';

/**
 * Virtual page without a WordPress post: the request is mapped to a private query var before
 * the main query, so no 404, guessed redirect (/arena/ redirects to an old attachment) or
 * unrelated queried object leaks in.
 */
final class HS_Arena_Legendaries_Page {

	use HS_Virtual_Page_Route;

	public const VERSION        = '1.2.0';
	public const PATH           = '/arena/legendary-groups/';
	public const DISABLE_OPTION = 'hs_arena_legendaries_disabled';

	public const QUERY_VAR = 'hs_arena_legendaries';

	/**
	 * Markup of the page, built in prepare() and printed by template.php.
	 *
	 * @var string|null
	 */
	private static $body = null;

	/**
	 * How many portions the list has, counted once a request.
	 *
	 * @var int|null
	 */
	private static $pages = null;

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
		// The optional Arena overview enqueues its own stylesheet at priority 10.
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 11 );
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
	 * Public URL of the page.
	 *
	 * @param int $page Portion of the list, from 1.
	 */
	public static function url( int $page = 1 ): string {
		return home_url( self::PATH ) . ( $page > 1 ? '?page=' . $page : '' );
	}

	/** Portion of the list the address asks for; anything the list does not have is the first one. */
	public static function number(): int {
		$page = filter_var( wp_unslash( $_GET['page'] ?? '' ), FILTER_VALIDATE_INT ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only number of a public list, validated here.
		return is_int( $page ) && $page > 1 && $page <= self::pages() ? $page : 1;
	}

	/** How many portions the list has. */
	public static function pages(): int {
		self::$pages ??= max( 1, (int) ceil( count( HS_Arena_Legendaries_Sync::stored()['groups'] ) / HS_Arena_Legendaries_Render::PORTION ) );
		return self::$pages;
	}

	/** Redirect variants of the path to the canonical one and build the page. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		$stored     = HS_Arena_Legendaries_Sync::stored();
		self::$body = HS_Arena_Legendaries_Render::page( $stored['groups'], $stored['fetched_at'], self::number() );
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
		self::$body  = null;
		self::$pages = null;
	}

	/** The overview shares the group tiles, but not the standalone filter controls. */
	public static function enqueue(): void {
		$current = self::current();
		if ( ! $current && ( ! wp_style_is( 'hs-arena-hub', 'enqueued' ) || self::disabled() ) ) {
			return;
		}
		HS_Card_Tile::enqueue();
		wp_enqueue_style( 'hs-arena-tiles', plugin_dir_url( __FILE__ ) . 'tiles.css', array( HS_Card_Tile::HANDLE ), self::version( 'tiles.css' ) );
		if ( ! $current ) {
			return;
		}
		HS_Section_Masthead::enqueue_style();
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
		echo HS_Section_Masthead::preload( HS_Section_Masthead::head_images( 'arena-legendaries' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared renderer.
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
		return (bool) $enqueue || self::current();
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
}
