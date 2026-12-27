<?php
/**
 * The radar index occupies the full page, class charts keep the Newspaper sidebar.
 *
 * @package HSParsesGraphsWP
 */

defined( 'ABSPATH' ) || exit;

$hs_radar_path  = (string) get_page_uri( get_queried_object() );
$hs_radar_index = 'vs-radar' === $hs_radar_path;
$hs_radar_title = get_the_title();
$hs_radar_trail = array( array( 'Главная', home_url( '/' ) ) );
$hs_radar_art   = 'arcane-intellect';
if ( ! $hs_radar_index ) {
	$hs_radar_trail[] = array( 'Радар Vicious Syndicate', home_url( '/vs-radar/' ) );
	$hs_radar_art     = 'class-' . str_replace( '-', '', basename( $hs_radar_path ) );
}
$hs_radar_trail[] = array( $hs_radar_title, '' );

get_header();
do_action( 'hs_render_section_head', $hs_radar_title, $hs_radar_art, $hs_radar_trail );
?>
<div class="td-main-content-wrap td-container-wrap">
	<div class="td-container tdc-content-wrap">
		<div class="td-pb-row">
			<main class="<?php echo $hs_radar_index ? 'td-pb-span12' : 'td-pb-span8'; ?> td-main-content">
				<div class="td-ss-main-content">
					<?php while ( have_posts() ) : ?>
						<?php the_post(); ?>
						<div class="td-page-content tagdiv-type"><?php the_content(); ?></div>
					<?php endwhile; ?>
					<?php
					if ( class_exists( 'td_util' ) && 'show_comments' === td_util::get_option( 'tds_disable_comments_pages' ) ) {
						comments_template( '', true );
					}
					?>
				</div>
			</main>
			<?php if ( ! $hs_radar_index ) : ?>
				<aside class="td-pb-span4 td-main-sidebar">
					<div class="td-ss-main-sidebar"><?php get_sidebar(); ?></div>
				</aside>
			<?php endif; ?>
		</div>
	</div>
</div>
<?php
get_footer();
