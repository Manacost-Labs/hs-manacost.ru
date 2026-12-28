<?php
/**
 * Plugin Name: Manacost Boosty Promo
 * Description: Renders the managed Boosty banner on the homepage, plus footer support links.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the managed support promotion and footer help links update-safe.
 */
final class Manacost_Boosty_Promo {
	private const BOOSTY_URL            = 'https://boosty.to/kolodahearthstone';
	private const LEGACY_SIDEBAR_WIDGET = 37;
	private const LEGACY_SIDEBAR_IMAGE  = '/wp-content/uploads/2026/01/64b4112a-4bbb-4093-a12a-1f92b1b1defc.jpg';
	private const LEGACY_SIDEBAR_URL    = 'https://web.tribute.tg/s/xz9';

	/**
	 * Registers public WordPress extension points.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_styles' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_cover_intent' ) );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'append_footer_links' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( __CLASS__, 'replace_homepage_pricing_card' ), 10, 3 );
		add_filter( 'sidebars_widgets', array( __CLASS__, 'skip_sidebar_promo' ) );
		add_filter( 'style_loader_tag', array( __CLASS__, 'exclude_layout_styles_from_minification' ), 10, 4 );
		add_filter( 'perfmatters_minify_css_exclusions', array( __CLASS__, 'exclude_layout_styles_from_perfmatters' ) );
	}

	/**
	 * Loads the navigation and managed banner presentation on public pages.
	 *
	 * @return void
	 */
	public static function enqueue_styles(): void {
		if ( is_admin() ) {
			return;
		}

		/* Composer emits a font declaration after stylesheet assets. Keep navigation legible with a local system stack. */
		wp_enqueue_style(
			'manacost-site-navigation',
			plugin_dir_url( __FILE__ ) . 'manacost-site-navigation.css',
			array(),
			'1.7.0'
		);

		wp_enqueue_style(
			'manacost-boosty-promo',
			plugin_dir_url( __FILE__ ) . 'manacost-boosty-promo.css',
			array(),
			'1.3.2'
		);
	}

