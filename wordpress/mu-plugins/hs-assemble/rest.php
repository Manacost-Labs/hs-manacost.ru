<?php
/**
 * Read public card combinations from a bounded set of known selections.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** No submitted data, credentials, or personalised results. */
final class HS_Assemble_Rest {
	/** Register the read-only selection route. */
	public static function register(): void {
		register_rest_route(
			'hs-assemble/v1',
			'/cards/(?P<format>standard|wild)/(?P<card>[A-Za-z0-9_]{2,40})/(?P<base>top|[1-9][0-9]{0,11})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'read' ),
			)
		);
	}

	/**
	 * Use only route captures. Query parameters cannot override them.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read( WP_REST_Request $request ) {
		$params = $request->get_url_params();
		$format = $params['format'];
		$id     = $params['card'];
		$base   = $params['base'];
		$known  = ! HS_Assemble_Page::disabled() && isset( HS_Assemble_Sync::catalog( $format )[ $id ] );
		$top    = $known ? HS_Assemble_Sync::stored( $format, $id ) : null;
		if ( ! $top || ( 'top' !== $base && ! in_array( (int) $base, array_column( $top['bases'], 'dbf' ), true ) ) ) {
			return new WP_Error( 'hs_assemble_unknown', 'Вариант не найден.', array( 'status' => 404 ) );
		}
		$data = HS_Assemble_Sync::selection( $format, $id, $base );
		if ( null === $data ) {
			return new WP_Error( 'hs_assemble_unavailable', 'Не удалось получить варианты.', array( 'status' => 503 ) );
		}
		return new WP_REST_Response( HS_Assemble_Render::pictures( $data ) );
	}
}
