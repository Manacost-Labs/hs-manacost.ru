<?php
// Disposable roles fixture for the integration WordPress (never production).
// Runs through WP-CLI without a user, so the deck feed guard does not apply to these writes.
function roles_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

$password = (string) getenv( 'WP_ROLES_PASSWORD' );
roles_check( strlen( $password ) >= 20, 'WP_ROLES_PASSWORD is set' );

// Role defaults were applied once on init.
roles_check( HS_Roles_Migration::VERSION === get_option( HS_Roles_Migration::OPTION ), 'Role defaults marker stored' );
$author_caps = wp_roles()->roles['author']['capabilities'];
ksort( $author_caps );
$expected = HS_Roles_Migration::author_caps();
ksort( $expected );
roles_check( $expected === $author_caps, 'Author has exactly the defined capabilities' );
roles_check( 'Автор' === wp_roles()->roles['author']['name'], 'Author is named «Автор»' );
roles_check( get_role( 'administrator' )->has_cap( HS_Roles_Caps::FEED ) && get_role( 'editor' )->has_cap( HS_Roles_Caps::FEED ), 'Administrators and editors publish to the feed' );
roles_check( ! get_role( 'author' )->has_cap( HS_Roles_Caps::FEED ), 'Authors publish only to the hidden pool' );

// A manual edit survives later requests: the marker is not re-applied.
get_role( 'author' )->add_cap( 'hs_roles_probe' );
HS_Roles_Migration::maybe_run();
roles_check( get_role( 'author' )->has_cap( 'hs_roles_probe' ), 'Manual role edits are not overwritten' );
get_role( 'author' )->remove_cap( 'hs_roles_probe' );

// A manager role: every administrator capability, used to prove the self-lockout guard.
remove_role( 'roles_manager' );
add_role( 'roles_manager', 'Менеджер ролей', get_role( 'administrator' )->capabilities );

// Roles restored from before the release carry no feed capability: administrators must still
// publish decks to the feed (the browser saves one), and saving the role grants it back.
get_role( 'administrator' )->remove_cap( HS_Roles_Caps::FEED );
roles_check( ! get_role( 'administrator' )->has_cap( HS_Roles_Caps::FEED ), 'Administrator role restored without the feed capability' );

$users = array();
foreach ( array(
	'roles-author'  => 'author',
	'roles-other'   => 'author',
	'roles-manager' => 'roles_manager',
) as $login => $role ) {
	$existing = get_user_by( 'login', $login );
	$id       = $existing ? $existing->ID : wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => $password,
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		)
	);
	roles_check( ! is_wp_error( $id ), "User $login created" );
	wp_set_password( $password, (int) $id );
	( new WP_User( (int) $id ) )->set_role( $role );
	$users[ $login ] = (int) $id;
}
$admin = 1;
// This suite measures an exact inventory. Remove the disposable WordPress install's sample post.
$sample_post = get_page_by_path( 'hello-world', OBJECT, 'post' );
if ( $sample_post instanceof WP_Post ) {
	wp_delete_post( $sample_post->ID, true );
}
// The workspace must not allow cross-author writes even if an editor misconfigures a user.
$workspace_user = new WP_User( $users['roles-author'] );
$workspace_user->add_cap( 'edit_others_posts' );
$workspace_user->add_cap( 'edit_others_hs_decks' );
$workspace_user->add_cap( 'read_private_posts' );

$post = static function ( $author, $title, $status = 'publish', $type = 'post' ) {
	$id = wp_insert_post(
		array(
			'post_author'  => $author,
			'post_title'   => $title,
			'post_status'  => $status,
			'post_type'    => $type,
			'post_content' => '<p>' . $title . '</p>',
		),
		true
	);
	roles_check( ! is_wp_error( $id ), "Post $title created" );
	return (int) $id;
};
$code = 'AAECAf0GEsODB4KYB4ilB4mlB4qlB5GlB5OlB5SlB5WlB5alB5elB5qlB9rXB63ZB9vgB6D2B+35B4uGCAuPnwTnoASEmQfemwfenQeNvge32QeN3Aea9gfp+Qf6iQgAAA==';
$deck = static function ( $author, $title, $hidden ) use ( $post, $code ) {
	$id = $post( $author, $title, 'publish', 'hs_deck' );
	update_post_meta( $id, '_deck_code', $code );
	update_post_meta( $id, '_hide_from_feed', $hidden );
	return $id;
};
$image = static function ( $author, $name ) {
	$canvas = imagecreatetruecolor( 120, 80 );
	imagefilledrectangle( $canvas, 0, 0, 119, 79, imagecolorallocate( $canvas, 11, 58, 82 ) );
	ob_start();
	imagepng( $canvas );
	$upload = wp_upload_bits( $name . '.png', null, (string) ob_get_clean() );
	roles_check( empty( $upload['error'] ), "Image $name stored" );
	$id = wp_insert_attachment(
		array(
			'post_author'    => $author,
			'post_title'     => $name,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		),
		$upload['file']
	);
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
	return (int) $id;
};

