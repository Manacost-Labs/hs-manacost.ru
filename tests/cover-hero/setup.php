<?php
/**
 * Integration fixture and server checks of the article header on the cover (mc-cover-hero).
 *
 * @package Manacost
 */

if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Requires disposable local WordPress' );
}
require_once ABSPATH . 'wp-admin/includes/image.php';
$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
// The colours the owner approved for these two covers. A smaller copy differs from the original by a unit or two.
$approved = array(
	'cover'    => array( 'top' => '4A3659', 'bot' => '2A1935', 'line' => 'B28737', 'icon' => 'DEAF5C' ),
	'carnival' => array( 'top' => '642E16', 'bot' => '3C1300', 'line' => 'CC66A5', 'icon' => 'FC8BD0' ),
);
$same     = static function ( $palette, array $expected ) use ( $check ): void {
	$check( is_array( $palette ), 'No palette' );
	foreach ( $expected as $key => $hex ) {
		foreach ( str_split( $hex, 2 ) as $i => $part ) {
			$check( abs( hexdec( substr( $palette[ $key ], 1 + 2 * $i, 2 ) ) - hexdec( $part ) ) <= 4, "Colour $key: {$palette[ $key ]} instead of #$hex" );
		}
	}
};
delete_option( 'mc_cover_hero_enabled' );
td_util::update_option( 'tds_p_show_author_name', 'hide' ); // Like on the site.

$attach  = static function ( string $name, string $bytes ) use ( $check ): int {
	$file = wp_upload_bits( $name, null, $bytes );
	$check( ! $file['error'], (string) $file['error'] );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $name, 'post_status' => 'inherit' ), $file['file'] );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
	return $id;
};
$image   = imagecreatetruecolor( 800, 450 );
imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 60, 140, 190 ) );
ob_start();
imagejpeg( $image );
$plain    = (string) ob_get_clean();
$fixture  = '/var/www/html/.integration/cover-hero/';
$cover    = $attach( 'cover-hero.jpg', (string) file_get_contents( $fixture . 'cover.jpg' ) );
$carnival = $attach( 'cover-hero-carnival.jpg', (string) file_get_contents( $fixture . 'carnival.jpg' ) );
$old      = $attach( 'cover-hero-old.jpg', $plain );
$deleted  = $attach( 'cover-hero-deleted.jpg', $plain );
$check( '' === get_post_meta( $cover, MC_COVER_META, true ), 'A picture that is no cover has no palette' );

$terms = array();
foreach ( array( 'gajdy-hearthstone' => 'Гайды и статьи по Hearthstone', 'cover-hero-mage' => 'Маг', 'cover-hero-decks' => 'Подборка колод' ) as $slug => $name ) {
	$term    = get_term_by( 'slug', $slug, 'category' );
	$terms[] = $term ? $term->term_id : wp_insert_term( $name, 'category', array( 'slug' => $slug ) )['term_id'];
}
$article  = static function ( string $slug, int $template, int $thumbnail, string $title, string $subtitle = '' ) use ( $terms ): int {
	$before = get_page_by_path( $slug, OBJECT, 'post' );
	if ( $before ) {
		wp_delete_post( $before->ID, true );
	}
	$id = wp_insert_post(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'post_date'      => '2020-03-16 12:00:00', // Too old for the lists that the other parts of this stand check.
			'post_name'      => $slug,
			'post_title'     => $title,
			'post_content'   => str_repeat( '<p>Первые ходы решают партию, поэтому держите дешёвые карты и берегите здоровье героя.</p>', 12 ),
			'post_category'  => $terms,
			'comment_status' => 'open',
		)
	);
	update_post_meta( $id, 'td_post_theme_settings', array( 'td_post_template' => 'single_template_' . $template, 'td_subtitle' => $subtitle ) );
	if ( $thumbnail ) {
		set_post_thumbnail( $id, $thumbnail );
	}
	return $id;
};
$subtitle = 'Разбираем колоду по картам: что оставлять в начале партии, какие замены работают и против кого она слабее всего.';
$ids      = array(
	'main'     => $article( 'cover-hero-main', 3, $cover, 'Гайд по Квест Магу: как собрать колоду и играть ей в Стандарте', $subtitle ),
	'four'     => $article( 'cover-hero-four', 4, $cover, 'Патрон Воин в современной мете Большого Турнира' ),
	'long'     => $article( 'cover-hero-long', 3, $cover, 'Большой разбор обновления: изменения базовых и классических карт, новые типы существ и всё, что известно о следующем дополнении' ),
	'old'      => $article( 'cover-hero-old', 3, $old, 'Старая статья с обложкой без рамки', $subtitle ),
	'carnival' => $article( 'cover-hero-carnival', 3, $carnival, 'Гайд по Пират Охотнику на демонов', $subtitle ),
	'none'     => $article( 'cover-hero-none', 3, 0, 'Статья без обложки' ),
	'deleted'  => $article( 'cover-hero-deleted', 3, $deleted, 'Статья с удалённой обложкой' ),
	'eleven'   => $article( 'cover-hero-eleven', 11, $cover, 'Статья с другим шаблоном' ),
	'video'    => $article( 'cover-hero-video', 3, $cover, 'Статья с роликом вместо обложки' ),
);
set_post_format( $ids['video'], 'video' );

