<?php
/**
 * Integration fixture for Separator & Placeholder Quick Insert and the lightbox button.
 *
 * Run through `wp eval-file` before the plugin is activated; prints the fixture JSON
 * consumed by ops/integration/spqi.sh and tests/spqi/browser.mjs.
 *
 * @package SPQI
 */

require_once ABSPATH . 'wp-admin/includes/image.php';

/**
 * Draw a PNG with GD and register it as a media library image.
 *
 * @param string   $name   File name.
 * @param int      $width  Width.
 * @param int      $height Height.
 * @param int[]    $fill   Background RGB.
 * @param string   $title  Attachment title.
 * @param callable $paint  Extra drawing.
 * @return int Attachment ID.
 */
function hs_spqi_fixture_image( $name, $width, $height, array $fill, $title, $paint = null ) {
	$image = imagecreatetruecolor( $width, $height );
	imagefill( $image, 0, 0, imagecolorallocate( $image, $fill[0], $fill[1], $fill[2] ) );
	if ( $paint ) {
		$paint( $image, $width, $height );
	}
	ob_start();
	imagepng( $image );
	$bytes = (string) ob_get_clean();
	imagedestroy( $image );
	$upload = wp_upload_bits( $name, null, $bytes );
	if ( ! empty( $upload['error'] ) ) {
		fwrite( STDERR, (string) $upload['error'] );
		exit( 1 );
	}
	$id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => $title,
			'post_status'    => 'inherit',
		),
		$upload['file'],
		0,
		true
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() );
		exit( 1 );
	}
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
	update_post_meta( $id, '_wp_attachment_image_alt', $title );
	return (int) $id;
}

// A wide dark metal bar with a gold crest in the middle, like the site's separators.
$hs_spqi_separator = hs_spqi_fixture_image(
	'separator-crown.png',
	760,
	100,
	array( 58, 54, 52 ),
	'Разделитель с короной',
	static function ( $image, $width, $height ) {
		$edge = imagecolorallocate( $image, 96, 90, 86 );
		$gold = imagecolorallocate( $image, 226, 172, 64 );
		$dark = imagecolorallocate( $image, 34, 31, 30 );
		imagefilledrectangle( $image, 24, 30, $width - 24, $height - 30, $dark );
		imagerectangle( $image, 24, 30, $width - 24, $height - 30, $edge );
		imagefilledellipse( $image, (int) ( $width / 2 ), (int) ( $height / 2 ), 86, 86, $gold );
		imagefilledellipse( $image, (int) ( $width / 2 ), (int) ( $height / 2 ), 52, 52, $dark );
	}
);
$hs_spqi_art         = hs_spqi_fixture_image(
	'guide-art.png',
	1200,
	800,
	array( 21, 44, 57 ),
	'Иллюстрация гайда',
	static function ( $image, $width, $height ) {
		imagefilledrectangle( $image, 80, 80, $width - 80, $height - 80, imagecolorallocate( $image, 202, 169, 111 ) );
	}
);
$hs_spqi_placeholder = hs_spqi_fixture_image( 'deck-placeholder.png', 640, 360, array( 11, 58, 82 ), 'Заглушка колоды' );
$hs_spqi_extra       = hs_spqi_fixture_image( 'section-cover.png', 640, 360, array( 120, 40, 36 ), 'Обложка раздела' );

// Production-like sets: separators and placeholders filled, one custom section from an earlier session.
update_option( 'spqi_separators', array( $hs_spqi_separator ), false );
update_option( 'spqi_placeholders', array( $hs_spqi_placeholder ), false );
update_option( 'spqi_descriptions', array( 'separators' => 'Между крупными разделами гайда.' ), false );
update_option(
	'spqi_sections',
	array(
		array(
			'key'         => 'sbanners001',
			'label'       => 'Баннеры',
			'description' => '',
			'ids'         => array( $hs_spqi_extra ),
		),
	),
	false
);

$hs_spqi_admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ? getenv( 'WP_TEST_ADMIN_USER' ) : 'integration-admin' );
$hs_spqi_sep   = wp_get_attachment_url( $hs_spqi_separator );
$hs_spqi_full  = wp_get_attachment_url( $hs_spqi_art );
$hs_spqi_small = wp_get_attachment_image_url( $hs_spqi_art, 'medium' );
$hs_spqi_post  = wp_insert_post(
	array(
		'post_title'   => 'Стратегии сезона',
		'post_content' => implode(
			"\n\n",
			array(
				'<h3><img class="aligncenter wp-image-' . $hs_spqi_separator . ' size-full" src="' . esc_url( $hs_spqi_sep ) . '" alt="Разделитель с короной" width="760" height="100" /></h3>',
				'<h2 style="text-align: center;"><strong>1. Нежить на переполнении стола</strong></h2>',
				'<a href="' . esc_url( $hs_spqi_full ) . '"><img class="aligncenter size-medium wp-image-' . $hs_spqi_art . '" src="' . esc_url( $hs_spqi_small ) . '" alt="Иллюстрация гайда" width="300" height="200" /></a>',
				'Суть стола — накопить как можно больше ритуалов на одной из угроз.',
				'<img class="aligncenter" src="' . esc_url( includes_url( 'images/w-logo-blue.png' ) ) . '" alt="Логотип не из медиатеки" width="320" height="320" />',
				'Второй абзац для прокрутки.',
			)
		),
		'post_status'  => 'publish',
		'post_author'  => $hs_spqi_admin ? $hs_spqi_admin->ID : 1,
	),
	true
);
if ( is_wp_error( $hs_spqi_post ) ) {
	fwrite( STDERR, $hs_spqi_post->get_error_message() );
	exit( 1 );
}

$hs_spqi_editor_password = (string) getenv( 'WP_SPQI_EDITOR_PASSWORD' );
$hs_spqi_editor_password = '' !== $hs_spqi_editor_password ? $hs_spqi_editor_password : wp_generate_password( 32 );
$hs_spqi_editor_user     = get_user_by( 'login', 'spqi-editor' );
if ( $hs_spqi_editor_user ) {
	// A reused stack keeps the user; the password of this run must still work.
	wp_set_password( $hs_spqi_editor_password, $hs_spqi_editor_user->ID );
	$hs_spqi_editor = $hs_spqi_editor_user->ID;
} else {
	$hs_spqi_editor = wp_insert_user(
		array(
			'user_login' => 'spqi-editor',
			'user_pass'  => $hs_spqi_editor_password,
			'user_email' => 'spqi-editor@example.invalid',
			'role'       => 'editor',
		)
	);
}
if ( is_wp_error( $hs_spqi_editor ) ) {
	fwrite( STDERR, $hs_spqi_editor->get_error_message() );
	exit( 1 );
}

echo wp_json_encode(
	array(
		'post'        => $hs_spqi_post,
		'url'         => get_permalink( $hs_spqi_post ),
		'separator'   => $hs_spqi_separator,
		'art'         => $hs_spqi_art,
		'artSmall'    => $hs_spqi_small,
		'placeholder' => $hs_spqi_placeholder,
		'extra'       => $hs_spqi_extra,
		'banners'     => 'sbanners001',
		'attachments' => (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'attachment'" ),
	)
);
