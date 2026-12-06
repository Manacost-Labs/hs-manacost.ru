<?php
// Final state after the browser scenario: nothing deleted, author decks stay in the hidden pool,
// administrators keep the locked capabilities and the roles screen writes landed.
function roles_verify( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'ok - ' . $message . "\n";
}

$fixture = get_option( 'hs_roles_fixture' );
$browser = json_decode( (string) file_get_contents( '/var/www/html/.integration/hs-roles-browser.json' ), true );
roles_verify( is_array( $fixture ) && is_array( $browser ), 'Fixture and browser report are readable' );

foreach ( array( 'own_post' => 'publish', 'own_draft' => 'draft', 'own_deck' => 'publish', 'own_deck_live' => 'publish', 'own_image' => 'inherit' ) as $key => $status ) {
	roles_verify( get_post_field( 'post_status', (int) $fixture[ $key ] ) === $status, "$key was neither deleted nor trashed" );
}
foreach ( array( 'own_deck', 'own_deck_live', 'own_deck_quick', 'own_deck_rest' ) as $key ) {
	roles_verify( '1' === get_post_meta( (int) $fixture[ $key ], '_hide_from_feed', true ), "$key stays in the hidden pool after the author's forced saves" );
}
$created = (int) ( $browser['rest_created_deck'] ?? 0 );
roles_verify( $created > 0 && 'hs_deck' === get_post_type( $created ) && '1' === get_post_meta( $created, '_hide_from_feed', true ), 'A deck the author creates through REST lands in the hidden pool' );
roles_verify( (int) get_post_field( 'post_author', $created ) === (int) get_user_by( 'login', 'roles-author' )->ID, 'The REST deck belongs to the author' );
roles_verify( '0' === get_post_meta( (int) $fixture['admin_deck'], '_hide_from_feed', true ), 'An administrator without the feed capability still publishes a deck to the feed' );

$admin = get_role( 'administrator' );
foreach ( HS_Roles_Caps::ADMIN_LOCKED as $cap ) {
	roles_verify( $admin->has_cap( $cap ), "Administrator keeps $cap" );
}
roles_verify( get_role( 'roles_manager' )->has_cap( 'manage_options' ), 'The self-lockout attempt was not saved' );
roles_verify( null === get_role( (string) $browser['deleted_role'] ), 'The empty test role was deleted' );
$clone = get_role( (string) $browser['clone_role'] );
roles_verify( null !== $clone && ! empty( $clone->capabilities[ HS_Roles_Caps::WORKSPACE ] ) && empty( $clone->capabilities[ HS_Roles_Caps::FEED ] ), 'The clone of «Автор» carries its workspace rules' );
roles_verify( 'Проверочная роль' === ( wp_roles()->roles[ (string) $browser['renamed_role'] ]['name'] ?? '' ) && get_role( (string) $browser['renamed_role'] )->has_cap( 'upload_files' ), 'Rename and the ticked capability were saved' );
roles_verify( null !== get_role( 'author' ) && null !== get_role( 'roles_manager' ), 'Built-in and occupied roles survive delete attempts' );
echo "Roles verify: PASS\n";
