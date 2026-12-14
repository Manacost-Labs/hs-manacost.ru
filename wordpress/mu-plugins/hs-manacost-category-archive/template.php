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
						$hs_cat_term          = get_queried_object();
						$hs_cat_beginner_slug = $hs_cat_term instanceof WP_Term && 'category' === $hs_cat_term->taxonomy ? $hs_cat_term->slug : '';
						if ( $hs_cat_term instanceof WP_Term ) {
							$hs_cat_bg_hub = HS_Category_Archive_Seo::battlegrounds_hub(
								$hs_cat_term,
								(int) ( $hs_cat_page['paged'] ?? 1 ),
								(string) ( $hs_cat_page['sort'] ?? 'new' ),
								is_array( $hs_cat_page['rows'] ?? null ) ? $hs_cat_page['rows'] : array()
							);
							echo $hs_cat_bg_hub; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						}
						echo HS_Category_Archive_View::listing( $hs_cat_page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						if ( $hs_cat_term instanceof WP_Term ) {
							echo HS_Category_Archive_Seo::battlegrounds_links( $hs_cat_term, $hs_cat_page['paged'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static help links.
						}
						$hs_cat_guide_slugs = array_merge(
							array( 'gajdy-hearthstone', 'top-decks-article', 'meta-game', 'arena-hearthstone' ),
							array_keys( HS_Category_Archive_Data::CLASSES )
						);
						if ( 1 === (int) ( $hs_cat_page['paged'] ?? 1 ) && in_array( $hs_cat_beginner_slug, $hs_cat_guide_slugs, true ) ) {
							echo '<nav class="hs-cat-beginner" aria-label="Полезные разделы" style="margin-top:20px;padding:12px 16px;border-radius:10px;border:1px solid rgba(128,128,128,.2);font-size:14px;line-height:1.5;">'
								. '<strong>Полезные разделы:</strong> '
								. '<a href="' . esc_url( home_url( '/gajd-kak-nachat-igrat-hearthstone/' ) ) . '">Новичкам: как начать играть в Hearthstone</a> · '
								. '<a href="' . esc_url( home_url( '/hearthstone-top-decks/' ) ) . '">Топ колоды всех классов</a>'
								. '</nav>';
						}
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
