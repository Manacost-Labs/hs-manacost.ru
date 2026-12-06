<?php
/**
 * Integration-only probe (copied into the disposable stack, never deployed): the stored feed flag of
 * decks, so the browser scenario can check each save path right after it runs. Deck meta is not in REST.
 *
 * @package HSManacost
 */

add_action(
	'wp_ajax_hs_roles_probe',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only probe in a disposable stack.
		$ids  = array_filter( array_map( 'absint', explode( ',', isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '' ) ) );
		$flag = array();
		foreach ( $ids as $id ) {
			$flag[ $id ] = get_post_meta( $id, '_hide_from_feed', true );
		}
		wp_send_json( $flag );
	}
);
