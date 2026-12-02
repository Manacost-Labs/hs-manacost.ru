<?php
/**
 * Attachments: content-based type detection, image re-encoding, private storage outside the web root and admin-only delivery.
 *
 * Nothing a visitor uploads is ever executed, served from the site or sent to the media library (which is offloaded to S3):
 * - the type comes from the file's bytes, never from its name or the browser's Content-Type;
 * - images are decoded and encoded again by GD, which drops appended payloads, polyglot tails, EXIF and GPS;
 * - videos are accepted only with an MP4/MOV or WebM signature, text only as UTF-8 (or Windows-1251) without NUL bytes;
 * - files get random names without an extension in a directory outside ABSPATH;
 * - admins receive them with nosniff, a sandboxing CSP and, for text, as a download.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upload rules and the private file store.
 */
final class HS_Feedback_Files {

	public const MAX_FILES  = 5;
	public const IMAGE_MAX  = 15 * MB_IN_BYTES;
	public const VIDEO_MAX  = 50 * MB_IN_BYTES;
	public const TEXT_MAX   = 1 * MB_IN_BYTES;
	public const TOTAL_MAX  = 60 * MB_IN_BYTES;
	public const MAX_PIXELS = 50000000;
	public const MAX_SIDE   = 6000;

	/** All stored attachments together; the server disk is shared with the whole site. */
	public const QUOTA    = 1024 * MB_IN_BYTES;
	public const MIN_FREE = 5 * GB_IN_BYTES;

	/** Attachments are removed earlier than the message itself. */
	public const RETENTION_DAYS = 90;

	/** Extensions accepted for text; other text formats (HTML, SVG, scripts) are refused. */
	private const TEXT_EXT = array( 'txt', 'log' );

	/** MP4 family brands browsers can play; «qt  » is QuickTime from iPhones. */
	private const MP4_BRANDS = array( 'isom', 'iso2', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'M4V ', 'MSNV', 'dash', 'mmp4', '3gp4', '3gp5', '3gp6', '3g2a', 'qt  ' );

