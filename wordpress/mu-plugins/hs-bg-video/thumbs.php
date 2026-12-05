<?php
/**
 * Battlegrounds videos: local copies of video covers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Covers are copied once from i.ytimg.com into uploads as 16:9 WebP files, so the page never
 * waits for YouTube image hosts, which are slow or blocked for many readers in Russia.
 */
final class HS_BG_Video_Thumbs {

	public const DIR    = 'hs-bg-video';
	public const WIDTHS = array( 1280, 640, 320 );

	/** Best first; maxresdefault is missing for some uploads, hqdefault always exists. */
	private const SOURCES   = array( 'maxresdefault', 'sddefault', 'hqdefault' );
	private const TIMEOUT   = 8;
	private const MAX_BYTES = 2097152;
	private const QUALITY   = 80;

	/**
	 * Download the best cover of a video and store its 16:9 copies.
	 *
	 * @param string               $id       Video id.
	 * @param array<string, mixed> $previous Cover stored before; kept when the image did not change.
	 * @return array{name: string, ext: string, widths: list<int>, source: string, at: int}|null
	 */
	public static function store( string $id, array $previous = array() ): ?array {
		$dir = self::dir();
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{11}$/D', $id ) || null === $dir || ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		foreach ( self::SOURCES as $source ) {
			$response = wp_safe_remote_get(
				'https://i.ytimg.com/vi/' . $id . '/' . $source . '.jpg',
				array(
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BYTES,
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}
			$body = (string) wp_remote_retrieve_body( $response );
			$size = '' === $body ? false : getimagesizefromstring( $body );
			if ( false === $size || IMAGETYPE_JPEG !== $size[2] || $size[0] < 320 || $size[1] < 180 || strlen( $body ) >= self::MAX_BYTES ) {
				continue;
			}
			$name = $id . '-' . substr( hash( 'sha256', $body ), 0, 10 );
			if ( ( $previous['name'] ?? '' ) === $name ) {
				// Same image as before: keep the files, remember the look.
				return array(
					'name'   => $name,
					'ext'    => 'jpg' === ( $previous['ext'] ?? '' ) ? 'jpg' : 'webp',
					'widths' => array_values( array_map( 'intval', (array) ( $previous['widths'] ?? array() ) ) ),
					'source' => (string) ( $previous['source'] ?? $source ),
					'at'     => time(),
				);
			}
			$stored = self::convert( $body, $name, $dir, (int) $size[0], (int) $size[1] );
			if ( null === $stored ) {
				return null;
			}
			$stored['source'] = $source;
			if ( array() !== $previous ) {
				self::remove( $previous );
			}
			return $stored;
		}
		return null;
	}

