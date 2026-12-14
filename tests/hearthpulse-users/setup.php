<?php
// Disposable fixture for the integration WordPress (never production): an editor who must be refused.
$password = (string) getenv( 'WP_HP_USERS_PASSWORD' );
if ( strlen( $password ) < 20 ) {
	throw new RuntimeException( 'WP_HP_USERS_PASSWORD is set' );
}
if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Integration stack runs as local' );
}
$existing = get_user_by( 'login', 'hp-editor' );
$id       = $existing ? $existing->ID : wp_insert_user(
	array(
		'user_login' => 'hp-editor',
		'user_pass'  => $password,
		'user_email' => 'hp-editor@example.invalid',
		'role'       => 'editor',
	)
);
if ( is_wp_error( $id ) ) {
	throw new RuntimeException( 'Editor created' );
}
wp_set_password( $password, (int) $id );
echo wp_json_encode( array( 'editor' => (int) $id ) );