	/**
	 * Private directory for this installation. Production and staging share one parent, so the name carries a
	 * per-database suffix. A path inside the web root is refused, whatever a filter or constant says.
	 */
	public static function dir(): string {
		global $wpdb;
		if ( defined( 'HS_FEEDBACK_DIR' ) ) {
			$dir = (string) constant( 'HS_FEEDBACK_DIR' );
		} else {
			$suffix = substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( $wpdb->prefix ?? '' ) ), 0, 12 );
			$dir    = dirname( rtrim( ABSPATH, '/' ), 2 ) . '/private-uploads/hs-feedback-' . $suffix;
		}
		$dir = rtrim( (string) apply_filters( 'hs_feedback_storage_dir', $dir ), '/' );
		return self::inside_web_root( $dir ) ? '' : $dir;
	}

	/**
	 * Whether a path is inside the WordPress directory and so could be reachable over HTTP.
	 *
	 * @param string $dir Absolute path.
	 */
	public static function inside_web_root( string $dir ): bool {
		$root = rtrim( (string) ( realpath( ABSPATH ) ? realpath( ABSPATH ) : ABSPATH ), '/' ) . '/';
		$real = realpath( $dir );
		$path = rtrim( false !== $real ? $real : $dir, '/' ) . '/';
		return '' === $dir || str_starts_with( $path, $root );
	}

	/**
	 * Flatten PHP's $_FILES layout for a «files[]» field.
	 *
	 * @param array<string, mixed> $files File parameters of the request.
	 * @return list<array{name: string, tmp_name: string, error: int, size: int}>
	 */
	public static function normalize( array $files ): array {
		$field = $files['files'] ?? null;
		if ( ! is_array( $field ) || ! isset( $field['name'] ) ) {
			return array();
		}
		$list = array();
		foreach ( (array) $field['name'] as $i => $name ) {
			$list[] = array(
				'name'     => is_string( $name ) ? $name : '',
				'tmp_name' => (string) ( is_array( $field['tmp_name'] ) ? ( $field['tmp_name'][ $i ] ?? '' ) : $field['tmp_name'] ),
				'error'    => (int) ( is_array( $field['error'] ) ? ( $field['error'][ $i ] ?? UPLOAD_ERR_NO_FILE ) : $field['error'] ),
				'size'     => (int) ( is_array( $field['size'] ) ? ( $field['size'][ $i ] ?? 0 ) : $field['size'] ),
			);
		}
		return array_values(
			array_filter(
				$list,
				static fn( array $file ): bool => UPLOAD_ERR_NO_FILE !== $file['error']
			)
		);
	}

	/**
	 * Check and clean one upload.
	 *
	 * @param array{name: string, tmp_name: string, error: int, size: int} $upload   Uploaded file.
	 * @param bool                                                         $uploaded Require is_uploaded_file() (off only in tests).
	 * @return array{kind: string, mime: string, name: string, size: int, w: int, h: int, data?: string, source?: string}
	 * @throws HS_Feedback_Reject When the file cannot be accepted.
	 */
	public static function prepare( array $upload, bool $uploaded = true ): array {
		$label = self::display_name( $upload['name'], '' );
		if ( UPLOAD_ERR_INI_SIZE === $upload['error'] || UPLOAD_ERR_FORM_SIZE === $upload['error'] ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» слишком большой.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		$path = $upload['tmp_name'];
		if ( UPLOAD_ERR_OK !== $upload['error'] || '' === $path || ! is_file( $path ) || ( $uploaded && ! is_uploaded_file( $path ) ) ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» не загрузился. Попробуйте прикрепить его ещё раз.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		$size = (int) filesize( $path );
		if ( $size < 1 ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» пустой.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		$head = (string) file_get_contents( $path, false, null, 0, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temporary upload.
		$ext  = strtolower( (string) pathinfo( $upload['name'], PATHINFO_EXTENSION ) );
		$type = self::detect( $head, $ext );
		if ( null === $type ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» не подходит. Можно прикрепить картинку (PNG, JPG, WebP, GIF), видео (MP4, MOV, WebM) или текст (TXT, LOG).', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		$limit = array(
			'image' => self::IMAGE_MAX,
			'video' => self::VIDEO_MAX,
			'text'  => self::TEXT_MAX,
		)[ $type['kind'] ];
		if ( $size > $limit ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» больше %d МБ.', $label, (int) ( $limit / MB_IN_BYTES ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		if ( 'image' === $type['kind'] ) {
			$clean = self::reencode( $path, $type['mime'], $label );
		} elseif ( 'text' === $type['kind'] ) {
			$clean = self::clean_text( (string) file_get_contents( $path ), $label ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temporary upload.
		} else {
			$clean = array(
				'mime'   => $type['mime'],
				'source' => $path,
				'size'   => $size,
				'w'      => 0,
				'h'      => 0,
			);
		}
		return array_merge(
			$clean,
			array(
				'kind' => $type['kind'],
				'name' => self::display_name( $upload['name'], self::extension( $clean['mime'] ) ),
			)
		);
	}

	/**
	 * File type from its first bytes; the name's extension matters only for plain text, which has no signature.
	 *
	 * @param string $head First 64 bytes.
	 * @param string $ext  Lower-case extension from the visitor's file name.
	 * @return array{kind: string, mime: string}|null
	 */
	public static function detect( string $head, string $ext ): ?array {
		$image = array(
			"\x89PNG\r\n\x1a\n" => 'image/png',
			"\xFF\xD8\xFF"      => 'image/jpeg',
			'GIF87a'            => 'image/gif',
			'GIF89a'            => 'image/gif',
		);
		foreach ( $image as $magic => $mime ) {
			if ( str_starts_with( $head, $magic ) ) {
				return array(
					'kind' => 'image',
					'mime' => $mime,
				);
			}
		}
		if ( str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return array(
				'kind' => 'image',
				'mime' => 'image/webp',
			);
		}
		if ( 'ftyp' === substr( $head, 4, 4 ) && in_array( substr( $head, 8, 4 ), self::MP4_BRANDS, true ) ) {
			return array(
				'kind' => 'video',
				'mime' => 'qt  ' === substr( $head, 8, 4 ) ? 'video/quicktime' : 'video/mp4',
			);
		}
		if ( str_starts_with( $head, "\x1A\x45\xDF\xA3" ) && str_contains( $head, 'webm' ) ) {
			return array(
				'kind' => 'video',
				'mime' => 'video/webm',
			);
		}
		if ( in_array( $ext, self::TEXT_EXT, true ) ) {
			return array(
				'kind' => 'text',
				'mime' => 'text/plain',
			);
		}
		return null;
	}

	/**
	 * Decode and encode an image again. Only pixels survive: metadata, comments and anything appended are gone.
	 *
	 * @param string $path  Image file.
	 * @param string $mime  Detected type.
	 * @param string $label File name for messages.
	 * @return array{mime: string, data: string, size: int, w: int, h: int}
	 * @throws HS_Feedback_Reject When the image is broken or too large.
	 */
	private static function reencode( string $path, string $mime, string $label ): array {
		$broken = new HS_Feedback_Reject( sprintf( 'Картинку «%s» не удалось открыть: возможно, файл повреждён.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		$info   = function_exists( 'imagecreatefromstring' ) ? getimagesize( $path ) : false;
		if ( ! is_array( $info ) || $info['mime'] !== $mime ) {
			throw $broken;
		}
		list( $width, $height ) = $info;
		// Header dimensions are checked before decoding, so a tiny «pixel bomb» never reaches memory.
		if ( $width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS ) {
			throw new HS_Feedback_Reject( sprintf( 'Картинка «%s» слишком большая по размеру в пикселях.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$image = @imagecreatefromstring( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- GD warns on broken input; the result is checked.
		if ( ! $image instanceof GdImage ) {
			throw $broken;
		}
		$image = self::orient( $image, $path, $mime );
		$image = self::fit( $image );
		$keep  = 'image/png' === $mime || 'image/gif' === $mime;
		if ( $keep ) {
			imagepalettetotruecolor( $image );
			imagealphablending( $image, false );
			imagesavealpha( $image, true );
		}
		ob_start();
		if ( $keep ) {
			$ok  = imagepng( $image, null, 6 );
			$out = 'image/png';
		} elseif ( 'image/webp' === $mime && function_exists( 'imagewebp' ) ) {
			$ok  = imagewebp( $image, null, 90 );
			$out = 'image/webp';
		} else {
			$ok  = imagejpeg( $image, null, 88 );
			$out = 'image/jpeg';
		}
		$data = (string) ob_get_clean();
		$w    = imagesx( $image );
		$h    = imagesy( $image );
		imagedestroy( $image );
		if ( ! $ok || '' === $data ) {
			throw $broken;
		}
		return array(
			'mime' => $out,
			'data' => $data,
			'size' => strlen( $data ),
			'w'    => $w,
			'h'    => $h,
		);
	}

	/**
	 * Apply the camera's EXIF rotation, which re-encoding would otherwise drop.
	 *
	 * @param GdImage $image Decoded image.
	 * @param string  $path  Source file.
	 * @param string  $mime  Detected type.
	 */
	private static function orient( GdImage $image, string $path, string $mime ): GdImage {
		if ( 'image/jpeg' !== $mime || ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}
		$exif  = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken EXIF only means no rotation.
		$angle = array(
			3 => 180,
			6 => 270,
			8 => 90,
		)[ (int) ( is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1 ) ] ?? 0;
		if ( 0 === $angle ) {
			return $image;
		}
		$rotated = imagerotate( $image, $angle, 0 );
		return $rotated instanceof GdImage ? $rotated : $image;
	}

	/**
	 * Scale an oversized photo down to MAX_SIDE on its longer side; screenshots stay pixel-exact.
	 *
	 * @param GdImage $image Decoded image.
	 */
	private static function fit( GdImage $image ): GdImage {
		$w    = imagesx( $image );
		$h    = imagesy( $image );
		$side = max( $w, $h );
		if ( $side <= self::MAX_SIDE ) {
			return $image;
		}
		$scaled = imagescale( $image, (int) round( $w * self::MAX_SIDE / $side ), (int) round( $h * self::MAX_SIDE / $side ), IMG_BICUBIC );
		return $scaled instanceof GdImage ? $scaled : $image;
	}

	/**
	 * Plain UTF-8 text; logs saved by Russian Windows tools are converted from Windows-1251.
	 *
	 * @param string $text  File content.
	 * @param string $label File name for messages.
	 * @return array{mime: string, data: string, size: int, w: int, h: int}
	 * @throws HS_Feedback_Reject When the file is binary.
	 */
	private static function clean_text( string $text, string $label ): array {
		if ( str_contains( $text, "\0" ) ) {
			throw new HS_Feedback_Reject( sprintf( 'Файл «%s» не похож на текст.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON, shown with textContent.
		}
		if ( str_starts_with( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1251' );
		}
		return array(
			'mime' => 'text/plain',
			'data' => $text,
			'size' => strlen( $text ),
			'w'    => 0,
			'h'    => 0,
		);
	}

	/**
	 * Canonical extension for a stored type.
	 *
	 * @param string $mime Stored type.
	 */
	public static function extension( string $mime ): string {
		return array(
			'image/png'       => 'png',
			'image/jpeg'      => 'jpg',
			'image/webp'      => 'webp',
			'video/mp4'       => 'mp4',
			'video/quicktime' => 'mov',
			'video/webm'      => 'webm',
			'text/plain'      => 'txt',
		)[ $mime ] ?? 'bin';
	}

	/**
	 * Visitor's file name reduced to letters, digits and a few separators, with the real extension.
	 *
	 * @param string $name Original name.
	 * @param string $ext  Extension to put on, or empty to keep the name as typed.
	 */
	public static function display_name( string $name, string $ext ): string {
		$base = (string) preg_replace( '/[^\p{L}\p{N} ._()\-]+/u', '_', basename( str_replace( '\\', '/', $name ) ) );
		if ( '' !== $ext ) {
			$base = (string) preg_replace( '/\.[^.]*$/', '', $base );
		}
		$base = trim( mb_substr( $base, 0, 80 ), ' ._' );
		if ( '' === $base ) {
			$base = 'file';
		}
		return '' !== $ext ? $base . '.' . $ext : $base;
	}

	/**
	 * Whether the store can take more bytes: under the quota and with enough free disk left.
	 *
	 * @param int $bytes New files.
	 * @param int $used  Bytes already stored.
	 */
	public static function has_room( int $bytes, int $used ): bool {
		$dir = self::dir();
		if ( '' === $dir || $used + $bytes > self::QUOTA ) {
			return false;
		}
		$free = @disk_free_space( is_dir( $dir ) ? $dir : dirname( $dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unknown space means no room.
		return false !== $free && $free - $bytes > self::MIN_FREE;
	}

	/**
	 * Write a prepared file under a random name.
	 *
	 * @param array{kind: string, mime: string, name: string, size: int, w: int, h: int, data?: string, source?: string} $file Prepared file.
	 * @return array{key: string, name: string, mime: string, kind: string, size: int, w: int, h: int}
	 * @throws HS_Feedback_Reject When the store cannot be written.
	 */
	public static function save( array $file ): array {
		$base  = self::dir();
		$month = gmdate( 'Y/m' );
		$key   = $month . '/' . bin2hex( random_bytes( 16 ) );
		$fail  = new HS_Feedback_Reject( 'Не получилось сохранить файлы. Отправьте сообщение без них или попробуйте позже.' );
		if ( '' === $base || ! self::make_dir( $base . '/' . $month ) ) {
			throw $fail;
		}
		$target = $base . '/' . $key;
		if ( isset( $file['data'] ) ) {
			$ok = false !== file_put_contents( $target, $file['data'], LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- private store outside the web root.
		} else {
			$ok = isset( $file['source'] ) && copy( $file['source'], $target );
		}
		if ( ! $ok ) {
			throw $fail;
		}
		chmod( $target, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- private store outside the web root.
		return array(
			'key'  => $key,
			'name' => $file['name'],
			'mime' => $file['mime'],
			'kind' => $file['kind'],
			'size' => (int) filesize( $target ),
			'w'    => $file['w'],
			'h'    => $file['h'],
		);
	}

	/**
	 * Create a private directory chain.
	 *
	 * @param string $dir Directory.
	 */
	private static function make_dir( string $dir ): bool {
		if ( is_dir( $dir ) ) {
			return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- private store outside the web root.
		}
		return mkdir( $dir, 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- private store outside the web root.
	}

	/**
	 * Absolute path of a stored file, or null for anything that is not a key this store made.
	 *
	 * @param string $key Stored key «YYYY/MM/hex».
	 */
	public static function path( string $key ): ?string {
		$base = self::dir();
		if ( '' === $base || ! preg_match( '#^\d{4}/\d{2}/[a-f0-9]{32}$#D', $key ) ) {
			return null;
		}
		$path = $base . '/' . $key;
		return is_file( $path ) ? $path : null;
	}

	/**
	 * Remove stored files.
	 *
	 * @param list<array<string, mixed>> $files Stored file records.
	 */
	public static function delete( array $files ): void {
		foreach ( $files as $file ) {
			$path = self::path( (string) ( $file['key'] ?? '' ) );
			if ( null !== $path ) {
				wp_delete_file( $path );
			}
		}
	}
}
