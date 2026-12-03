<?php
/**
 * «Топ колоды» hub and class pages inside the Newspaper header and footer, full width without the sidebar.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_cat_page = HS_Category_Archive_Top_Decks::page();
// The deck feed enqueues its stylesheet while it renders; rendered before the header, the stylesheet lands in
// <head> as on the old pages instead of arriving late in the footer (an unstyled flash, or none at all).
$hs_cat_feed = array() !== $hs_cat_page ? do_shortcode( $hs_cat_page['shortcode'] ) : '';
get_header();
if ( array() !== $hs_cat_page ) {
	echo HS_Category_Archive_View::head( $hs_cat_page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
}
?>
<div class="td-main-content-wrap td-container-wrap hs-cat-body hs-cat-body--decks">
	<div class="td-container">
		<div class="td-pb-row">
			<div class="td-pb-span12 td-main-content" role="main">
				<div class="td-ss-main-content">
					<?php
					if ( array() !== $hs_cat_page ) {
						echo HS_Category_Archive_View::links( $hs_cat_page['links'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						if ( 'hub' !== $hs_cat_page['key'] ) {
							echo (string) apply_filters( 'hs_ad_slot_html', '', 'class_sponsor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the ad slots plugin escapes its markup.
						}
						if ( array() !== $hs_cat_page['cards'] ) {
							echo HS_Category_Archive_Top_Decks::grid( $hs_cat_page['cards'], $hs_cat_page['now'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						}
						echo '<h2 class="hs-cat-tdk-feed">' . esc_html( $hs_cat_page['feed_title'] ) . '</h2>';
						echo $hs_cat_feed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the deck feed plugin escapes its markup.
					}
					?>
				</div>
			</div>
		</div>
	</div>
</div>
<?php
get_footer();
