<?php
/**
 * Integration fixture: the widgets of the production sidebar, as tagDiv stores them.
 *
 * @package HSManacost
 */

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Requires disposable local WordPress' );
}
update_option(
	'widget_td_block_8_widget',
	array(
		8              => array( 'custom_title' => 'VIP', 'limit' => '3' ),
		9              => array( 'custom_title' => 'Последнии статьи', 'limit' => '5' ),
		'_multiwidget' => 1,
	)
);
update_option( 'widget_td_block_popular_categories_widget', array( 5 => array( 'custom_title' => 'Рубрики', 'limit' => '8' ), '_multiwidget' => 1 ) );
$menu = wp_create_nav_menu( 'Дополнительная навигация' );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Розыгрыш', 'menu-item-url' => home_url( '/old/' ), 'menu-item-status' => 'publish' ) );
update_option( 'widget_nav_menu', array( 2 => array( 'title' => 'Дополнительная навигация', 'nav_menu' => $menu ), '_multiwidget' => 1 ) );
update_option(
	'widget_block',
	array(
		37             => array( 'content' => '<!-- wp:html --><a href="https://web.tribute.tg/s/xz9">Прежний баннер</a><!-- /wp:html -->' ),
		99             => array( 'content' => '<!-- wp:html --><p id="editor-widget">Блок редактора</p><!-- /wp:html -->' ),
		'_multiwidget' => 1,
	)
);
$sidebars               = wp_get_sidebars_widgets();
$sidebars['td-default'] = array( 'td_block_8_widget-9', 'block-37', 'td_block_8_widget-8', 'nav_menu-2', 'td_block_popular_categories_widget-5', 'block-99' );
wp_set_sidebars_widgets( $sidebars );

$find  = static fn( string $slug, array $not = array() ): int => (int) get_posts( array( 'post_type' => 'post', 'posts_per_page' => 1, 'fields' => 'ids', 'category_name' => $slug, 'category__not_in' => $not ) )[0];
$vip   = (int) get_term_by( 'slug', 'vip', 'category' )->term_id;
$bg    = (int) get_term_by( 'slug', 'polya-srazhenij', 'category' )->term_id;
$pages = array(
	'std'      => get_permalink( $find( 'gajdy-hearthstone', array( $vip ) ) ),
	'bg'       => get_permalink( $find( 'polya-srazhenij' ) ),
	'wild'     => get_permalink( $find( 'volnyj-rezhim' ) ),
	'vip'      => get_permalink( $find( 'vip' ) ),
	'deck'     => get_permalink( HS_New_Home_Today::deck()['id'] ),
	'category' => get_term_link( $bg, 'category' ),
	'feed'     => get_permalink( wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Лента сайта', 'post_name' => HS_Site_Feed::PAGE_SLUG, 'post_status' => 'publish' ) ) ),
	'search'   => home_url( '/?s=' . rawurlencode( 'разбор' ) ),
);
echo wp_json_encode( array_map( 'esc_url_raw', $pages ) );
