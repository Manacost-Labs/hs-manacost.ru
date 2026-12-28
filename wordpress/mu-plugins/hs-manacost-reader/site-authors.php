<?php
/**
 * Site authors among the readers: the number of a public profile in the WordPress user card.
 *
 * Reader accounts are not WordPress accounts, so an administrator names the profile of each author by hand.
 * The number gives a mark beside the name and no rights.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

const HS_READER_AUTHOR_NUMBER = 'hs_reader_author_number';

/** Register the field of the user card. */
function hs_reader_site_authors_boot(): void {
	add_action( 'show_user_profile', 'hs_reader_author_field' );
	add_action( 'edit_user_profile', 'hs_reader_author_field' );
	add_action( 'personal_options_update', 'hs_reader_author_save' );
	add_action( 'edit_user_profile_update', 'hs_reader_author_save' );
	add_action( 'user_profile_update_errors', 'hs_reader_author_errors' );
}

/**
 * Read a profile number from "12", "ID 12" or a copied profile address.
 *
 * @param string $value Text of the field.
 * @return int|null Profile number, 0 for an empty field or null for anything else.
 */
function hs_reader_author_number( string $value ): ?int {
	$value = trim( $value );
	if ( '' === $value ) {
		return 0;
	}
	return preg_match( '~\A(?:(?:https://hs-manacost\.ru)?/account/id|id\s*)?([1-9][0-9]{0,9})/?\z~i', $value, $found ) ? (int) $found[1] : null;
}

/** Submitted text of the field, or null when the form did not have it. */
function hs_reader_author_submitted(): ?string {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checks the user form before both callers; the save checks it again.
	$value = isset( $_POST[ HS_READER_AUTHOR_NUMBER ] ) ? sanitize_text_field( wp_unslash( $_POST[ HS_READER_AUTHOR_NUMBER ] ) ) : null;
	return current_user_can( 'edit_users' ) ? $value : null;
}

/**
 * Print the field for those who manage users.
 *
 * @param WP_User $user Opened user.
 */
function hs_reader_author_field( WP_User $user ): void {
	if ( ! current_user_can( 'edit_users' ) ) {
		return;
	}
	$number = (int) get_user_meta( $user->ID, HS_READER_AUTHOR_NUMBER, true );
	echo '<h2>Профиль на сайте</h2><table class="form-table" role="presentation"><tr><th><label for="' . esc_attr( HS_READER_AUTHOR_NUMBER ) . '">ID профиля</label></th><td>'
		. '<input type="text" class="regular-text" id="' . esc_attr( HS_READER_AUTHOR_NUMBER ) . '" name="' . esc_attr( HS_READER_AUTHOR_NUMBER ) . '" value="' . esc_attr( $number ? (string) $number : '' ) . '" aria-describedby="' . esc_attr( HS_READER_AUTHOR_NUMBER ) . '-help">'
		. '<p class="description" id="' . esc_attr( HS_READER_AUTHOR_NUMBER ) . '-help">Номер из личного кабинета автора, например 12. С ним у автора появится значок «Автор» в комментариях и профиле, обычно в течение 10 минут.</p></td></tr></table>';
}

/**
 * Explain a value that is not a profile number.
 *
 * @param WP_Error $errors Errors of the user form.
 */
function hs_reader_author_errors( WP_Error $errors ): void {
	$value = hs_reader_author_submitted();
	if ( null !== $value && null === hs_reader_author_number( $value ) ) {
		$errors->add( HS_READER_AUTHOR_NUMBER, 'ID профиля: введите номер, например 12.' );
	}
}

/**
 * Save the number; a wrong value keeps the old one.
 *
 * @param int $user_id Saved user.
 */
function hs_reader_author_save( int $user_id ): void {
	check_admin_referer( 'update-user_' . $user_id );
	$value  = hs_reader_author_submitted();
	$number = null === $value ? null : hs_reader_author_number( $value );
	if ( null === $number || ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}
	if ( 0 === $number ) {
		delete_user_meta( $user_id, HS_READER_AUTHOR_NUMBER );
	} else {
		update_user_meta( $user_id, HS_READER_AUTHOR_NUMBER, $number );
	}
}

/**
 * Profile numbers of the users who may still write for the site.
 *
 * @return list<int>
 */
function hs_reader_site_author_numbers(): array {
	$numbers = array();
	$users   = get_users(
		array(
			'meta_key' => HS_READER_AUTHOR_NUMBER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A dozen rows, read once in ten minutes.
			'number'   => 200,
		)
	);
	foreach ( $users as $user ) {
		$number = (int) get_user_meta( $user->ID, HS_READER_AUTHOR_NUMBER, true );
		if ( $number > 0 && user_can( $user, 'edit_posts' ) ) {
			$numbers[ $number ] = true;
		}
	}
	return array_keys( $numbers );
}