// The palette is stored together with the cover.
$same( get_post_meta( $cover, MC_COVER_META, true ), $approved['cover'] );
$same( get_post_meta( $carnival, MC_COVER_META, true ), $approved['carnival'] );
$check( null === MC_Cover_Palette::from_file( __FILE__ ) && null === MC_Cover_Palette::from_file( $fixture . 'missing.jpg' ), 'A broken file has no palette' );

// The library loses the picture, the article keeps its number.
global $wpdb;
$wpdb->delete( $wpdb->posts, array( 'ID' => $deleted ) );
clean_post_cache( $deleted );
$check( (int) get_post_meta( $ids['deleted'], '_thumbnail_id', true ) === $deleted, 'The number of a deleted cover stays' );

// Originals live in the cloud: the file comes from there and leaves nothing behind.
if ( ! defined( 'HS_MANACOST_S3_PUBLIC_BASE_URL' ) ) {
	define( 'HS_MANACOST_S3_PUBLIC_BASE_URL', 'https://media.example.test' );
	define( 'HS_MANACOST_S3_UPLOAD_PREFIX', 'wp-content/uploads' );
}
$file   = (string) get_attached_file( $carnival );
$status = 200;
$asked  = array();
$cloud  = static function ( $answer, array $args, string $url ) use ( &$status, &$asked, $fixture ) {
	if ( ! str_contains( $url, 'cover-hero-carnival' ) ) {
		return $answer;
	}
	$asked[] = array( $url, $args['filename'] );
	copy( $fixture . 'carnival.jpg', $args['filename'] );
	return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $status, 'message' => '' ), 'cookies' => array(), 'filename' => $args['filename'] );
};
add_filter( 'pre_http_request', $cloud, 10, 3 );
rename( $file, $file . '.away' );
delete_post_meta( $carnival, MC_COVER_META );
$check( mc_cover_palette_store( $carnival ), 'A cover in the cloud has a palette' );
$same( get_post_meta( $carnival, MC_COVER_META, true ), $approved['carnival'] );
$saved  = get_post_meta( $carnival, MC_COVER_META, true );
$status = 503;
$check( ! mc_cover_palette_store( $carnival ) && get_post_meta( $carnival, MC_COVER_META, true ) === $saved, 'A silent cloud changes nothing' );
$status = 404;
$check( ! mc_cover_palette_store( $carnival ) && array( 'failed' => 1 ) === get_post_meta( $carnival, MC_COVER_META, true ), 'A missing object is marked once' );
$check( ! str_contains( mc_cover_hero_style( $ids['carnival'] ), '--mc-top' ), 'A marked cover keeps the usual colours' );
update_post_meta( $carnival, MC_COVER_META, $saved );
$check( 3 === count( $asked ) && str_ends_with( $asked[0][0], '/' . _wp_relative_upload_path( $file ) ), 'Wrong object: ' . wp_json_encode( $asked ) );
foreach ( $asked as $request ) {
	$check( ! file_exists( $request[1] ), 'A temporary copy stays on disk' );
}
rename( $file . '.away', $file );
remove_filter( 'pre_http_request', $cloud );

// The frame: by the proportions of the cover or as the editor chose.
$check( 'auto' === mc_cover_frame_type( $ids['main'] ) && 'none' === mc_cover_frame_type( $ids['old'] ), 'Frame by proportions' );
$save = static function ( string $type, string $nonce, string $role ) use ( $ids ): string {
	$user = get_user_by( 'login', 'cover-hero-' . $role );
	wp_set_current_user( $user ? $user->ID : wp_insert_user( array( 'user_login' => 'cover-hero-' . $role, 'user_pass' => wp_generate_password(), 'role' => $role ) ) );
	$_POST = array( 'mc_cover_frame' => $type, 'mc_cover_frame_nonce' => in_array( $nonce, array( 'right', 'other' ), true ) ? wp_create_nonce( 'mc_cover_frame_' . $ids['right' === $nonce ? 'carnival' : 'main'] ) : $nonce );
	wp_update_post( array( 'ID' => $ids['carnival'] ) );
	$_POST = array();
	return mc_cover_frame_type( $ids['carnival'] );
};
$check( 'auto' === $save( 'gold', 'wrong', 'editor' ), 'A frame needs the form of the editor' );
$check( 'auto' === $save( 'gold', 'other', 'editor' ), 'The form of another article is not enough' );
$check( 'auto' === $save( 'gold', 'right', 'subscriber' ), 'A reader cannot choose a frame' );
$check( 'auto' === $save( 'unknown', 'right', 'editor' ), 'An unknown frame is not saved' );
$check( 'carnival' === $save( 'carnival', 'right', 'editor' ), 'An editor chooses a frame' );
wp_set_current_user( 0 );
$check( 'mc-cover-hero mc-frame--carnival' === mc_cover_hero_class( $ids['carnival'] ), 'Without its picture the frame has no layer' );

// Two covers wait for the command.
delete_post_meta( $cover, MC_COVER_META );
delete_post_meta( $old, MC_COVER_META );
echo wp_json_encode( array_map( 'get_permalink', $ids ) );
