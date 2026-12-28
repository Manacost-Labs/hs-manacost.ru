<?php
/**
 * Choice between the present and the new home page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** The site header prints the links; the choice stays in the reader's browser, so cached pages are the same for all. */
final class HS_New_Home_Switch {

	/** Name of the stored choice; also keeps the inline script out of the optimizers. */
	private const KEY = 'hs-home-choice';

	/** Print the script before anything visible. */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'script' ), 1 );
		foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'perfmatters_delay_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( self::class, 'keep' ) );
		}
	}

	/**
	 * Both links; site-header.css shows the one that leads to the other page.
	 *
	 * @param callable $icon Header icon by name, escaped markup.
	 */
	public static function links( callable $icon ): string {
		if ( HS_New_Home_Page::disabled() ) {
			return '';
		}
		$html = '';
		foreach (
			array(
				'new' => array( HS_New_Home_Page::PATH, 'grid', 'Новая главная' ),
				'old' => array( '/', 'history', 'Старая главная' ),
			) as $choice => list( $path, $name, $label )
		) {
			$html .= '<a class="hs-hdr__switch hs-hdr__switch--' . $choice . '" data-hs-home="' . $choice . '" href="' . esc_url( home_url( $path ) ) . '">'
				. $icon( $name ) . '<span>' . esc_html( $label ) . '</span></a>';
		}
		return $html;
	}

	/**
	 * Inline script: remembers the choice, marks <html> for the link to show and keeps «Главная» on the chosen page.
	 * Without storage nothing changes: both pages stay reachable by their links.
	 */
	public static function script(): void {
		// tagDiv Composer edits the present home page in a frame at its own address.
		if ( HS_New_Home_Page::disabled() || is_preview() || is_customize_preview() || isset( $_GET['td_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only.
			return;
		}
		$here = 'other';
		if ( HS_New_Home_Page::current() ) {
			$here = 'new';
		} elseif ( is_front_page() && ! is_paged() ) {
			$here = 'old';
		}
		$code = (string) file_get_contents( __DIR__ . '/switch.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local file.
		$code = strtr(
			$code,
			array(
				'__KEY__'  => self::KEY,
				'__HERE__' => $here,
				'__PATH__' => HS_New_Home_Page::PATH,
			)
		);
		echo '<script id="hs-home-switch" data-cfasync="false" data-no-minify="1">' . $code . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled script with constant values.
	}

	/**
	 * Run the script at once.
	 *
	 * @param mixed $rules Optimizer rules.
	 * @return mixed
	 */
	public static function keep( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = self::KEY;
		}
		return $rules;
	}
}
