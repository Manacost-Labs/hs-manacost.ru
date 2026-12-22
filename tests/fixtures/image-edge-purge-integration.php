<?php
/** Real WordPress and scheduler check of the image edge purge; disposable localhost only. */
declare(strict_types=1);

if ( 'local' !== wp_get_environment_type() || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'Local image purge fixture only.' );
}

( static function (): void {
	$hook    = 'manacost_cache_purge_images';
	$options = array(
		'manacost_reverse_proxy_purge_endpoints' => 'https://edge.fixture.invalid/purge',
		'manacost_reverse_proxy_purge_token'     => 'fixture-token',
	);
	$saved   = array_map( 'get_option', array_combine( array_keys( $options ), array_keys( $options ) ) );
	$sent    = array();
	$edge    = static function ( $response, array $args, string $url ) use ( &$sent ) {
		if ( ! str_contains( $url, 'edge.fixture.invalid' ) ) {
			return $response;
		}
		$sent[] = $args['body']['urls'] ?? '';
		return array(
			'headers'  => array(),
			'body'     => '{"ok":true,"mode":"targeted","removed":1}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $edge, 10, 3 );

	try {
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
		$path = '/wp-content/uploads/2026/12/Колода-1.png';
		do_action( 'hs_local_image_optimizer_sidecars_ready', 42, array( wp_get_upload_dir()['basedir'] . '/2026/12/Колода-1.png' ) );

		$args = array( array( $path ), 0 );
		$due  = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( $hook, $args, 'manacost-cache' ) : wp_next_scheduled( $hook, $args );
		hs_integration_assert( is_int( $due ) && $due > time() + 120, 'image purge must wait until the origin sees the new sidecars' );
		hs_integration_assert( array() === $sent, 'image purge must not run inside the optimizer job' );

		do_action_ref_array( $hook, $args );
		hs_integration_assert( array( $path ) === $sent, 'image purge must send exactly the prepared image' );
	} finally {
		remove_filter( 'pre_http_request', $edge, 10 );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
		wp_unschedule_hook( $hook );
		foreach ( $saved as $name => $value ) {
			false === $value ? delete_option( $name ) : update_option( $name, $value );
		}
	}
} )();
