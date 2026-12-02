<?php
/**
 * Hub page (VIP, Вольный) inside the Newspaper header, footer and sidebar.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
$hs_cat_page = HS_Category_Archive_Hubs::page();
if ( array() !== $hs_cat_page ) {
	echo HS_Category_Archive_View::head( $hs_cat_page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
}
?>
<div class="td-main-content-wrap td-container-wrap hs-cat-body hs-cat-body--hub">
	<div class="td-container">
		<div class="td-pb-row">
			<div class="<?php echo esc_attr( empty( $hs_cat_page['sidebar'] ) ? 'td-pb-span12' : 'td-pb-span8' ); ?> td-main-content" role="main">
				<div class="td-ss-main-content">
					<?php
					if ( array() !== $hs_cat_page ) {
						echo HS_Category_Archive_View::links( $hs_cat_page['links'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						echo HS_Category_Archive_View::listing( $hs_cat_page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
					}
					?>
				</div>
			</div>
			<?php if ( ! empty( $hs_cat_page['sidebar'] ) ) : ?>
				<div class="td-pb-span4 td-main-sidebar" role="complementary">
					<div class="td-ss-main-sidebar">
						<?php get_sidebar(); ?>
					</div>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
<?php
get_footer();
