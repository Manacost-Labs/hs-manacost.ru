<?php
/**
 * Reader profile page frame for /account/id<number>/.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<main class="td-main-content-wrap td-container-wrap mc-reader-page">
	<div class="td-container">
		<div class="td-page-content">
			<?php
			// A release copies the files one by one: a moment without the other half prints an empty page, not an error.
			if ( function_exists( 'hs_reader_profile_page' ) ) {
				echo hs_reader_profile_page( hs_reader_user_route_number() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shell escapes every value it prints.
			}
			?>
		</div>
	</div>
</main>
<?php
get_footer();
