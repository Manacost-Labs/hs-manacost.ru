<?php
/**
 * Category or tag page inside the Newspaper header, footer and sidebar.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

get_header();
$hs_cat_page = HS_Category_Archive::page_model();
if ( array() !== $hs_cat_page ) {
	echo HS_Category_Archive_View::head( $hs_cat_page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
}
?>
<div class="td-main-content-wrap td-container-wrap hs-cat-body">
	<div class="td-container">
		<div class="td-pb-row">
			<div class="<?php echo esc_attr( empty( $hs_cat_page['sidebar'] ) ? 'td-pb-span12' : 'td-pb-span8' ); ?> td-main-content" role="main">
				<div class="td-ss-main-content">
					<?php
					if ( array() !== $hs_cat_page ) {
						$hs_cat_term = get_queried_object();
						if ( $hs_cat_term instanceof WP_Term ) {
							$hs_cat_number = (int) ( $hs_cat_page['paged'] ?? 1 );
							$hs_cat_sort   = (string) ( $hs_cat_page['sort'] ?? 'new' );
							echo HS_Category_Archive_Seo::meta_links( $hs_cat_term, $hs_cat_number, $hs_cat_sort ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
							$hs_cat_bg_hub = HS_Category_Archive_Seo::battlegrounds_hub(
								$hs_cat_term,
								$hs_cat_number,
								$hs_cat_sort,
								is_array( $hs_cat_page['rows'] ?? null ) ? $hs_cat_page['rows'] : array()
							);
							echo $hs_cat_bg_hub; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						}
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
