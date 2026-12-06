<?php
/**
 * Integration fixture for the shortcode gallery: an article, a deck, pictures, a writer who can
 * only edit posts, and the list of every registered shortcode.
 *
 * Run through `wp eval-file`; prints the fixture JSON consumed by browser.mjs.
 *
 * @package Manacost
 */

global $shortcode_tags;

$mcs_admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ?: 'integration-admin' );
$mcs_owner = $mcs_admin ? $mcs_admin->ID : 1;

// A published article with a YouTube link and a real [hs_card] usage for the examples.
wp_insert_post(
	array(
		'post_title'   => 'Колоды недели',
		'post_content' => "Лучшая колода недели.\n\nhttps://www.youtube.com/watch?v=hsMetaDemo1\n\n[hs_card id=\"EX1_116\"]Лирой[/hs_card] снова в мете.",
		'post_status'  => 'publish',
		'post_author'  => $mcs_owner,
	)
);

// A paid part must never become an example: the code below sits behind a VIP lock.
wp_insert_post(
	array(
		'post_title'   => 'Закрытый гайд',
		'post_content' => "Открытая часть.\n\n[vip_locker code=\"secret\"][hs_deck_copy code=\"AAECAZ8FBPaidSecret\"][/vip_locker]",
		'post_status'  => 'publish',
		'post_author'  => $mcs_owner,
	)
);

// A deck for [hs_deck], [hs_deck_group] and the deck code examples.
if ( post_type_exists( 'hs_deck' ) ) {
	$mcs_deck = wp_insert_post(
		array(
			'post_title'  => 'Контроль-жрец',
			'post_type'   => 'hs_deck',
			'post_status' => 'publish',
			'post_author' => $mcs_owner,
		)
	);
	update_post_meta( $mcs_deck, '_deck_code', 'AAECAa0GBsUEyQbLBPvIBK7SBObSBAyhBNMK0wrnC9MV' );
}

// Pictures for galleries, carousels and captions.
require_once ABSPATH . 'wp-admin/includes/image.php';
$mcs_images = array();
foreach ( array( 'w-logo-blue.png', 'w-logo-blue-white-bg.png', 'wpspin-2x.gif' ) as $mcs_index => $mcs_file ) {
	$mcs_source = ABSPATH . 'wp-includes/images/' . $mcs_file;
	if ( ! is_readable( $mcs_source ) ) {
		continue;
	}
	$mcs_upload = wp_upload_bits( 'gallery-' . $mcs_index . '-' . $mcs_file, null, (string) file_get_contents( $mcs_source ) );
	if ( ! empty( $mcs_upload['error'] ) ) {
		continue;
	}
	$mcs_type     = wp_check_filetype( $mcs_upload['file'] );
	$mcs_images[] = wp_insert_attachment(
		array(
			'post_mime_type' => (string) $mcs_type['type'],
			'post_title'     => 'Картинка ' . ( $mcs_index + 1 ),
			'post_status'    => 'inherit',
		),
		$mcs_upload['file']
	);
}
foreach ( $mcs_images as $mcs_image ) {
	wp_update_attachment_metadata( $mcs_image, wp_generate_attachment_metadata( $mcs_image, (string) get_attached_file( $mcs_image ) ) );
}

// A menu for [su_menu].
$mcs_menu = wp_create_nav_menu( 'Главное меню' );
if ( ! is_wp_error( $mcs_menu ) ) {
	wp_update_nav_menu_item(
		$mcs_menu,
		0,
		array(
			'menu-item-title'  => 'Колоды',
			'menu-item-url'    => home_url( '/decks/' ),
			'menu-item-status' => 'publish',
		)
	);
}

// A writer who can only edit posts (contributor): sees the gallery, not the settings.
$mcs_password = wp_generate_password( 24, false );
$mcs_writer   = wp_insert_user(
	array(
		'user_login' => 'gallery-writer',
		'user_pass'  => $mcs_password,
		'user_email' => 'gallery-writer@example.invalid',
		'role'       => 'contributor',
	)
);

wp_cache_flush();
echo wp_json_encode(
	array(
		'tags'   => array_values( array_map( 'strval', array_keys( (array) $shortcode_tags ) ) ),
		'writer' => array(
			'login'    => 'gallery-writer',
			'password' => is_wp_error( $mcs_writer ) ? '' : $mcs_password,
		),
		'images' => $mcs_images,
	),
	JSON_UNESCAPED_UNICODE
);
