<?php
/**
 * Battlegrounds timewarp page inside the site header and footer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
echo HS_BG_Timewarp_Page::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
get_footer();
