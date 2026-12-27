<?php
/**
 * Integration fixture for the article image frame: real uploads through the media library,
 * then a published article that uses them. Prints JSON for tests/image-frame/integration.mjs.
 *
 * @package Manacost
 */

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$hs_frame_dir = trailingslashit( get_temp_dir() ) . 'hs-image-frame-' . wp_generate_password( 8, false );
wp_mkdir_p( $hs_frame_dir );

/**
 * Draw a fixture picture and save it.
 *
 * @param string $path   Target file.
 * @param string $kind   screenshot | card | art | icon.
 * @param string $format png | jpeg.
 */
function hs_frame_fixture_picture( string $path, string $kind, string $format ): void {
	$sizes  = array(
		'screenshot' => array( 1280, 720 ),
		'card'       => array( 480, 660 ),
		'art'        => array( 530, 700 ),
		'icon'       => array( 64, 64 ),
	);
	$size   = $sizes[ $kind ];
	$image  = imagecreatetruecolor( $size[0], $size[1] );
	imagesavealpha( $image, true );
	imagealphablending( $image, false );
	if ( 'card' === $kind ) {
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagefilledellipse( $image, 240, 330, 440, 640, imagecolorallocatealpha( $image, 190, 140, 60, 0 ) );
	} else {
		$base = 'art' === $kind ? array( 30, 50, 110 ) : array( 210, 200, 185 );
		for ( $y = 0; $y < $size[1]; $y += 20 ) {
			$shade = ( $y / 20 ) % 2 ? 18 : 0;
			imagefilledrectangle( $image, 0, $y, $size[0] - 1, $y + 19, imagecolorallocatealpha( $image, $base[0] + $shade, $base[1] + $shade, $base[2] + $shade, 0 ) );
		}
	}
	if ( 'jpeg' === $format ) {
		imagejpeg( $image, $path, 90 );
	} else {
		imagepng( $image, $path );
	}
}

/**
 * Upload a picture through the media library, as the editor does.
 *
 * @param string $dir    Working directory.
 * @param string $name   File name.
 * @param string $kind   Picture kind.
 * @param string $format File format.
 */
function hs_frame_fixture_upload( string $dir, string $name, string $kind, string $format ): int {
	$path = $dir . '/' . $name;
	hs_frame_fixture_picture( $path, $kind, $format );
	$id = media_handle_sideload(
		array(
			'name'     => $name,
			'tmp_name' => $path,
		),
		0
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, 'upload failed: ' . $id->get_error_message() . "\n" );
		exit( 1 );
	}

	return (int) $id;
}

$hs_frame_ids = array(
	'art'        => hs_frame_fixture_upload( $hs_frame_dir, 'frame-art.jpg', 'art', 'jpeg' ),
	'screenshot' => hs_frame_fixture_upload( $hs_frame_dir, 'frame-screenshot.png', 'screenshot', 'png' ),
	'card'       => hs_frame_fixture_upload( $hs_frame_dir, 'frame-card.png', 'card', 'png' ),
	'legacy'     => hs_frame_fixture_upload( $hs_frame_dir, 'frame-legacy.png', 'screenshot', 'png' ),
	'plain'      => hs_frame_fixture_upload( $hs_frame_dir, 'frame-plain.png', 'screenshot', 'png' ),
	'long'       => hs_frame_fixture_upload( $hs_frame_dir, 'frame-long.jpg', 'art', 'jpeg' ),
	'icon'       => hs_frame_fixture_upload( $hs_frame_dir, 'frame-icon.jpg', 'icon', 'jpeg' ),
	'optout'     => hs_frame_fixture_upload( $hs_frame_dir, 'frame-optout.jpg', 'art', 'jpeg' ),
);
// Uploaded before the frame existed: no stored answer. The captioned one is for the WP-CLI
// backfill, the plain one stays with the browser probe (the backfill skips uncaptioned pictures).
delete_post_meta( $hs_frame_ids['legacy'], HS_Article_Image_Frame::META );
delete_post_meta( $hs_frame_ids['plain'], HS_Article_Image_Frame::META );

$hs_frame_stored = array();
foreach ( $hs_frame_ids as $hs_frame_name => $hs_frame_id ) {
	$hs_frame_stored[ $hs_frame_name ] = get_post_meta( $hs_frame_id, HS_Article_Image_Frame::META, true );
}

/**
 * Editor markup for one picture, optionally captioned.
 *
 * @param int    $id      Attachment.
 * @param string $align   Alignment class.
 * @param string $caption Caption, or empty.
 * @param string $extra   Extra classes.
 */
