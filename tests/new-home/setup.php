<?php
/**
 * Integration fixture: articles of every section and decks of the last days. The meta and the heroes are filled
 * before it by the setup files of their own suites.
 *
 * @package HSManacost
 */

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Requires disposable local WordPress' );
}
delete_option( 'hs_new_home_disabled' );

$category = static function ( string $slug, string $name ): int {
	$term = get_term_by( 'slug', $slug, 'category' );
	return $term ? (int) $term->term_id : (int) wp_insert_term( $name, 'category', array( 'slug' => $slug ) )['term_id'];
};
$image    = static function ( int $index ): int {
	$pixels = imagecreatetruecolor( 1200, 630 );
	imagefill( $pixels, 0, 0, (int) imagecolorallocate( $pixels, 30 + $index * 20, 70, 130 ) );
	$upload = wp_upload_dir();
	$file   = $upload['path'] . "/new-home-$index.png";
	imagepng( $pixels, $file );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => "new-home-$index" ), $file );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	return $id;
};
$covers   = array_map( $image, range( 0, 3 ) );
$kinds    = array(
	array( 'polya-srazhenij' => 'Поля сражений' ),
	array( 'gajdy-hearthstone' => 'Гайды', 'mage-hearthstone' => 'Маг' ),
	array( 'novosti' => 'Новости' ),
	array( 'volnyj-rezhim' => 'Вольный режим' ),
	array( 'vip' => 'VIP', 'gajdy-hearthstone' => 'Гайды' ),
	array( 'new-player-hearthstone' => 'Новичкам' ),
);
$ids      = array();
for ( $index = 0; $index < 90; $index++ ) {
	$terms = $kinds[ $index % 6 ];
	$ids[] = wp_insert_post(
		array(
			'post_title'    => 'Подробный разбор № ' . $index . ' с длинным заголовком о колодах, картах и стратегиях сезона',
			'post_content'  => '<p>Текст статьи.</p>',
			'post_status'   => 'publish',
			'post_date'     => wp_date( 'Y-m-d H:i:s', time() - ( $index + 1 ) * HOUR_IN_SECONDS ),
			'post_category' => array_map( $category, array_keys( $terms ), $terms ),
			'_thumbnail_id' => $covers[ $index % 4 ],
			'meta_input'    => array( 'post_views_count_7_day_total' => 1000 - $index ),
		)
	);
}
// Kept off the home page by its editor: newest of all, shown nowhere.
$hidden = wp_insert_post( array( 'post_title' => 'Спрятано с главной', 'post_status' => 'publish', 'post_category' => array( $category( 'novosti', 'Новости' ) ), 'meta_input' => array( '_hs_show_on_homepage' => '0' ) ) );

$sample = get_page_by_path( 'druid-ktuna-integration', OBJECT, 'hs_deck' );
$code   = (string) get_post_meta( $sample->ID, '_deck_code', true );
$decks  = array( 'Колода дня для проверки' => array( 63.5, 120, 40 ), 'Самая копируемая колода с длинным названием' => array( 54.2, 400, 90 ), 'Вторая колода' => array( 53.0, 300, 70 ), 'Третья колода' => array( 52.0, 200, 60 ) );
foreach ( $decks as $title => list( $winrate, $games, $copies ) ) {
	$deck = wp_insert_post( array( 'post_type' => 'hs_deck', 'post_title' => $title, 'post_status' => 'publish' ) );
	wp_set_object_terms( $deck, 'standart', 'deck_mode' );
	wp_set_object_terms( $deck, 'druid', 'deck_class' );
	foreach ( array( '_deck_code' => $code, '_dust_cost' => 12340, '_hs_deck_sort_winrate' => $winrate, '_hs_deck_sort_games' => $games, '_deck_copies' => $copies, '_hide_from_feed' => '0' ) as $key => $value ) {
		update_post_meta( $deck, $key, $value );
	}
	for ( $copy = 0; $copy < $copies / 10; $copy++ ) {
		Unified_HS_Deck_Copy_Events::record( $deck );
	}
}
// The sample answers are weeks old.
$heroes = HS_BG_Heroes_Data::snapshot();
foreach ( array_keys( $heroes['slices'] ) as $key ) {
	$heroes['slices'][ $key ]['fetched'] = time();
}
update_option( HS_BG_Heroes_Data::OPTION, $heroes, false );
// The sample answers give one table for every period: move two archetypes of the last day.
$name  = HS_Archetypes_Data::slice_option( 'standard', 'diamond', 'day' );
$slice = get_option( $name );
foreach ( array_slice( array_column( HS_Archetypes_Data::rows( 'standard', 'diamond', 'patch' ), 'slug' ), 0, 2 ) as $place => $slug ) {
	$slice['rows'][ $slug ]['pop'] += 0 === $place ? 2.4 : -1.3;
	$slice['rows'][ $slug ]['games'] = 900;
}
$slice['fetched'] = time();
update_option( $name, $slice, false );

HS_New_Home_Page::schedule();
if ( ! wp_next_scheduled( HS_New_Home_Page::CRON ) ) {
	throw new RuntimeException( 'The hourly refresh is not scheduled' );
}
echo wp_json_encode( array( 'ids' => $ids, 'hidden' => $hidden, 'code' => $code, 'daily' => HS_New_Home_Today::deck()['id'], 'days' => HS_New_Home_Today::meta()['rows'] ) );
