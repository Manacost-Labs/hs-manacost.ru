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
$hs_site_feed_latest  = HS_Site_Feed_Query::latest();
$hs_site_feed_result  = HS_Site_Feed_Query::feed( $hs_site_feed_request, array_map( static fn( WP_Post $post ): int => $post->ID, $hs_site_feed_latest ) );
if ( $hs_site_feed_request['page'] > $hs_site_feed_result['pages'] ) {
	status_header( 404 );
}

get_header();
?>
<div class="td-main-content-wrap td-main-page-wrap td-container-wrap">
	<div class="td-container">
		<div id="hs-site-feed" class="hs-site-feed">
			<?php
			echo HS_Site_Feed_Render::updates( HS_Site_Feed_Query::updates() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
			echo HS_Site_Feed_Render::latest( $hs_site_feed_latest ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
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
						echo HS_Site_Feed_Render::vip( HS_Site_Feed_Query::vip( 3 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while building.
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
