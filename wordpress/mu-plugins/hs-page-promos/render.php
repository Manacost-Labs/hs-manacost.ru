<?php
/**
 * Promo block markup and styles. The block is plain HTML in post_content: no shortcode, save hook or
 * request-time data, so it keeps working exactly as inserted.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the two promo layouts: «banner» (A) and «plaque» (B).
 *
 * The markup is TinyMCE-safe: one div, one link, spans and an image inside, no nested blocks, all on one
 * line so wpautop leaves it alone. The image has no loading attribute (TinyMCE drops it on save);
 * WordPress adds loading/fetchpriority to sized content images when the article is printed. The art is
 * decorative: aria-hidden keeps the site's SEO filter from writing the article title into its alt.
 */
final class HS_Page_Promos_Render {

	public const VERSION = '1.0.0';

	/** Marker class; its presence in post_content loads the stylesheet. */
	public const CLASS_NAME = 'hs-page-promo';

	public const LAYOUTS = array(
		'banner' => 'Баннер',
		'plaque' => 'Плашка',
	);

	/**
	 * Block HTML or '' for an unknown page or layout.
	 *
	 * @param string $key    Page key.
	 * @param string $layout banner|plaque.
	 */
	public static function html( string $key, string $layout ): string {
		$page = HS_Page_Promos_Pages::get( $key );
		$art  = HS_Page_Promos_Pages::art( $key, 'banner' === $layout );
		if ( null === $page || null === $art || ! isset( self::LAYOUTS[ $layout ] ) ) {
			return '';
		}
		// The banner carries a short note beside its button, like «через Boosty» in the section headers.
		$note = 'banner' === $layout && '' !== $page['note'] ? '<span class="hs-page-promo__note">' . esc_html( $page['note'] ) . '</span>' : '';
		return '<div class="' . self::CLASS_NAME . ' hs-page-promo--' . $layout . '" data-hs-page="' . esc_attr( $key ) . '">'
			. '<a class="hs-page-promo__link" href="' . esc_url( HS_Page_Promos_Pages::url( $key ) ) . '" target="_blank" rel="noopener">'
			. '<span class="hs-page-promo__media"><img class="hs-page-promo__art" src="' . esc_url( $art['url'] ) . '" alt="" aria-hidden="true" width="' . $art['width'] . '" height="' . $art['height'] . '" style="object-position: ' . (int) $page['focus'] . '% 50%" /></span>'
			. '<span class="hs-page-promo__body">'
			. '<span class="hs-page-promo__kicker">' . esc_html( $page['kicker'] ) . '</span>'
			. '<span class="hs-page-promo__title">' . esc_html( $page['title'] ) . '</span>'
			. '<span class="hs-page-promo__text">' . esc_html( $page['text'] ) . '</span>'
			. '<span class="hs-page-promo__action"><span class="hs-page-promo__cta">' . esc_html( $page['cta'] )
			. '<span class="hs-page-promo__sr"> (откроется в новой вкладке)</span></span>' . $note . '</span>'
			. '</span></a></div>';
	}

	/** Stylesheet only on singular documents that contain a block. */
	public static function enqueue(): void {
		$post = get_queried_object();
		if ( is_singular() && $post instanceof WP_Post && str_contains( $post->post_content, self::CLASS_NAME ) ) {
			wp_enqueue_style( 'hs-page-promos', self::css_url(), array(), self::asset_version( 'promo.css' ) );
		}
	}

	/**
	 * The Classic Editor canvas shows the block as published.
	 *
	 * @param mixed $styles Existing editor stylesheets, comma-separated.
	 * @return mixed
	 */
	public static function editor_css( $styles ) {
		if ( ! is_string( $styles ) || ! function_exists( 'get_current_screen' ) ) {
			return $styles;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) {
			return $styles;
		}
		return $styles . ( '' === $styles ? '' : ',' ) . add_query_arg( 'ver', self::asset_version( 'promo.css' ), self::css_url() );
	}

	/**
	 * Keep the stylesheet whole in WP Rocket / Perfmatters «remove unused CSS»: hover, focus and
	 * container-query rules match nothing at crawl time.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = '/wp-content/mu-plugins/hs-page-promos/promo.css';
		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Asset version that changes with the file, so browsers and the CDN pick up every edit.
	 *
	 * @param string $file File name inside the plugin folder.
	 */
	public static function asset_version( string $file ): string {
		$time = @filemtime( __DIR__ . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file falls back to the plugin version.
		return false === $time ? self::VERSION : self::VERSION . '.' . $time;
	}

	/** Public stylesheet URL. */
	public static function css_url(): string {
		return plugins_url( 'promo.css', __FILE__ );
	}
}
