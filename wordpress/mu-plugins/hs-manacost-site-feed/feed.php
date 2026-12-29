<?php
/**
 * Wiring of the «Лента сайта» page: template, assets and robots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the tagDiv layout of the feed page with the site feed template.
 */
final class HS_Site_Feed {

	public const VERSION = '1.0.0';

	/** Slug of the page that shows the feed. */
	public const PAGE_SLUG = 'lenta-sajta-hearthstone';

	/** Option that switches the page back to its tagDiv layout without a deploy. */
	public const DISABLE_OPTION = 'hs_site_feed_disabled';

	/** Sidebar widgets that repeat the feed (latest posts, VIP list, category menus). */
	private const DUPLICATE_WIDGETS = '/^(td_block_8_widget|nav_menu|td_block_popular_categories_widget)-/';

	/** Hook registration. */
	public static function register(): void {
		HS_Site_Feed_Query::register();
		add_filter( 'hs_vip_price_from', static fn(): int => HS_Site_Feed_Render::VIP_PRICE_FROM );
		add_action( 'template_redirect', array( self::class, 'metadata' ), 11 );
		add_action( 'template_redirect', array( self::class, 'redirect_paged' ) );
		add_filter( 'template_include', array( self::class, 'template' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ) );
		// The script and styles of in-place loaded rows must survive optimizer delay and unused-CSS removal.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
	}

	/** Whether the current request is the feed page with the new layout switched on. */
	public static function is_feed_page(): bool {
		return is_page( self::PAGE_SLUG ) && ! get_option( self::DISABLE_OPTION );
	}

	/** Only the main, unfiltered listing carries the search title. */
	public static function metadata(): void {
		if ( ! self::is_feed_page() || is_feed() || is_preview() || self::is_variant() ) {
			return;
		}
		foreach ( array( 'pre_get_document_title', 'wp_title', 'indexpilot_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn() => 'Новости и обновления Hearthstone — лента Манакост', 100000 );
		}
	}

	/**
	 * Parsed filter, class and page of the current request.
	 *
	 * @return array{tip: string, klass: string, rubrika: string, page: int}
	 */
	public static function request(): array {
		return HS_Site_Feed_Model::parse_request( wp_unslash( $_GET ), array_keys( HS_Site_Feed_Query::rubrics() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing arguments, validated against allowlists.
	}

	/** Core page URLs (/page/2/, /2/) of the feed answer with the same content; send them to ?str=N. */
	public static function redirect_paged(): void {
		if ( ! self::is_feed_page() ) {
			return;
		}
		$page = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
		if ( $page < 2 ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof WP_Post ) {
			wp_safe_redirect( HS_Site_Feed_Render::url( (string) get_permalink( $post ), HS_Site_Feed_Model::parse_request( array() ), min( $page, HS_Site_Feed_Model::MAX_PAGE ) ), 301 );
			exit;
		}
	}

	/**
	 * Use the feed template on the feed page.
	 *
	 * @param string $template Template chosen by WordPress.
	 */
	public static function template( string $template ): string {
		return self::is_feed_page() ? __DIR__ . '/hs-site-feed-page.php' : $template;
	}

	/** Scoped assets on the feed page only. */
	public static function enqueue(): void {
		if ( ! self::is_feed_page() ) {
			return;
		}
		$base = plugin_dir_url( __FILE__ );
		HS_Category_Archive::enqueue_style();
		if ( class_exists( 'HS_Article_Cards_Render' ) ) {
			HS_Article_Cards_Render::component_assets();
		}
		wp_enqueue_style( 'hs-site-feed', $base . 'feed.css', array(), self::asset_version( 'feed.css' ) );
		do_action( 'hs_enqueue_tool_controls', 'hs-site-feed' );
		wp_enqueue_script(
			'hs-site-feed',
			$base . 'feed.js',
			array(),
			self::asset_version( 'feed.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Asset version that changes with the file, so caches drop a hotfixed copy.
	 *
	 * @param string $file File name in the plugin folder.
	 */
	private static function asset_version( string $file ): string {
		$time = filemtime( __DIR__ . '/' . $file );
		return self::VERSION . '.' . ( false === $time ? '0' : (string) $time );
	}

	/**
	 * Keep the feed script out of optimizer delay.
	 *
	 * @param mixed $exclusions Existing optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		return self::exclude( $exclusions, 'feed.js' );
	}

	/**
	 * Keep the feed styles whole: rows loaded in place use selectors absent from the first HTML.
	 *
	 * @param mixed $exclusions Existing optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		return self::exclude( $exclusions, 'feed.css' );
	}

	/**
	 * Add one plugin asset to an optimizer exclusion list.
	 *
	 * @param mixed  $exclusions Existing optimizer rules.
	 * @param string $asset File name in the plugin folder.
	 * @return mixed
	 */
	private static function exclude( $exclusions, string $asset ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-manacost-site-feed/' . $asset;
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Body class for the feed page.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public static function body_class( array $classes ): array {
		if ( self::is_feed_page() ) {
			$classes[] = 'hs-site-feed-page';
		}
		return $classes;
	}

	/** Filtered and deeper pages repeat the base page: keep them out of the index, follow their links. */
	public static function is_variant(): bool {
		if ( ! self::is_feed_page() ) {
			return false;
		}
		$request = self::request();
		return '' !== $request['tip'] || '' !== $request['rubrika'] || $request['page'] > 1;
	}

	/**
	 * WordPress core robots for filter and page variants.
	 *
	 * @param array<string, bool|string> $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public static function robots( array $robots ): array {
		if ( self::is_variant() ) {
			unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * Same rule for All in One SEO, which removes core wp_robots filters.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( is_array( $meta ) && self::is_variant() ) {
			$meta['noindex']  = 'noindex';
			$meta['nofollow'] = '';
		}
		return $meta;
	}

	/** Sidebar widgets of the page without the ones the feed already shows. */
	public static function sidebar(): string {
		$filter = static function ( $widgets ) {
			if ( is_array( $widgets ) && isset( $widgets['td-default'] ) && is_array( $widgets['td-default'] ) ) {
				$widgets['td-default'] = array_values( array_filter( $widgets['td-default'], static fn( $id ): bool => is_string( $id ) && ! preg_match( self::DUPLICATE_WIDGETS, $id ) ) );
			}
			return $widgets;
		};
		add_filter( 'sidebars_widgets', $filter );
		ob_start();
		dynamic_sidebar( 'td-default' );
		$html = (string) ob_get_clean();
		remove_filter( 'sidebars_widgets', $filter );
		return $html;
	}
}
