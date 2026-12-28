<?php
/**
 * Public reader-profile shell.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/platform-icons.php';
// A release copies this file a moment before the new one.
if ( is_readable( __DIR__ . '/profile-look.php' ) ) {
	require_once __DIR__ . '/profile-look.php';
}

/**
 * Render an anonymous shell without looking up a WordPress reader.
 *
 * @param string $id Public profile number, or a legacy opaque UUID.
 */
function hs_reader_public_profile_shell( string $id ): string {
	if ( ! function_exists( 'hs_reader_profile_hero' ) ) {
		return '';
	}
	$numbered = 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/', $id );
	if ( ! $numbered && ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id ) ) {
		return '';
	}
	return '<section class="mc-reader-ui mc-profile mc-public-profile" data-mc-public-profile data-loading ' . ( $numbered ? 'data-reader-number' : 'data-reader-id' ) . '="' . esc_attr( $id ) . '" data-default-avatar-url="' . esc_attr( hs_manacost_reader_default_avatar_url() ) . '" data-class-icon-base="/wp-content/mu-plugins/hs-manacost-reader/class-icons/">'
		. '<p class="mc-reader__favorites-status" data-public-profile-status role="status" aria-live="polite">' . esc_html__( 'Загружаем профиль…', 'hs-manacost-reader' ) . '</p>'
		. '<div data-public-profile-content>' . hs_reader_profile_hero( 'public', 'mc-public-profile-title' )
		. '<section data-public-profile-feed aria-labelledby="mc-public-profile-feed-title" hidden><h2 class="mc-profile__heading" id="mc-public-profile-feed-title">' . esc_html__( 'Последние комментарии', 'hs-manacost-reader' ) . ' <em data-public-profile-comments></em></h2>'
		. '<p class="mc-reader__favorites-status" data-public-profile-feed-empty hidden>' . esc_html__( 'Пока без комментариев.', 'hs-manacost-reader' ) . '</p><ol class="mc-profile__posts" data-public-profile-recent></ol></section></div></section>';
}

/**
 * Page of one reader: the public profile for everyone, the whole account for its owner.
 *
 * The HTML is the same for all visitors. The page script asks the Reader service who is
 * looking and opens one of the two views; until then only the empty header is visible.
 *
 * @param int $number Public profile number.
 */
function hs_reader_profile_page( int $number ): string {
	if ( ! function_exists( 'hs_manacost_reader_account_workspace' ) || ! function_exists( 'hs_reader_profile_hero' ) ) {
		return '';
	}
	return '<div data-profile-page="' . esc_attr( (string) $number ) . '" data-profile-view="pending">'
		. hs_reader_public_profile_shell( (string) $number ) . hs_manacost_reader_account_workspace() . '</div>';
}
