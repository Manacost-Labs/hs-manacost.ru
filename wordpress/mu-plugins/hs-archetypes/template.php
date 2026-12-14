<?php
/**
 * Archetype pages inside the site header and footer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
echo HS_Archetypes_Page::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
get_footer();
