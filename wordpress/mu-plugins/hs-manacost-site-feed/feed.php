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
		add_filter( 'template_include', array( self::class, 'template' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ) );
	}

	/** Whether the current request is the feed page with the new layout switched on. */
	public static function is_feed_page(): bool {
		return ! get_option( self::DISABLE_OPTION ) && is_page( self::PAGE_SLUG );
	}

	/** Parsed filter, class and page of the current request. */
	public static function request(): array {
		return HS_Site_Feed_Model::parse_request( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing arguments, validated against allowlists.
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
		wp_enqueue_style( 'hs-site-feed', $base . 'feed.css', array(), self::VERSION );
		wp_enqueue_script(
			'hs-site-feed',
			$base . 'feed.js',
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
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
		return '' !== $request['tip'] || $request['page'] > 1;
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
