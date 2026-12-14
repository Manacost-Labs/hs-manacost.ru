<?php
/**
 * Card library: downloading and storing card art files (see art.php for when and what).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parallel downloads and atomic webp files.
 */
final class HS_Card_Library_Art_Files {

	private const MAX_BYTES = 1572864;
	private const QUALITY   = 80;

	/** Largest side of a picture accepted for decoding (card renders are at most 512 × 776). */
	private const MAX_SIDE = 2048;

	/**
	 * Temporary files of this request, removed at shutdown if a failure (even a fatal one) left them.
	 *
	 * @var array<string, true>
	 */
	private static array $temps = array();

	/**
	 * Bodies of several pictures fetched at once ('' for a failure).
	 *
	 * @param array<string, string> $urls  Key => URL.
	 * @param string[]              $hosts Hosts allowed.
	 * @return array<string, string>
	 */
	public static function download( array $urls, array $hosts ): array {
		$bodies   = array_fill_keys( array_keys( $urls ), '' );
		$requests = array();
		foreach ( $urls as $key => $url ) {
			if ( str_starts_with( $url, 'https://' ) && in_array( wp_parse_url( $url, PHP_URL_HOST ), $hosts, true ) ) {
				$requests[ $key ] = array(
					'url'     => $url,
					'type'    => 'GET',
					'headers' => array( 'User-Agent' => 'hs-manacost-card-library' ),
				);
			}
		}
		if ( array() === $requests ) {
			return $bodies;
		}
		$options = array(
			'timeout'          => 8,
			'connect_timeout'  => 4,
			'follow_redirects' => false,
			'max_bytes'        => self::MAX_BYTES,
		);
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			$responses = \WpOrg\Requests\Requests::request_multiple( $requests, $options );
		} else {
			$responses = array();
			foreach ( $requests as $key => $request ) {
				$response          = wp_safe_remote_get(
					$request['url'],
					array(
						'timeout'             => 8,
						'redirection'         => 0,
						'limit_response_size' => self::MAX_BYTES,
					)
				);
				$responses[ $key ] = is_wp_error( $response ) ? null : (object) array(
					'status_code' => (int) wp_remote_retrieve_response_code( $response ),
					'body'        => (string) wp_remote_retrieve_body( $response ),
				);
			}
		}
		foreach ( $responses as $key => $response ) {
			if ( is_object( $response ) && 200 === (int) ( $response->status_code ?? 0 ) && is_string( $response->body ?? null ) && strlen( $response->body ) < self::MAX_BYTES ) {
				$bodies[ $key ] = $response->body;
			}
		}
		return $bodies;
	}

	/**
	 * Store a downloaded picture as webp: webp as is, PNG and JPEG through the image editor.
	 *
	 * @param string     $file Target file.
	 * @param string     $body Downloaded bytes.
	 * @param int[]|null $crop x, y, width, height to keep (converted pictures only).
	 */
	public static function store( string $file, string $body, ?array $crop ): bool {
		// The size is read from the header before anything decodes the picture.
		$size = getimagesizefromstring( $body );
		if ( ! is_array( $size ) || $size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE ) {
			return false;
		}
		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}
		// A dotted name in the same folder: never served as a picture, renamed into place when whole.
		$temp = self::temp( dirname( $file ) . '/.' . basename( $file, '.webp' ) . '-' . wp_generate_password( 6, false ) . '.webp' );
		if ( str_starts_with( $body, 'RIFF' ) && 'WEBP' === substr( $body, 8, 4 ) ) {
			$ok = false !== file_put_contents( $temp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- file inside the library's uploads folder.
		} elseif ( str_starts_with( $body, "\x89PNG" ) || str_starts_with( $body, "\xFF\xD8" ) ) {
			$ok = self::convert( $body, str_starts_with( $body, "\x89PNG" ) ? 'png' : 'jpg', $temp, $crop );
		} else {
			$ok = false;
		}
		// The file appears whole or not at all: readers never see half a picture.
		$ok = $ok && is_file( $temp ) && filesize( $temp ) > 0 && rename( $temp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace inside uploads.
		if ( ! $ok && is_file( $temp ) ) {
			wp_delete_file( $temp );
		}
		return $ok;
	}

	/**
	 * Convert PNG or JPEG bytes to a webp file.
	 *
	 * @param string     $body Bytes.
	 * @param string     $ext  png or jpg.
	 * @param string     $file Target.
	 * @param int[]|null $crop x, y, width, height to keep.
	 */
	private static function convert( string $body, string $ext, string $file, ?array $crop = null ): bool {
		$source = self::temp( substr( $file, 0, -5 ) . '.' . $ext );
		if ( false === file_put_contents( $source, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary file inside the library's uploads folder.
			return false;
		}
		try {
			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/webp' ) ) {
				return false;
			}
			$editor->set_quality( self::QUALITY );
			if ( null !== $crop && is_wp_error( $editor->crop( $crop[0], $crop[1], $crop[2], $crop[3] ) ) ) {
				return false;
			}
			$saved = $editor->save( $file, 'image/webp' );
			return ! is_wp_error( $saved ) && $saved['path'] === $file && is_file( $file );
		} finally {
			wp_delete_file( $source );
		}
	}

	/**
	 * Remember a temporary file; one shutdown handler removes whatever is left.
	 *
	 * @param string $path Temporary file.
	 */
	private static function temp( string $path ): string {
		if ( array() === self::$temps ) {
			register_shutdown_function( array( self::class, 'clean' ) );
		}
		self::$temps[ $path ] = true;
		return $path;
	}

	/** Remove temporary files a failed conversion or an aborted request left behind. */
	public static function clean(): void {
		foreach ( array_keys( self::$temps ) as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		self::$temps = array();
	}
}
