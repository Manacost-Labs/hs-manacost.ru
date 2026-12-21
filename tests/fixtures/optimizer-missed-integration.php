<?php
/** Real-database check of the optimizer's missed-upload sweep; disposable localhost only. */
declare(strict_types=1);

if ( 'local' !== wp_get_environment_type() || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'Local optimizer fixture only.' );
}

( static function (): void {
	$option  = 'hs_local_image_optimizer_enabled';
	$hook    = 'hs_local_image_optimizer_process_attachment';
	$queued  = '_hs_local_image_optimizer_queued_at';
	$enabled = get_option( $option );
	$add     = static function ( string $age, string $mime, array $meta = array() ): int {
		// Import scripts insert attachments this way, without generating metadata.
		$id = wp_insert_attachment(
			array(
				'post_title'     => 'optimizer-missed-fixture',
				'post_mime_type' => $mime,
				'post_date'      => wp_date( 'Y-m-d H:i:s', strtotime( $age ) ),
			),
			'2026/12/optimizer-missed-fixture.jpg'
		);
		foreach ( $meta as $key ) {
			update_post_meta( $id, $key, time() );
		}
		return $id;
	};

	$missed = array( $add( '-1 hour', 'image/jpeg' ), $add( '-6 days', 'image/png' ) );
	$others = array(
		'fresh'     => $add( '-1 minute', 'image/jpeg' ),
		'archive'   => $add( '-90 days', 'image/jpeg' ),
		'processed' => $add( '-1 hour', 'image/jpeg', array( '_hs_local_image_optimizer_finished_at' ) ),
		'webp'      => $add( '-1 hour', 'image/webp' ),
	);

	try {
		update_option( $option, 'yes' );
		HS_Local_Image_Optimizer_WordPress::requeue_lost_attachments();
		foreach ( $missed as $id ) {
			hs_integration_assert( (int) get_post_meta( $id, $queued, true ) > 0, 'upload that skipped the optimizer queue was not recovered' );
		}
		foreach ( $others as $case => $id ) {
			hs_integration_assert( '' === get_post_meta( $id, $queued, true ), "optimizer sweep queued an ineligible upload: {$case}" );
		}
	} finally {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
		wp_unschedule_hook( $hook );
		foreach ( array_merge( $missed, array_values( $others ) ) as $id ) {
			wp_delete_attachment( $id, true );
		}
		false === $enabled ? delete_option( $option ) : update_option( $option, $enabled );
	}
} )();
