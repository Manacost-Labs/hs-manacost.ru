<?php
/**
 * Battlegrounds videos page inside the site header and footer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

HS_Section_Masthead::enqueue_style();
get_header();
echo HS_BG_Video_Page::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
get_footer();
