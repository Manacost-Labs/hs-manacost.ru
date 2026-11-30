<?php
/**
 * Small helpers shared by Manacost Shortcodes additions (not part of the original plugins).
 */

defined( 'ABSPATH' ) || exit;

/**
 * Safe CSS color: #hex (3–8 digits), rgb()/rgba()/hsl()/hsla() or a named color such as "transparent".
 */
function mcs_is_css_color( $value ) {
	return (bool) preg_match( '/^(#[0-9a-f]{3,8}|(?:rgb|hsl)a?\([0-9.,%\s\/-]+\)|[a-z]{3,20})$/i', trim( (string) $value ) );
}
