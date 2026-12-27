<?php
/**
 * Cosmetics in Newspaper.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
echo HS_Cosmetics_Render::page( HS_Cosmetics::$view ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped during rendering.
get_footer();
