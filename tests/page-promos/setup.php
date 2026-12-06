<?php
/**
 * Integration fixture: an author without unfiltered_html, a draft article and the checks that need
 * WordPress itself (KSES, wpautop, revisions).
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

$password = (string) getenv( 'WP_PROMO_AUTHOR_PASSWORD' );
if ( strlen( $password ) < 20 ) {
	$fail( 'WP_PROMO_AUTHOR_PASSWORD is missing' );
}
$users = array();
foreach ( array( 'promo-author' => 'author' ) as $login => $role ) {
	$user = get_user_by( 'login', $login );
	$id   = $user ? $user->ID : wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => $password,
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		$fail( $id->get_error_message() );
	}
	wp_set_password( $password, (int) $id );
	$users[ $role ] = (int) $id;
}
if ( user_can( $users['author'], 'unfiltered_html' ) ) {
	$fail( 'The author must save through KSES' );
}

// Every block is exactly what an author may store.
foreach ( array_keys( HS_Page_Promos_Pages::PAGES ) as $key ) {
	foreach ( array_keys( HS_Page_Promos_Render::LAYOUTS ) as $layout ) {
		$html = HS_Page_Promos_Render::html( $key, $layout );
		if ( wp_kses_post( $html ) !== $html ) {
			$fail( "KSES changes $key/$layout" );
		}
	}
}

// wpautop leaves the block whole between paragraphs.
$html = HS_Page_Promos_Render::html( 'top-decks', 'banner' );
$text = wpautop( "<p>До блока.</p>\n" . $html . "\n<p>После блока.</p>" );
if ( ! str_contains( $text, $html ) || str_contains( $text, $html . '</p>' ) || str_contains( $text, '<p>' . $html ) ) {
	$fail( 'wpautop keeps the block intact' );
}

// A revision restores the exact block.
wp_set_current_user( $users['author'] );
$history = wp_insert_post(
	array(
		'post_author'  => $users['author'],
		'post_status'  => 'draft',
		'post_title'   => 'История баннера раздела',
		'post_content' => wp_slash( '<p>Абзац.</p>' . $html ),
	)
);
wp_save_post_revision( $history );
$revisions = wp_get_post_revisions( $history );
$revision  = reset( $revisions );
wp_update_post(
	array(
		'ID'           => $history,
		'post_content' => '<p>Другое содержимое.</p>',
	)
);
if ( ! $revision instanceof WP_Post ) {
	$fail( 'Revision exists' );
}
wp_restore_post_revision( $revision->ID );
if ( get_post( $history )->post_content !== '<p>Абзац.</p>' . $html ) {
	$fail( 'Revision restores the exact block' );
}
wp_delete_post( $history, true );

$draft = wp_insert_post(
	array(
		'post_author'  => $users['author'],
		'post_status'  => 'draft',
		'post_title'   => 'Статья с баннерами разделов',
		'post_content' => "<p>Первый абзац статьи о колодах.</p>\n\n<p>Второй абзац статьи о Полях сражений.</p>",
	)
);
if ( ! $draft || is_wp_error( $draft ) ) {
	$fail( 'Draft created' );
}
echo wp_json_encode(
	array(
		'draft'    => (int) $draft,
		'author'   => 'promo-author',
		'offered'  => array_keys( HS_Page_Promos_Pages::available() ),
		'held'     => array_keys( array_diff_key( HS_Page_Promos_Pages::PAGES, HS_Page_Promos_Pages::available() ) ),
	)
) . "\n";