	/** Warms one public article cover on intent, without executing its document. */
	public static function enqueue_cover_intent(): void {
		if ( is_admin() || is_user_logged_in() || is_feed() || is_preview() || wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'MANACOST_COVER_INTENT_ENABLED' ) && ! MANACOST_COVER_INTENT_ENABLED ) ) {
			return;
		}

		wp_enqueue_script(
			'manacost-cover-intent',
			plugin_dir_url( __FILE__ ) . 'manacost-site-navigation.js',
			array(),
			'1.1.0',
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Keeps the tiny layout styles out of the long-lived combined CSS cache.
	 *
	 * These two assets are intentionally separate so an emergency layout fix is
	 * visible immediately after the stylesheet version changes.
	 *
	 * @param string $html   Generated stylesheet tag.
	 * @param string $handle Registered stylesheet handle.
	 * @param string $href   Stylesheet URL.
	 * @param string $media  Stylesheet media attribute.
	 * @return string
	 */
	public static function exclude_layout_styles_from_minification( string $html, string $handle, string $href, string $media ): string {
		unset( $href, $media );

		if ( ! in_array( $handle, array( 'manacost-site-navigation', 'manacost-boosty-promo' ), true ) ) {
			return $html;
		}

		return str_replace( '<link ', '<link data-no-minify="1" ', $html );
	}

	/**
	 * Prevents Perfmatters from replacing these versioned emergency layout files
	 * with a stale cache artifact.
	 *
	 * @param array<int,string> $exclusions Existing CSS source exclusions.
	 * @return array<int,string>
	 */
	public static function exclude_layout_styles_from_perfmatters( array $exclusions ): array {
		$exclusions[] = 'manacost-site-navigation.css';
		$exclusions[] = 'manacost-boosty-promo.css';

		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Adds requested links to the public footer location without mutating its menu data.
	 *
	 * @param string   $items Rendered menu items.
	 * @param stdClass $args  Menu render arguments.
	 * @return string
	 */
	public static function append_footer_links( string $items, stdClass $args ): string {
		if ( empty( $args->theme_location ) || 'footer-menu' !== $args->theme_location ) {
			return $items;
		}

		foreach ( self::footer_links() as $label => $url ) {
			$items .= sprintf(
				'<li class="menu-item manacost-footer-link"><a href="%1$s">%2$s</a></li>',
				esc_url( $url ),
				esc_html( $label )
			);
		}

		return $items;
	}

	/**
	 * Replaces only the managed homepage pricing card with the supplied Boosty banner.
	 *
	 * @param false|string        $output Short-circuit output from an earlier filter.
	 * @param string              $tag    Shortcode tag.
	 * @param array<string,mixed> $attr   Shortcode attributes.
	 * @return false|string
	 */
	public static function replace_homepage_pricing_card( $output, string $tag, array $attr ) {
		if ( false !== $output || ! is_front_page() || 'tdm_block_pricing' !== $tag ) {
			return $output;
		}

		if (
			! isset( $attr['button_url'], $attr['tds_pricing'] )
			|| self::BOOSTY_URL !== $attr['button_url']
			|| 'tds_pricing1' !== $attr['tds_pricing']
		) {
			return $output;
		}

		return self::render_homepage_banner();
	}

	/**
	 * Leave the stored sidebar promotion out: the VIP block of hs-sidebar took its place. An editor's own block in the
	 * same widget stays; only decks also drop a direct link to Boosty.
	 *
	 * The widget leaves the list, because tagDiv prints the wrapper of a core widget that `widget_display_callback` skips.
	 *
	 * @param mixed $sidebars Widgets by sidebar.
	 * @return mixed
	 */
	public static function skip_sidebar_promo( $sidebars ) {
		if ( ! is_array( $sidebars ) || is_admin() || ! did_action( 'wp' ) ) {
			return $sidebars;
		}

		$blocks  = get_option( 'widget_block' );
		$content = (string) ( is_array( $blocks ) ? $blocks[ self::LEGACY_SIDEBAR_WIDGET ]['content'] ?? '' : '' );
		$legacy  = false !== strpos( $content, self::LEGACY_SIDEBAR_IMAGE ) || false !== strpos( $content, self::LEGACY_SIDEBAR_URL );
		if ( ! $legacy && ( false === strpos( $content, self::BOOSTY_URL ) || ! is_singular( 'hs_deck' ) ) ) {
			return $sidebars;
		}

		return array_map(
			static fn( $widgets ) => is_array( $widgets ) ? array_values( array_diff( $widgets, array( 'block-' . self::LEGACY_SIDEBAR_WIDGET ) ) ) : $widgets,
			$sidebars
		);
	}

	/**
	 * Supplies the requested support navigation labels and destinations.
	 *
	 * @return array<string,string>
	 */
	private static function footer_links(): array {
		return array(
			'Реклама на сайте'             => 'https://hs-manacost.ru/reklama-na-sajte/',
			'Конструктор колод'            => 'https://t.me/manacostcard_bot',
			'Как пользоваться Hearthpulse' => 'https://hs-manacost.ru/hearthpulse-chto-eto-i-kak-polzovatsya-servisom-zametki-taverny-2/',
		);
	}

	/**
	 * Renders the Boosty creative of the homepage as an accessible, dimensioned image link.
	 *
	 * @return string
	 */
	private static function render_homepage_banner(): string {
		$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) ) > 1;
		$base  = plugin_dir_url( __FILE__ ) . 'manacost-boosty-promo/homepage-banner';
		$url   = $base . '.webp?ver=44d5f1f12b09';
		// Native lazy loading keeps srcset available when the browser chooses the first request.
		$sizes = '(max-width: 767px) calc(100vw - 40px), 350px';

		return sprintf(
			'<a class="manacost-boosty-promo" href="%1$s" aria-label="%2$s"><picture><source type="image/avif" srcset="%3$s" sizes="%4$s"><img src="%5$s" width="1172" height="1342" srcset="%6$s" sizes="%4$s" alt="" decoding="async" %7$s></picture></a>',
			esc_url( self::BOOSTY_URL ),
			esc_attr( 'Поддержать Manacost на Boosty' ),
			esc_url( $base . '-400.avif?ver=e5f5640da615' ) . ' 400w, ' . esc_url( $base . '-800.avif?ver=1dab4a6943a8' ) . ' 800w',
			esc_attr( $sizes ),
			esc_url( $url ),
			esc_attr( $base . '-400.webp?ver=44d5f1f12b09 400w, ' . $base . '-800.webp?ver=44d5f1f12b09 800w, ' . $url . ' 1172w' ),
			$paged ? 'loading="eager" data-no-lazy="1" fetchpriority="high"' : 'class="manacost-native-thumbnail skip-lazy" loading="lazy" data-no-lazy="1"'
		);
	}
}

Manacost_Boosty_Promo::boot();
