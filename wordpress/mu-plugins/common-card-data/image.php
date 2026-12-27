<?php
/**
 * One retry for card thumbnails, including responsive pictures.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Shared by the library and Battlegrounds replays. */
final class HS_Card_Image {

	/**
	 * Attributes that swap a failed picture to its fallback once, then hide it over the placeholder.
	 *
	 * @param string $fallback Fallback URL or ''.
	 */
	public static function attributes( string $fallback ): string {
		$fail = "this.onerror=null;this.classList.add('is-broken')";
		if ( '' === $fallback ) {
			return ' onerror="' . esc_attr( $fail ) . '"';
		}
		return ' data-fallback="' . esc_url( $fallback ) . '" onerror="' . esc_attr( "if(this.hasAttribute('sizes')&&this.currentSrc&&this.currentSrc!==this.src){this.removeAttribute('sizes');this.removeAttribute('srcset');return}var f=this.getAttribute('data-fallback');if(f){this.removeAttribute('data-fallback');this.removeAttribute('srcset');this.src=f}else{" . $fail . '}' ) . '"';
	}

	/**
	 * Round portrait over the first letter of the name: the letter stays when the picture is missing or does not load.
	 *
	 * @param string $url  Picture URL or ''.
	 * @param string $name Person.
	 * @param int    $size Width and height in px.
	 */
	public static function avatar( string $url, string $name, int $size ): string {
		$picture = '' === $url ? '' : '<img width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="" src="' . esc_url( $url ) . '"' . self::attributes( '' ) . ' onload="this.classList.add(\'is-loaded\')">';
		return '<span class="hs-avatar" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . (int) round( $size * .43 ) . 'px" aria-hidden="true">'
			. esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ) . $picture . '</span>';
	}
}
