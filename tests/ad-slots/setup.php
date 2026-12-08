<?php
// Disposable advertising-slots fixture for the integration WordPress (never production).
function ad_slots_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
wp_set_current_user( 1 );
HS_Ad_Slots_Stats::install();
ad_slots_check( HS_Ad_Slots_Stats::DB_VERSION === get_option( HS_Ad_Slots_Stats::VERSION_OPT ), 'Statistics table is installed' );

// A real image in the media library.
$uploads = wp_upload_dir();
$file    = trailingslashit( $uploads['path'] ) . 'hs-ad-slot-test.png';
$image   = imagecreatetruecolor( 1400, 360 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 109, 40, 217 ) );
imagefilledrectangle( $image, 40, 120, 600, 240, imagecolorallocate( $image, 251, 191, 36 ) );
imagepng( $image, $file );
$attachment = wp_insert_attachment(
	array(
		'post_title'     => 'Тестовый баннер',
		'post_mime_type' => 'image/png',
		'post_status'    => 'inherit',
	),
	$file
);
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_update_attachment_metadata( $attachment, wp_generate_attachment_metadata( $attachment, $file ) );
ad_slots_check( wp_attachment_is_image( $attachment ), 'Test image is in the media library' );

$category = wp_insert_term( 'Поля сражений тест', 'category', array( 'slug' => 'polya-test' ) );
ad_slots_check( ! is_wp_error( $category ), 'Category created' );
$article = wp_insert_post(
	array(
		'post_title'    => 'Статья с рекламными местами',
		'post_name'     => 'statya-s-reklamoj',
		'post_status'   => 'publish',
		'post_category' => array( (int) $category['term_id'] ),
		'post_content'  => "<p>Первый абзац статьи.</p>\n<p>Второй абзац.</p>\n[hs_ad slot=\"promo_code\"]\n<p>Третий абзац со ссылкой [hs_ad slot=\"text_link\"].</p>\n[hs_ad slot=\"partner_tip\"]",
	),
	true
);
ad_slots_check( ! is_wp_error( $article ), 'Article created' );
// The editor moved the banner after the third paragraph by hand.
$manual = wp_insert_post(
	array(
		'post_title'    => 'Статья с рекламой вручную',
		'post_name'     => 'statya-vruchnuyu',
		'post_status'   => 'publish',
		'post_category' => array( (int) $category['term_id'] ),
		'post_content'  => "<p>Один.</p>\n<p>Два.</p>\n<p>Три.</p>\n[hs_ad slot=\"article_lead\"]\n<p>Четыре.</p>",
	),
	true
);
ad_slots_check( ! is_wp_error( $manual ), 'Article with a hand-placed banner created' );
// A subcategory gives the category page its tab bar for the partner tab.
$child = wp_insert_term( 'Подрубрика тест', 'category', array( 'slug' => 'podrubrika-test', 'parent' => (int) $category['term_id'] ) );
ad_slots_check( ! is_wp_error( $child ), 'Subcategory created' );
wp_insert_post(
	array(
		'post_title'    => 'Статья подрубрики',
		'post_status'   => 'publish',
		'post_date'     => gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ),
		'post_category' => array( (int) $child['term_id'] ),
		'post_content'  => '<p>Текст.</p>',
	)
);
// More posts, so the category list has a third place for the partner row.
foreach ( array( 'Вторая статья', 'Третья статья', 'Четвёртая статья' ) as $index => $title ) {
	wp_insert_post(
		array(
			'post_title'    => $title,
			'post_status'   => 'publish',
			'post_date'     => gmdate( 'Y-m-d H:i:s', time() - ( $index + 1 ) * HOUR_IN_SECONDS ),
			'post_category' => array( (int) $category['term_id'] ),
			'post_content'  => '<p>Текст.</p>',
		)
	);
}

// Background picked in the Newspaper options, as on the live site.
$theme                              = get_option( 'td_011' );
$theme                              = is_array( $theme ) ? $theme : array();
$theme['tds_site_background_image'] = content_url( '/mu-plugins/hs-manacost-ad-slots/demo/wallpaper.webp' );
update_option( 'td_011', $theme );

// Creatives saved through the model; the article banner is left for the admin form in the browser.
$landing = home_url( '/advertiser-landing/' );
$base    = array(
	'enabled'    => true,
	'advertiser' => 'Acme Games',
	'erid'       => '2VtzqTEST',
	'link'       => $landing,
	'image_id'   => $attachment,
	'alt'        => '',
	'title'      => 'Новый сезон уже в игре',
	'text'       => 'Короткий текст партнёра.',
	'cta'        => '',
	'code'       => '',
	'starts'     => 0,
	'ends'       => 0,
);
$ids = array();
$planned_branding = HS_Ad_Slots_Model::save( 'branding', array_merge( $base, array( 'starts' => time() + 2 * DAY_IN_SECONDS, 'link' => home_url( '/next-wallpaper/' ) ) ) );
$ids['branding']  = $planned_branding['id'];
foreach ( array( 'header', 'article_end', 'mobile_sticky', 'category_sidebar' ) as $slot ) {
	$saved        = HS_Ad_Slots_Model::save( $slot, array_merge( $base, array( 'id' => 0, 'slot' => $slot, 'created' => 0, 'updated' => 0 ) ) );
	$ids[ $slot ] = $saved['id'];
}
$promo             = HS_Ad_Slots_Model::save( 'promo_code', array_merge( $base, array( 'id' => 0, 'slot' => 'promo_code', 'created' => 0, 'updated' => 0, 'title' => 'Скидка 10% для читателей', 'code' => 'MANACOST10', 'image_id' => 0 ) ) );
$ids['promo_code'] = $promo['id'];
foreach ( array( 'category_head', 'category_tab', 'category_row', 'text_link', 'partner_tip', 'copy_toast' ) as $slot ) {
	$saved        = HS_Ad_Slots_Model::save( $slot, array_merge( $base, array( 'id' => 0, 'slot' => $slot, 'created' => 0, 'updated' => 0, 'text' => 'Партнёр раздела Acme', 'ends' => 'category_row' === $slot ? time() + DAY_IN_SECONDS + 3600 : 0 ) ) );
	$ids[ $slot ] = $saved['id'];
}
// Built-in partners: Playerok replaced by a managed creative, the Sirus article banner switched off.
$slide           = HS_Ad_Slots_Model::save( 'header_1', array_merge( $base, array( 'id' => 0, 'slot' => 'header_1', 'created' => 0, 'updated' => 0, 'advertiser' => 'Partner One' ) ) );
$ids['header_1'] = $slide['id'];
HS_Ad_Slots_Model::save( 'article_top', array_merge( $base, array( 'id' => 0, 'slot' => 'article_top', 'created' => 0, 'updated' => 0, 'enabled' => false, 'advertiser' => 'Sirus', 'image_id' => 0 ) ) );
$ended             = HS_Ad_Slots_Model::save( 'guide_sponsor', array_merge( $base, array( 'id' => 0, 'slot' => 'guide_sponsor', 'created' => 0, 'updated' => 0, 'starts' => time() - 7200, 'ends' => time() - 3600 ) ) );
ad_slots_check( 'ended' === HS_Ad_Slots_Model::state( $ended ), 'Expired creative is ended' );
wp_set_current_user( 0 );

echo wp_json_encode(
	array(
		'article'    => get_permalink( $article ),
		'manual'     => get_permalink( $manual ),
		'manual_id'  => $manual,
		'category'   => get_category_link( (int) $category['term_id'] ),
		'attachment' => $attachment,
		'landing'    => $landing,
		'ids'        => $ids,
	)
);