	/**
	 * Crop letterboxed covers to 16:9 and save every width the source allows.
	 *
	 * @param string $body   JPEG bytes.
	 * @param string $name   File name stem.
	 * @param string $dir    Target directory.
	 * @param int    $width  Source width.
	 * @param int    $height Source height.
	 * @return array{name: string, ext: string, widths: list<int>, source: string, at: int}|null
	 */
	private static function convert( string $body, string $name, string $dir, int $width, int $height ): ?array {
		$temp = tempnam( get_temp_dir(), 'hs-bg-video-' );
		if ( false === $temp ) {
			return null;
		}
		if ( false === file_put_contents( $temp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary file inside the WordPress temp directory.
			wp_delete_file( $temp );
			return null;
		}
		$widths = array();
		try {
			$editor = wp_get_image_editor( $temp, array( 'mime_type' => 'image/jpeg' ) );
			if ( is_wp_error( $editor ) ) {
				return null;
			}
			$mime = $editor->supports_mime_type( 'image/webp' ) ? 'image/webp' : 'image/jpeg';
			$ext  = 'image/webp' === $mime ? 'webp' : 'jpg';
			$crop = (int) min( $height, round( $width * 9 / 16 ) );
			$wide = (int) min( $width, round( $crop * 16 / 9 ) );
			if ( true !== $editor->crop( (int) floor( ( $width - $wide ) / 2 ), (int) floor( ( $height - $crop ) / 2 ), $wide, $crop ) ) {
				return null;
			}
			$editor->set_quality( self::QUALITY );
			foreach ( self::WIDTHS as $target ) {
				if ( $target > $wide ) {
					continue;
				}
				$file = $dir . '/' . $name . '-' . $target . '.' . $ext;
				if ( is_wp_error( $editor->resize( $target, (int) round( $target * 9 / 16 ), true ) ) || is_wp_error( $editor->save( $file, $mime ) ) || ! is_file( $file ) ) {
					self::remove(
						array(
							'name'   => $name,
							'ext'    => $ext,
							'widths' => $widths,
						)
					);
					return null;
				}
				$widths[] = $target;
			}
		} finally {
			wp_delete_file( $temp );
		}
		if ( array() === $widths ) {
			return null;
		}
		return array(
			'name'   => $name,
			'ext'    => $ext,
			'widths' => $widths,
			'source' => '',
			'at'     => time(),
		);
	}

	/**
	 * Delete the local files of a stored cover.
	 *
	 * @param array<string, mixed> $thumb Stored cover.
	 */
	public static function remove( array $thumb ): void {
		$dir = self::dir();
		if ( null === $dir || ! is_string( $thumb['name'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{11}-[0-9a-f]{10}$/D', $thumb['name'] ) ) {
			return;
		}
		foreach ( (array) ( $thumb['widths'] ?? array() ) as $width ) {
			wp_delete_file( $dir . '/' . $thumb['name'] . '-' . (int) $width . '.' . ( 'jpg' === ( $thumb['ext'] ?? '' ) ? 'jpg' : 'webp' ) );
		}
	}

	/**
	 * Local cover URL of a width, or '' while the video has no local copy: readers' browsers
	 * never load images from YouTube.
	 *
	 * @param array<string, mixed> $video Stored video.
	 * @param int                  $width Wanted width.
	 */
	public static function url( array $video, int $width ): string {
		$thumb  = is_array( $video['thumb'] ?? null ) ? $video['thumb'] : array();
		$widths = array_map( 'intval', (array) ( $thumb['widths'] ?? array() ) );
		$base   = self::base_url();
		if ( array() === $widths || null === $base ) {
			return '';
		}
		$fit = $widths[0];
		foreach ( $widths as $candidate ) {
			if ( $candidate >= $width ) {
				$fit = $candidate;
			}
		}
		return $base . '/' . $thumb['name'] . '-' . $fit . '.' . ( 'jpg' === ( $thumb['ext'] ?? '' ) ? 'jpg' : 'webp' );
	}

	/**
	 * Candidates for srcset, empty without a local copy.
	 *
	 * @param array<string, mixed> $video Stored video.
	 */
	public static function srcset( array $video ): string {
		$thumb = is_array( $video['thumb'] ?? null ) ? $video['thumb'] : array();
		if ( '' === self::url( $video, 320 ) ) {
			return '';
		}
		$parts = array();
		foreach ( array_reverse( array_map( 'intval', (array) ( $thumb['widths'] ?? array() ) ) ) as $width ) {
			$parts[] = esc_url( self::url( $video, $width ) ) . ' ' . $width . 'w';
		}
		return count( $parts ) > 1 ? implode( ', ', $parts ) : '';
	}

	/** Absolute directory of the covers, or null when uploads are unavailable. */
	private static function dir(): ?string {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? $uploads['basedir'] . '/' . self::DIR : null;
	}

	/** Public URL of the covers directory on the current host. */
	private static function base_url(): ?string {
		$uploads = wp_upload_dir( null, false );
		return empty( $uploads['error'] ) ? $uploads['baseurl'] . '/' . self::DIR : null;
	}
}