$fixture = array(
	'users'          => array_keys( $users ),
	'own_post'       => $post( $users['roles-author'], 'Запись автора' ),
	'own_draft'      => $post( $users['roles-author'], 'Черновик автора', 'draft' ),
	'other_post'     => $post( $users['roles-other'], 'Запись другого автора' ),
	'other_draft'    => $post( $users['roles-other'], 'Чужой черновик', 'draft' ),
	'other_private'  => $post( $users['roles-other'], 'Чужая приватная статья', 'private' ),
	'other_password' => $post( $users['roles-other'], 'Статья под паролем' ),
	'other_members'  => $post( $users['roles-other'], 'Закрытая статья Members' ),
	'other_legacy'   => $post( $users['roles-other'], 'Закрытая статья старого Members' ),
	'other_link'     => $post( $users['roles-other'], 'Статья только по ссылке' ),
	'admin_post'     => $post( $admin, 'Запись администратора' ),
	'scheduled_post' => $post( $admin, 'Публичный заголовок статьи по расписанию' ),
	'own_deck'       => $deck( $users['roles-author'], 'Колода автора в пуле', '1' ),
	'own_deck_live'  => $deck( $users['roles-author'], 'Колода автора, которую редактор показал в ленте', '0' ),
	'own_deck_quick' => $deck( $users['roles-author'], 'Колода автора для быстрого редактирования', '0' ),
	'own_deck_rest'  => $deck( $users['roles-author'], 'Колода автора для правки через REST', '0' ),
	'admin_deck'     => $deck( $admin, 'Колода администратора в ленте', '0' ),
	'other_hidden'   => $deck( $users['roles-other'], 'Чужая скрытая колода', '1' ),
	'other_archive'  => $deck( $users['roles-other'], 'Архивная колода', '0' ),
	'own_image'      => $image( $users['roles-author'], 'izobrazhenie-avtora' ),
	'admin_image'    => $image( $admin, 'izobrazhenie-administratora' ),
);
wp_update_post( array( 'ID' => $fixture['other_password'], 'post_password' => 'fixture-only' ) );
wp_update_post(
	array(
		'ID'           => $fixture['other_post'],
		'post_content' => '<p>Открытый текст</p>[hs_deck id="' . $fixture['admin_deck'] . '"][hs_card id="CS2_029"]Метка карты[/hs_card][hs_bg id="BG19_010" kind="dark_gift"]Метка дара[/hs_bg][vip_locker code="fixture-vip-code"]Секрет VIP[/vip_locker]',
	)
);
wp_update_post(
	array(
		'ID'           => $fixture['admin_post'],
		'post_content' => '<p>Открытый текст Members</p>[hs_bg_game id="abcdef01"][members_not_logged_in]Секрет Members [hs_bg_game id="12345678"][/members_not_logged_in]',
	)
);
wp_update_post(
	array(
		'ID'           => $fixture['scheduled_post'],
		'post_content' => '<p>Публичный текст</p>[hs_bg_game id="facefeed"][su_scheduler years="2099"]ScheduledVisibilityCanary [hs_bg_game id="badc0ffe"][/su_scheduler]',
	)
);
update_post_meta( $fixture['other_members'], '_members_access_role', 'editor' );
update_post_meta( $fixture['other_legacy'], '_role', 'administrator' );
update_post_meta( $fixture['other_link'], '_hs_link_only', '1' );
update_post_meta( $fixture['other_archive'], '_hs_deck_archived', '1' );
update_option( 'hs_roles_fixture', $fixture, false );
echo wp_json_encode( $fixture ) . "\n";
