<?php
/**
 * Public reader profile page frame for /user/<number>/.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<main class="td-main-content-wrap td-container-wrap mc-reader-page">
	<div class="td-container">
		<div class="td-page-content">
			<?php echo hs_reader_public_profile_shell( (string) hs_reader_user_route_number() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shell escapes every value it prints. ?>
		</div>
	</div>
</main>
<?php
get_footer();
