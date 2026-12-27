<?php
/**
 * Search, 404 and author pages in the Newspaper frame.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/pages.php';

global $wp_query;
$hs_search_owner   = ! is_search() && is_author() ? get_queried_object() : null;
$hs_search_author  = $hs_search_owner instanceof WP_User ? $hs_search_owner : null;
$hs_search_allowed = HS_Search_Pages::allowed_html();
get_header();
if ( $hs_search_author && class_exists( 'td_global' ) ) {
	// Newspaper's authors widget highlights the current archive using this field.
	td_global::$current_author_obj = $hs_search_author;
}
$hs_search_list = is_404() ? HS_Search_Pages::recent() : $wp_query;
echo wp_kses( HS_Search_Pages::heading( $wp_query, $hs_search_author ), $hs_search_allowed );
?>
<div class="td-main-content-wrap td-container-wrap hs-cat-body">
	<div class="td-container">
		<div class="td-pb-row">
			<main class="<?php echo is_404() ? 'td-pb-span12' : 'td-pb-span8'; ?> td-main-content">
				<div class="td-ss-main-content">
					<?php if ( is_404() ) : ?>
						<div class="hs-search-home hs-article-component hs-v-button"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">На главную</a></div>
						<?php if ( $hs_search_list->posts ) : ?>
							<h2 class="hs-article-component hs-v-section">Последние статьи</h2>
						<?php endif; ?>
					<?php elseif ( $hs_search_author ) : ?>
						<?php $hs_search_bio = trim( (string) get_the_author_meta( 'description', $hs_search_author->ID ) ); ?>
						<?php if ( '' !== $hs_search_bio ) : ?>
							<div class="hs-search-bio"><?php echo wp_kses_post( $hs_search_bio ); ?></div>
						<?php endif; ?>
						<?php foreach ( HS_Search_Pages::author_links( $hs_search_author ) as $hs_search_label => $hs_search_url ) : ?>
							<a class="hs-search-contact" href="<?php echo esc_url( $hs_search_url ); ?>" rel="me nofollow"><?php echo esc_html( $hs_search_label ); ?></a>
						<?php endforeach; ?>
						<h2 class="screen-reader-text">Статьи автора</h2>
					<?php else : ?>
						<form class="hs-search-query hs-article-component hs-v-button" role="search" aria-label="Поиск по сайту" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
							<input type="search" name="s" aria-label="Поисковый запрос" value="<?php echo esc_attr( get_search_query( false ) ); ?>">
							<button type="submit">Найти</button>
						</form>
						<h2 class="screen-reader-text">Результаты поиска</h2>
					<?php endif; ?>
					<div class="hs-cat-list">
						<?php
						echo wp_kses( HS_Search_Pages::rows( $hs_search_list ), $hs_search_allowed );
						if ( ! is_404() ) {
							echo wp_kses_post( HS_Search_Pages::pagination( $wp_query ) );
						}
						?>
					</div>
				</div>
			</main>
			<?php if ( ! is_404() ) : ?>
				<div class="td-pb-span4 td-main-sidebar" role="complementary">
					<div class="td-ss-main-sidebar"><?php get_sidebar(); ?></div>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
<?php
get_footer();
