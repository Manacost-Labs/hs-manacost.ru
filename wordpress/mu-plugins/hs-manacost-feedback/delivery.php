<?php
/**
 * Admin-only delivery of stored attachments: no sniffing, no scripts, text only as a download.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Streams a file from the private store. Callers check the nonce and the capability first.
 */
final class HS_Feedback_Delivery {

	/**
	 * Stream a stored file to an admin and stop. Supports one byte range, which Safari needs to play video.
	 *
	 * @param array<string, mixed> $file     Stored file record.
	 * @param bool                 $download Force a download.
	 */
	public static function send( array $file, bool $download ): void {
		$path = HS_Feedback_Files::path( (string) ( $file['key'] ?? '' ) );
		$mime = (string) ( $file['mime'] ?? '' );
		if ( null === $path || 'bin' === HS_Feedback_Files::extension( $mime ) ) {
			wp_die( 'Файл не найден: возможно, срок его хранения истёк.', 404 );
		}
		$size  = (int) filesize( $path );
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( preg_match( '/^bytes=(\d*)-(\d*)$/D', $range, $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
			if ( '' === $m[1] ) {
				$start = max( 0, $size - (int) $m[2] );
			} else {
				$start = (int) $m[1];
				$end   = '' === $m[2] ? $end : min( $end, (int) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		$inline = ! $download && 'text/plain' !== $mime;
		$name   = (string) ( $file['name'] ?? 'file' );
		nocache_headers();
		header( 'Content-Type: ' . ( 'text/plain' === $mime ? 'text/plain; charset=utf-8' : $mime ) );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox" );
		header( 'Cross-Origin-Resource-Policy: same-origin' );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . self::ascii_name( $name ) . "\"; filename*=UTF-8''" . rawurlencode( $name ) );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a private file.
		if ( false === $handle ) {
			exit;
		}
		fseek( $handle, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $handle ) ) {
			$chunk = (string) fread( $handle, (int) min( 1048576, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming a private file.
			$left -= strlen( $chunk );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file body with nosniff and a sandboxing CSP.
			flush();
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a private file.
		exit;
	}

	/**
	 * Fallback file name for old clients: ASCII only, no quotes.
	 *
	 * @param string $name Display name.
	 */
	private static function ascii_name( string $name ): string {
		$ascii = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '_', $name ), '_' );
		return '' !== $ascii ? $ascii : 'file';
	}
}
