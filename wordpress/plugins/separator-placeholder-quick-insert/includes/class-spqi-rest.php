<?php
/**
 * REST routes for the editor pickers and the lightbox button.
 *
 * @package SPQI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes under spqi/v1.
 *
 * - GET  /items: every section with its images, for the editor pickers (edit_posts).
 * - GET  /sections: section names and sizes, optionally whether an image is already in each (manage_options).
 * - POST /sections/<key>/items: add one image to a section; repeating the request changes nothing (manage_options).
 *
 * Cookie-authenticated requests carry the core `wp_rest` nonce; without it WordPress treats the
 * request as anonymous and the capability check fails.
 */
class SPQI_REST {

	const NAMESPACE_V1 = 'spqi/v1';

	/** Section key pattern: built-in names and generated keys (same as in the route). */
	const KEY_PATTERN = '[a-z0-9_-]{1,40}';

	/** Hook route registration. */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * `url` argument. Core validates only the value get_param() returns but sanitizes the value in every
	 * source (JSON, body, query, defaults), and both happen before permission_callback: `?url[]=x` next
	 * to a valid body `url` must turn into a 400, never reach esc_url_raw() as an array.
	 *
	 * @param mixed           $value   Value from one source.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return string|WP_Error
	 */
	public static function sanitize_url_arg( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		return is_string( $value ) ? esc_url_raw( $value ) : '';
	}

	/**
	 * `attachment_id` argument, checked in every source like `url`.
	 *
	 * @param mixed           $value   Value from one source.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return int|WP_Error
	 */
	public static function sanitize_attachment_arg( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		return is_scalar( $value ) ? absint( $value ) : 0;
	}

	/**
	 * Whether the current user may change sections.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( SPQI_Store::CAPABILITY );
	}

	/** Register the routes. */
	public function routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/sections',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sections' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'attachment_id' => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'default'           => 0,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( __CLASS__, 'sanitize_attachment_arg' ),
					),
					'url'           => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( __CLASS__, 'sanitize_url_arg' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/sections/(?P<key>[a-z0-9_-]{1,40})/items',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_item' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'key'           => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^' . self::KEY_PATTERN . '$',
					),
					'attachment_id' => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'default'           => 0,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( __CLASS__, 'sanitize_attachment_arg' ),
					),
					'url'           => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( __CLASS__, 'sanitize_url_arg' ),
					),
				),
			)
		);
	}

	/**
	 * Every section with its images. The four legacy keys stay for older picker code.
	 *
	 * @return WP_REST_Response
	 */
	public function get_items() {
		$sections = array();
		foreach ( SPQI_Store::sections() as $section ) {
			$sections[] = array(
				'key'         => $section['key'],
				'label'       => $section['label'],
				'builtin'     => $section['builtin'],
				'description' => $section['description'],
				'items'       => SPQI_Store::get_items( $section['key'] ),
			);
		}
		$by_key = array_column( $sections, 'items', 'key' );

		return rest_ensure_response(
			array(
				'separators'   => $by_key['separators'],
				'placeholders' => $by_key['placeholders'],
				'misc'         => $by_key['misc'],
				'preview'      => $by_key['preview'],
				'descriptions' => SPQI_Store::get_descriptions(),
				'sections'     => $sections,
			)
		);
	}

	/**
	 * Resolve the image the administrator sees.
	 *
	 * The URL of the shown picture wins (local upload path first, then previously
	 * imported external source URL); the `wp-image-N` ID from the article markup is
	 * the fallback when the URL is not yet known to the media library.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int Attachment ID or 0.
	 */
	private function resolve_attachment( WP_REST_Request $request ) {
		$url = (string) $request->get_param( 'url' );
		if ( '' !== $url ) {
			$id = SPQI_Store::attachment_id_from_url( $url );
			if ( $id ) {
				return $id;
			}
			$id = SPQI_Store::attachment_id_from_source_url( $url );
			if ( $id ) {
				return $id;
			}
		}
		$id = absint( $request->get_param( 'attachment_id' ) );
		return $id && SPQI_Store::is_image_attachment( $id ) ? $id : 0;
	}

	/**
	 * Section names and sizes; with an image, also whether each section already holds it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_sections( WP_REST_Request $request ) {
		$attachment = $this->resolve_attachment( $request );
		$sections   = array();
		foreach ( SPQI_Store::sections() as $section ) {
			$sections[] = array(
				'key'      => $section['key'],
				'label'    => $section['label'],
				'builtin'  => $section['builtin'],
				'count'    => $section['count'],
				'contains' => $attachment ? in_array( $attachment, SPQI_Store::get_ids( $section['key'] ), true ) : false,
			);
		}
		$response = rest_ensure_response(
			array(
				'attachment_id' => $attachment,
				'sections'      => $sections,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Add one image to a section.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_item( WP_REST_Request $request ) {
		$key = (string) $request->get_param( 'key' );
		if ( ! SPQI_Store::is_section( $key ) ) {
			return new WP_Error( 'spqi_unknown_section', __( 'Секция не найдена. Обновите страницу.', 'spqi' ), array( 'status' => 404 ) );
		}
		$attachment = $this->resolve_attachment( $request );
		if ( ! $attachment ) {
			$url = (string) $request->get_param( 'url' );
			if ( '' === $url ) {
				return new WP_Error( 'spqi_not_image', __( 'Не удалось найти это изображение в медиатеке.', 'spqi' ), array( 'status' => 400 ) );
			}
			$imported = SPQI_Store::import_external_image( $url );
			if ( is_wp_error( $imported ) ) {
				return $imported;
			}
			$attachment = (int) $imported;
		}
		$status = SPQI_Store::add_id( $key, $attachment );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		$section  = SPQI_Store::section( $key );
		$response = rest_ensure_response(
			array(
				'status'        => $status,
				'attachment_id' => $attachment,
				'section'       => array(
					'key'   => $key,
					'label' => $section ? $section['label'] : $key,
					'count' => $section ? $section['count'] : 0,
				),
			)
		);
		$response->set_status( 'added' === $status ? 201 : 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
