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
	 * Two halves, both links; site-header.css marks the chosen one by the class of <html>.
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
				'new' => array( HS_New_Home_Page::PATH, 'Новая' ),
				'old' => array( '/', 'Старая' ),
			) as $choice => list( $path, $label )
		) {
			$html .= '<a data-hs-home="' . $choice . '" href="' . esc_url( home_url( $path ) ) . '" title="' . esc_attr( $label . ' главная' ) . '" aria-label="' . esc_attr( $label . ' главная' ) . '">' . esc_html( $label ) . '</a>';
		}
		return '<div class="hs-hdr__switch" role="group" aria-label="Главная страница"><span class="hs-hdr__switch-name">' . $icon( 'home' ) . '<span>Главная</span></span><span class="hs-hdr__switch-pair">' . $html . '</span></div>';
	}

	/**
	 * Inline script: remembers the choice, marks the chosen half and keeps «Главная» on the chosen page.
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
