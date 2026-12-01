<?php
/**
 * Public suggestion endpoint: GET /wp-json/hs-search/v1/suggest?q=…&type=all|posts|decks&page=N.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves the same JSON from a fast path (before plugins and the theme load) and from a regular REST route.
 *
 * @phpstan-import-type Hit from HS_Search_Engine
 */
final class HS_Search_Api {

	public const PATH       = '/wp-json/hs-search/v1/suggest';
	private const NS        = 'hs-search/v1';
	private const PAGE_SIZE = 8;
	private const PREVIEW   = array(
		'term' => 3,
		'post' => 6,
		'deck' => 6,
	);

	/** REST route, used when the fast path is skipped (for example ?rest_route= requests). */
	public static function register(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route(
					self::NS,
					'/suggest',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => array( self::class, 'rest' ),
						'args'                => array(
							'q'    => array(
								'type'     => 'string',
								'required' => true,
							),
							'type' => array(
								'type' => 'string',
								'enum' => array( 'all', 'posts', 'decks' ),
							),
							'page' => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 50,
							),
						),
					)
				);
			}
		);
	}

	/**
	 * REST callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function rest( WP_REST_Request $request ): WP_REST_Response {
		$response = new WP_REST_Response( self::answer( (string) $request->get_param( 'q' ), (string) ( $request->get_param( 'type' ) ?? 'all' ), (int) ( $request->get_param( 'page' ) ?? 1 ) ) );
		foreach ( self::headers() as $name => $value ) {
			$response->header( $name, $value );
		}
		return $response;
	}

	/** Answers GET requests to PATH while mu-plugins load: no plugins, theme or rewrite rules are needed. */
	public static function maybe_serve_early(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( 'GET' !== $method || self::PATH !== untrailingslashit( (string) wp_parse_url( $uri, PHP_URL_PATH ) ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only search.
		$query = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all';
		$page  = isset( $_GET['page'] ) ? absint( $_GET['page'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		status_header( 200 );
		foreach ( self::headers() + array( 'X-HS-Search' => 'early' ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo wp_json_encode( self::answer( $query, $type, $page ) );
		exit;
	}

	/**
	 * Response body. «all» is the dropdown preview; posts/decks are paged lists for one tab.
	 *
	 * @param string $query Raw query.
	 * @param string $type  all|posts|decks.
	 * @param int    $page  Page for posts/decks.
	 * @return array<string, mixed>
	 */
	public static function answer( string $query, string $type, int $page ): array {
		$query = trim( mb_substr( wp_strip_all_tags( $query ), 0, HS_Search_Engine::MAX_QUERY ) );
		$page  = min( 50, max( 1, $page ) );
		$out   = array(
			'q'       => $query,
			'ready'   => HS_Search_Index::ready(),
			'used'    => '',
			'all_url' => '/?s=' . rawurlencode( $query ),
		);
		if ( ! $out['ready'] ) {
			return $out;
		}
		if ( 'posts' === $type || 'decks' === $type ) {
			$result       = HS_Search_Engine::search( $query, 'posts' === $type ? 'post' : 'deck', self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE );
			$out['used']  = $result['used'];
			$out[ $type ] = array_map( array( self::class, 'item' ), $result['items'] );
			$out['total'] = $result['total'];
			$out['more']  = $result['total'] > $page * self::PAGE_SIZE;
			return $out;
		}
		$counts = array();
		foreach ( array(
			'sections' => 'term',
			'posts'    => 'post',
			'decks'    => 'deck',
		) as $group => $kind ) {
			$result           = HS_Search_Engine::search( $query, $kind, self::PREVIEW[ $kind ] );
			$out[ $group ]    = array_map( array( self::class, 'item' ), $result['items'] );
			$counts[ $group ] = $result['total'];
			if ( '' === $out['used'] && '' !== $result['used'] && 'term' !== $kind ) {
				$out['used'] = $result['used'];
			}
		}
		$out['counts'] = $counts;
		return $out;
	}

	/**
	 * Public fields of one hit.
	 *
	 * @param array<string, mixed> $hit Hit.
	 * @phpstan-param Hit $hit
	 * @return array<string, string>
	 */
	public static function item( array $hit ): array {
		$date = 'term' === $hit['kind'] ? '' : (string) mysql2date( 'j.m.Y', $hit['published'], false );
		return array(
			'title' => $hit['title'],
			'url'   => $hit['url'],
			'thumb' => $hit['thumb'],
			'label' => $hit['label'],
			'date'  => $date,
		);
	}

	/**
	 * Response headers: short public caching, never indexed.
	 *
	 * @return array<string, string>
	 */
	private static function headers(): array {
		return array(
			'Content-Type'           => 'application/json; charset=UTF-8',
			'Cache-Control'          => 'public, max-age=120',
			'X-Robots-Tag'           => 'noindex',
			'X-Content-Type-Options' => 'nosniff',
		);
	}
}
