<?php
/**
 * Plugin Name: Manacost Color Scheme
 * Description: Opt-in dark reading theme for public pages, switched by a header button and remembered in the browser.
 * Version: 1.0.0
 * Author: Manacost
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache-safe dark theme: the server always sends the same HTML and the choice lives in localStorage.
 *
 * Readers who never pressed the button download nothing but a tiny inline starter; the dark
 * stylesheet is requested only by browsers that saved the dark choice.
 */
final class Manacost_Color_Scheme {
	private const VERSION = '1.0.0';
	private const MARKER  = 'manacost-color-scheme';

	/** Registers the starter, the toggle and the optimizer exclusions. */
	public static function boot(): void {
		// Before theme stylesheets so a saved choice never flashes the light page.
		add_action( 'wp_head', array( __CLASS__, 'render_boot_script' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'render_toggle_styles' ), 999 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_toggle' ), 25 );
		foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'rocket_exclude_defer_js', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'exclude_from_optimizers' ) );
		}
	}

	/** Whether the request renders a public HTML page. */
	private static function is_public_page(): bool {
		return ! ( is_admin() || is_feed() || is_preview() || is_robots() || is_trackback() || is_embed() );
	}

	/**
	 * Root-relative asset URL, so the hs-manacost.com mirror and staging load their own copy.
	 *
	 * @param string $file File name inside the plugin asset directory.
	 */
	private static function asset_url( string $file ): string {
		return wp_make_link_relative( plugin_dir_url( __FILE__ ) . 'manacost-color-scheme/' . $file ) . '?ver=' . self::VERSION;
	}

	/** Prints the parser-blocking starter that applies a saved dark choice. */
	public static function render_boot_script(): void {
		if ( ! self::is_public_page() ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Immutable local plugin asset; an HTTP request would delay the first paint.
		$script = file_get_contents( __DIR__ . '/manacost-color-scheme/boot.js' );
		if ( false === $script ) {
			return;
		}
		wp_print_inline_script_tag(
			$script,
			array(
				'id'                     => 'manacost-color-scheme-boot',
				'data-manacost-dark-css' => self::asset_url( 'dark.css' ),
			)
		);
	}

	/** Prints the header button styles; the button itself is added by the deferred toggle script. */
	public static function render_toggle_styles(): void {
		if ( ! self::is_public_page() ) {
			return;
		}
		?>
		<style id="manacost-color-scheme-toggle">
			.td-search-btns-wrap { display: flex; align-items: center; }
			.hs-scheme-toggle { display: inline-grid; place-items: center; inline-size: 40px; block-size: 40px; margin: 0 4px 0 0; padding: 0; border: 0; border-radius: 6px; background: transparent; color: #fff; cursor: pointer; }
			.hs-scheme-toggle:hover { background: rgba(255, 255, 255, 0.12); }
			.hs-scheme-toggle:focus-visible { outline: 2px solid #fff; outline-offset: -2px; }
			.hs-scheme-toggle svg { inline-size: 20px; block-size: 20px; }
			.hs-scheme-toggle .hs-scheme-toggle__sun { display: none; }
			html[data-hs-theme="dark"] .hs-scheme-toggle .hs-scheme-toggle__sun { display: block; }
			html[data-hs-theme="dark"] .hs-scheme-toggle .hs-scheme-toggle__moon { display: none; }
			@media (max-width: 767px) { .hs-scheme-toggle { inline-size: 44px; block-size: 44px; margin: 0; } }
			.hs-scheme-toggle-item { display: none !important; }
			/* The tablet header reserves room for the search icon only: the toggle joins the wrapped menu row instead. */
			@media (min-width: 768px) and (max-width: 1018px) {
				.hs-scheme-toggle-item { display: flex !important; align-items: center; }
				.td-search-btns-wrap .hs-scheme-toggle { display: none; }
			}
		</style>
		<?php
	}

	/** Enqueues the toggle on public pages. */
	public static function enqueue_toggle(): void {
		if ( ! self::is_public_page() ) {
			return;
		}
		wp_enqueue_script(
			'manacost-color-scheme',
			plugin_dir_url( __FILE__ ) . 'manacost-color-scheme/toggle.js',
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Keeps the starter and toggle out of "delay until interaction" optimizers.
	 *
	 * @param mixed $exclusions Existing optimizer exclusions.
	 * @return string[]
	 */
	public static function exclude_from_optimizers( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_values( array_unique( array_merge( $exclusions, array( self::MARKER ) ) ) );
	}
}

Manacost_Color_Scheme::boot();
