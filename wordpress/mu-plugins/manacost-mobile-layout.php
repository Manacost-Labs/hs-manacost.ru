<?php
/**
 * Plugin Name: Manacost Mobile Layout
 * Description: Applies update-safe mobile presentation fixes to public Newspaper surfaces.
 * Version: 1.1.0
 * Author: Manacost
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Loads the project-owned responsive stylesheet and frames the tables of an article. */
final class Manacost_Mobile_Layout {
	/** Registers the public stylesheet at the normal frontend asset hook. */
	public static function boot(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_styles' ), 25 );
		add_action( 'wp_head', array( __CLASS__, 'render_critical_styles' ), 999 );
		// After wpautop, which core adds first, and before shortcodes: tables of site sections keep their own scrolling.
		add_filter( 'the_content', array( __CLASS__, 'frame_tables' ), 10 );
	}

	/**
	 * Puts every table an editor typed into a frame that scrolls sideways.
	 *
	 * The theme hides whatever is wider than the page, so on a phone the right columns could not be reached.
	 * A table with text beside it stays as it is: a frame would push that text under the table.
	 *
	 * @param mixed $content Post content after wpautop.
	 */
	public static function frame_tables( $content ): string {
		$content = (string) $content;
		if ( false === stripos( $content, '<table' ) || is_feed() || ! is_singular() ) {
			return $content;
		}

		$depth  = 0;
		$alone  = true;
		$framed = preg_replace_callback(
			'~<!--.*?-->|<script\b.*?</script>|<(/?)table\b[^>]*>~is',
			static function ( array $tag ) use ( &$depth, &$alone ): string {
				if ( ! isset( $tag[1] ) || ( '' !== $tag[1] && 0 === $depth ) ) {
					return $tag[0];
				}
				if ( '' !== $tag[1] ) {
					return 0 === --$depth && $alone ? $tag[0] . '</div>' : $tag[0];
				}
				if ( 0 !== $depth++ ) {
					return $tag[0];
				}
				$alone = ! preg_match( '~(?<![\w-])align(?:\s*=\s*["\']?)?(?:left|right)\b|\bfloat\s*:\s*(?:left|right)~i', $tag[0] );
				return $alone ? '<div class="hs-table-scroll">' . $tag[0] : $tag[0];
			},
			$content
		);

		// An unclosed table would leave the frame open around the rest of the page.
		return null === $framed || 0 !== $depth ? $content : $framed;
	}

	/** Enqueues no layout assets for admin, feed, preview, robots or trackback requests. */
	public static function enqueue_styles(): void {
		if ( is_admin() || is_feed() || is_preview() || is_robots() || is_trackback() ) {
			return;
		}

		wp_enqueue_style(
			'manacost-mobile-layout',
			plugin_dir_url( __FILE__ ) . 'manacost-mobile-layout/mobile-layout.css',
			array(),
			'1.1.0'
		);
	}

	/** Prints cache-independent mobile overrides after theme and optimizer styles. */
	public static function render_critical_styles(): void {
		if ( is_admin() || is_feed() || is_preview() || is_robots() || is_trackback() ) {
			return;
		}
		?>
		<style id="manacost-mobile-layout-critical">
			@media (max-width: 767px) {
				body .td-header-wrap .td-header-menu-wrap-full,
				body .td-header-wrap .td-header-menu-wrap,
				body .td-header-wrap .td-header-main-menu,
				#td-top-mobile-toggle a,
				#td-header-search-button-mob { block-size: 62px !important; }

				body .td-header-wrap .td-mobile-logo img { block-size: 56px !important; max-block-size: 56px !important; }

				body.single-post .td-post-template-3 .td-post-title .td-post-sub-title {
					letter-spacing: 0 !important;
					word-spacing: 0 !important;
					text-wrap: wrap !important;
				}
			}
		</style>
		<?php
	}
}

Manacost_Mobile_Layout::boot();
