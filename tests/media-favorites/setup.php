<?php
/**
 * Integration fixture: a classic-editor article, two images and a second (editor) account.
 *
 * Run through `wp eval-file`; prints the fixture JSON consumed by browser.mjs.
 *
 * @package Manacost
 */

require_once ABSPATH . 'wp-admin/includes/image.php';

$hs_fav_admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ?: 'integration-admin' );
$hs_fav_post  = wp_insert_post(
	array(
		'post_title'   => 'Избранное медиатеки',
		'post_content' => 'Текст статьи.',
		'post_status'  => 'draft',
		'post_author'  => $hs_fav_admin ? $hs_fav_admin->ID : 1,
	),
	true
);

$hs_fav_images = array();
foreach ( array( 'hs-fav-star', 'hs-fav-plain' ) as $hs_fav_name ) {
	$hs_fav_upload = wp_upload_bits( $hs_fav_name . '.png', null, (string) file_get_contents( ABSPATH . 'wp-includes/images/w-logo-blue.png' ) );
	if ( ! empty( $hs_fav_upload['error'] ) ) {
		fwrite( STDERR, (string) $hs_fav_upload['error'] );
		exit( 1 );
	}
	$hs_fav_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => $hs_fav_name,
			'post_status'    => 'inherit',
		),
		$hs_fav_upload['file'],
		0,
		true
	);
	if ( is_wp_error( $hs_fav_id ) ) {
		fwrite( STDERR, $hs_fav_id->get_error_message() );
		exit( 1 );
	}
	wp_update_attachment_metadata( $hs_fav_id, wp_generate_attachment_metadata( $hs_fav_id, $hs_fav_upload['file'] ) );
	$hs_fav_images[ $hs_fav_name ] = $hs_fav_id;
}

// A second account proves the list is shared, not per user.
$hs_fav_password = wp_generate_password( 24, false );
$hs_fav_editor   = wp_insert_user(
	array(
		'user_login' => 'favorites-editor-' . wp_generate_password( 6, false ),
		'user_pass'  => $hs_fav_password,
		'user_email' => 'favorites-editor-' . wp_generate_password( 6, false ) . '@example.test',
		'role'       => 'editor',
	)
);
if ( is_wp_error( $hs_fav_post ) || is_wp_error( $hs_fav_editor ) ) {
	fwrite( STDERR, 'fixture failed' );
	exit( 1 );
}

echo wp_json_encode(
	array(
		'post'     => $hs_fav_post,
		'star'     => $hs_fav_images['hs-fav-star'],
		'plain'    => $hs_fav_images['hs-fav-plain'],
		'editor'   => get_userdata( $hs_fav_editor )->user_login,
		'password' => $hs_fav_password,
	)
);
