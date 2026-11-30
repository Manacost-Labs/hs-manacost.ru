<?php
/**
 * Template for a single vacancy inside the Newspaper header and footer.
 *
 * Mirrors the no-sidebar page layout of the theme's default page template.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<div class="td-main-content-wrap td-container-wrap">
	<div class="td-container tdc-content-wrap">
		<div class="td-pb-row">
			<div class="td-pb-span12 td-main-content" role="main">
				<div class="td-ss-main-content">
					<?php
					while ( have_posts() ) {
						the_post();
						$hs_jobs_post = get_post();
						if ( $hs_jobs_post instanceof WP_Post && post_password_required( $hs_jobs_post ) ) {
							echo get_the_password_form( $hs_jobs_post ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-generated form.
						} elseif ( $hs_jobs_post instanceof WP_Post ) {
							$hs_jobs_vacancy = HS_Jobs_Model::vacancy( $hs_jobs_post );
							$hs_jobs_similar = HS_Jobs_Single::pick_similar( $hs_jobs_vacancy, HS_Jobs_Model::open_vacancies() );
							echo HS_Jobs_Single::html( $hs_jobs_vacancy, $hs_jobs_similar ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						}
					}
					?>
				</div>
			</div>
		</div>
	</div>
</div>
<?php
get_footer();