function hs_frame_fixture_markup( int $id, string $align, string $caption = '', string $extra = '' ): string {
	$meta  = wp_get_attachment_metadata( $id );
	$img   = sprintf(
		'<img class="%1$s wp-image-%2$d size-full%3$s" src="%4$s" alt="" width="%5$d" height="%6$d" />',
		$caption ? '' : $align,
		$id,
		$extra ? ' ' . $extra : '',
		esc_url( wp_get_attachment_url( $id ) ),
		(int) $meta['width'],
		(int) $meta['height']
	);
	$img   = str_replace( 'class=" ', 'class="', $img );
	$img   = '<a href="' . esc_url( wp_get_attachment_url( $id ) ) . '">' . $img . '</a>';
	if ( '' === $caption ) {
		return $img;
	}

	return sprintf( '[caption id="attachment_%1$d" align="%2$s" width="%3$d"]%4$s %5$s[/caption]', $id, $align, (int) $meta['width'], $img, $caption );
}

$hs_frame_content = implode(
	"\n\n",
	array(
		'Арт на всю ширину с подписью поверх картинки.',
		hs_frame_fixture_markup( $hs_frame_ids['art'], 'aligncenter', 'Ученица ведьмы, полный арт' ),
		'Скриншот без подписи.',
		hs_frame_fixture_markup( $hs_frame_ids['screenshot'], 'aligncenter' ),
		'Скриншот с подписью.',
		hs_frame_fixture_markup( $hs_frame_ids['legacy'], 'aligncenter', 'Стандартное поле: Классика' ),
		'Старый скриншот без подписи.',
		hs_frame_fixture_markup( $hs_frame_ids['plain'], 'aligncenter' ),
		'Арт с длинной подписью.',
		hs_frame_fixture_markup( $hs_frame_ids['long'], 'aligncenter', 'Длинная подпись остаётся под картинкой: поверх неё она закрыла бы слишком много, особенно на телефоне' ),
		'Карта на прозрачном фоне с подписью.',
		hs_frame_fixture_markup( $hs_frame_ids['card'], 'aligncenter', 'Карта остаётся без рамки' ),
		'Маленькая иконка ' . hs_frame_fixture_markup( $hs_frame_ids['icon'], 'alignnone' ) . ' в тексте.',
		hs_frame_fixture_markup( $hs_frame_ids['optout'], 'aligncenter', '', 'hs-img-noframe' ),
		'Картинка, вставленная ссылкой, а не из медиатеки.',
		'<img class="aligncenter" data-hs-fixture="linked" src="' . esc_url( wp_get_attachment_url( $hs_frame_ids['screenshot'] ) ) . '" alt="" />',
		'Компоненты, сохранённые как HTML, и шорткод с картинкой по ссылке — без рамки.',
		'<div class="hs-article-card"><img data-hs-fixture="card" class="hs-article-card__image" src="' . esc_url( wp_get_attachment_url( $hs_frame_ids['screenshot'] ) ) . '" alt="" width="640" height="360" /></div>',
		'Значок <img data-hs-fixture="inline" class="hs-inline-image" src="' . esc_url( wp_get_attachment_url( $hs_frame_ids['screenshot'] ) ) . '" alt="" /> в строке.',
		'[hs_frame_external]',
		'GIF с CDN Blizzard: страница статьи запрашивает его в режиме CORS.',
		'<img data-hs-fixture="cdn-gif" class="aligncenter" src="https://bnetcmsus-a.akamaihd.net/cms/content_entry_media/hs-frame-fixture.gif" alt="GIF" />',
		'Видео из медиатеки и ролик YouTube.',
		'[video width="640" height="360" mp4="' . esc_url( home_url( '/wp-content/uploads/hs-frame-missing.mp4' ) ) . '"][/video]',
		'<iframe data-hs-fixture="youtube" src="https://www.youtube.com/embed/k4iTRXKT26I" width="676" height="380" allowfullscreen="allowfullscreen"></iframe>',
		'Картинка, файла которой больше нет ни на диске, ни в хранилище.',
		'<img data-hs-fixture="lost" class="aligncenter" src="' . esc_url( home_url( '/wp-content/uploads/2015/03/hs-frame-gone-300x200.jpg' ) ) . '" alt="" width="300" height="200" />',
		'Последний абзац статьи.',
	)
);

$hs_frame_post = wp_insert_post(
	array(
		'post_title'   => 'Рамка картинок: проверка',
		'post_content' => $hs_frame_content,
		'post_status'  => 'publish',
		'post_type'    => 'post',
		'post_author'  => 1,
	),
	true
);
if ( is_wp_error( $hs_frame_post ) ) {
	fwrite( STDERR, 'post failed: ' . $hs_frame_post->get_error_message() . "\n" );
	exit( 1 );
}

update_option(
	'hs_image_frame_fixture',
	array(
		'post' => $hs_frame_post,
		'ids'  => $hs_frame_ids,
	),
	false
);

echo wp_json_encode(
	array(
		'post'    => $hs_frame_post,
		'url'     => get_permalink( $hs_frame_post ),
		'ids'     => $hs_frame_ids,
		'stored'  => $hs_frame_stored,
		'content' => get_post_field( 'post_content', $hs_frame_post, 'raw' ),
	)
);
