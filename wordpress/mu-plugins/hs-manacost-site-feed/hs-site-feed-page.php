<?php
/**
 * Template of the «Лента сайта» page inside the Newspaper header and footer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_site_feed_request = HS_Site_Feed::request();
$hs_site_feed_page    = get_queried_object();
$hs_site_feed_base    = $hs_site_feed_page instanceof WP_Post ? (string) get_permalink( $hs_site_feed_page ) : home_url( '/' . HS_Site_Feed::PAGE_SLUG . '/' );
$hs_site_feed_pinned  = array();
$hs_site_feed_latest  = HS_Site_Feed_Render::latest( HS_Site_Feed_Query::latest(), $hs_site_feed_pinned );
$hs_site_feed_result  = HS_Site_Feed_Query::feed( $hs_site_feed_request, $hs_site_feed_pinned );
if ( $hs_site_feed_request['page'] > $hs_site_feed_result['pages'] ) {
	status_header( 404 );
}

get_header();
if ( defined( HS_Site_Feed_Render::class . '::PAGE_TITLE' ) ) {
	echo HS_Site_Feed_Render::heading(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared section renderer.
}
?>
<div class="td-main-content-wrap td-main-page-wrap td-container-wrap">
	<div class="td-container">
		<div id="hs-site-feed" class="hs-site-feed">
			<?php
			echo $hs_site_feed_latest; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by HS_Site_Feed_Render::latest.
			?>
			<div class="td-pb-row">
				<div class="td-pb-span8 td-main-content" role="main">
					<div class="td-ss-main-content">
						<?php
						$hs_site_feed_html = HS_Site_Feed_Render::feed(
							$hs_site_feed_request,
							$hs_site_feed_result,
							'gaidy' === $hs_site_feed_request['tip'] ? HS_Site_Feed_Query::classes_with_guides() : array(),
							$hs_site_feed_base,
							HS_Site_Feed_Query::rubrics()
						);
						echo $hs_site_feed_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
						?>
					</div>
				</div>
				<div class="td-pb-span4 td-main-sidebar" role="complementary">
					<div class="td-ss-main-sidebar">
						<?php
						if ( class_exists( 'HS_Sidebar' ) ) {
							echo HS_Sidebar::vip( $hs_site_feed_pinned ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by HS_Sidebar_Render.
						}
						echo HS_Site_Feed::sidebar(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- widget output from core.
						?>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>
<?php
get_footer();
