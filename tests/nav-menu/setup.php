<?php
/**
 * Integration fixture: the header menu «Шапка» with the «Поля сражений» dropdown as on production: a heading and
 * four article links, a heading and four picture tiles (hs-nav-tiles / hs-nav-tile hs-nav-art-*). Runs through
 * `wp eval-file` in the disposable WordPress; verify.php removes it again.
 *
 * @package HSManacost
 */

$menu = wp_get_nav_menu_object( 'Integration header' );
if ( $menu ) {
	wp_delete_nav_menu( $menu->term_id );
}
$menu_id = wp_create_nav_menu( 'Integration header' );
$add     = static function ( string $title, string $url, string $classes, int $parent = 0, string $desc = '' ) use ( $menu_id ): int {
	return (int) wp_update_nav_menu_item(
		$menu_id,
		0,
		array(
			'menu-item-title'       => $title,
			'menu-item-url'         => $url,
			'menu-item-classes'     => $classes,
			'menu-item-description' => $desc,
			'menu-item-parent-id'   => $parent,
			'menu-item-status'      => 'publish',
			'menu-item-type'        => 'custom',
		)
	);
};
$add( 'Новости', home_url( '/news/' ), 'hs-ico-news' );
$bg = $add( 'Поля сражений', home_url( '/battlegrounds/' ), 'hs-ico-shield hs-nav-tiles' );
$add( 'Гайды и статьи', '#', 'hs-nav-heading', $bg );
$add( 'Гайды по героям', home_url( '/bg-heroes-guides/' ), 'hs-ico-crown', $bg, 'Как играть за героев Полей сражений' );
$add( 'Гайды по стратегиям', home_url( '/bg-strategy/' ), 'hs-ico-route', $bg, 'Сборки и стратегии на текущий сезон' );
$add( 'Прочие статьи и гайды', home_url( '/bg-other/' ), 'hs-ico-book', $bg, 'Механики, разборы и советы' );
$add( 'Видео', home_url( '/battleground/video/' ), 'hs-ico-video', $bg, 'Партии с русским дубляжом' );
$add( 'Статистика и инструменты', '#', 'hs-nav-heading', $bg );
$add( 'Тир-лист героев', home_url( '/battleground/heroes/' ), 'hs-ico-chart hs-nav-tile hs-nav-art-heroes', $bg, 'Места, сила героя, сборки' );
$add( 'Хрономальные карты', home_url( '/battleground/timewarp/' ), 'hs-ico-hourglass hs-nav-tile hs-nav-art-timewarp', $bg, 'Тир-лист хрономалий' );
$add( 'Финальные столы', home_url( '/battleground/games/' ), 'hs-ico-cards hs-nav-tile hs-nav-art-games', $bg, 'Свежие итоговые столы' );
$add( 'Сезоны', home_url( '/battleground/seasons/' ), 'hs-ico-star hs-nav-tile hs-nav-art-seasons', $bg, 'Все сезоны с датами' );
$arena = $add( 'Арена', home_url( '/arena/' ), 'hs-ico-sword' );
$add( 'Колоды для Арены', home_url( '/arena-decks/' ), 'hs-ico-cards', $arena, 'Подборка колод для Арены' );
$locations                = get_theme_mod( 'nav_menu_locations', array() );
$previous                 = $locations['header-menu'] ?? 0;
$locations['header-menu'] = $menu_id;
set_theme_mod( 'nav_menu_locations', $locations );
update_option( 'hs_nav_integration_previous_menu', (int) $previous, false );
echo wp_json_encode( array( 'menu' => $menu_id, 'bg' => $bg ) );
