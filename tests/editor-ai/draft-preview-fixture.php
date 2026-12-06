<?php
/** Creates a disposable WordPress author and their unpublished preview fixture. */
if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Loopback fixture only.' );
}
$pass = getenv( 'WP_TEST_ADMIN_PASSWORD' );
if ( ! $pass ) {
	throw new RuntimeException( 'Missing disposable login fixture.' );
}
$existing = get_user_by( 'login', 'ai-preview-author' );
$author   = $existing ? $existing->ID : wp_insert_user(
	array(
		'user_login' => 'ai-preview-author',
		'user_pass'  => $pass,
		'role'       => 'author',
	)
);
if ( is_wp_error( $author ) ) {
	throw new RuntimeException( 'Unable to create preview author.' );
}
if ( $existing ) {
	wp_set_password( $pass, $author );
}
$post = wp_insert_post(
	array(
		'post_title'   => 'Shared draft fixture',
		'post_content' => '<p>Shared draft fixture body</p>',
		'post_status'  => 'draft',
		'post_author'  => $author,
	),
	true
);
if ( is_wp_error( $post ) ) {
	throw new RuntimeException( 'Unable to create preview draft.' );
}
echo $post;
