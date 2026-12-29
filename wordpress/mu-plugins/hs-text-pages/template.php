<?php
/**
 * A text page inside the Newspaper frame: masthead, text, links and the theme sidebar.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_text_sidebar = HS_Text_Pages::has_sidebar();

get_header();
HS_Text_Pages::head();
?>
<div id="hs-text-page" class="td-main-content-wrap td-container-wrap">
	<div class="td-container tdc-content-wrap">
		<div class="td-pb-row">
			<main class="<?php echo $hs_text_sidebar ? 'td-pb-span8' : 'td-pb-span12'; ?> td-main-content">
				<div class="td-ss-main-content">
					<?php while ( have_posts() ) : ?>
						<?php the_post(); ?>
						<div id="hs-text" class="td-page-content tagdiv-type"><?php the_content(); ?></div>
					<?php endwhile; ?>
					<?php echo HS_Text_Pages::links(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by HS_Section_Links. ?>
					<?php
					if ( class_exists( 'td_util' ) && 'show_comments' === td_util::get_option( 'tds_disable_comments_pages' ) ) {
						comments_template( '', true );
					}
					?>
				</div>
			</main>
			<?php if ( $hs_text_sidebar ) : ?>
				<aside class="td-pb-span4 td-main-sidebar">
					<div class="td-ss-main-sidebar"><?php get_sidebar(); ?></div>
				</aside>
			<?php endif; ?>
		</div>
	</div>
</div>
<?php
get_footer();
