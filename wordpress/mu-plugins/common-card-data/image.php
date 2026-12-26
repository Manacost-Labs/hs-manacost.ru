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
}
