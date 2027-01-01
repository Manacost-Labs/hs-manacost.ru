<?php
/**
 * Plugin Name: Manacost Media Unique Filenames
 * Description: Keeps WordPress upload names unique after older media files have been offloaded from local storage.
 * Version: 1.0.1
 *
 * @package Manacost
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Protects offloaded originals and their derived images from upload collisions. */
final class Manacost_Media_Unique_Filenames {

	/**
	 * Local entries for the next matching final filter only.
	 *
	 * @var array{dir:string,files:array<int,string>}|null
	 */
	private static ?array $local_scan = null;

	/** Register both WordPress filename filters. */
	public static function bootstrap(): void {
		// WordPress uses this list to avoid future image-subsize collisions.
		add_filter( 'pre_wp_unique_filename_file_list', array( __CLASS__, 'existing_files' ), 10, 3 );

		// Core checks exact collisions only on the local filesystem. Recheck its final
		// candidate against attachment metadata because offloaded originals are absent locally.
		add_filter( 'wp_unique_filename', array( __CLASS__, 'ensure_unique' ), 10, 6 );
	}

	/**
	 * Supply the local list for WordPress subsize checks.
	 *
	 * @param array<int, string>|null $files    Earlier filter result.
	 * @param string                  $dir      Upload directory.
	 * @param string                  $filename Proposed filename.
	 * @return array<int, string>|null
	 */
	public static function existing_files( $files, string $dir, string $filename ): ?array {
		unset( $filename );
		self::$local_scan = null;
		if ( is_array( $files ) || self::upload_directory( $dir ) === null ) {
			return $files;
		}

		// Hand the directory scan to the final filter once. Read attachment
		// metadata only there, after other filters may have offloaded a file.
		$files            = self::local_files( $dir );
		self::$local_scan = array(
			'dir'   => $dir,
			'files' => $files,
		);
		return $files;
	}

	/**
	 * Resolve a path within the current uploads root.
	 *
	 * @param string $dir Upload directory.
	 */
	private static function upload_directory( string $dir ): ?string {
		$uploads = wp_get_upload_dir();
		return self::relative_upload_directory( $dir, (string) ( $uploads['basedir'] ?? '' ) );
	}

	/**
	 * Check the final name and every output format against offloaded files.
	 *
	 * @param string                $filename                 Candidate from WordPress.
	 * @param string                $ext                      Extension with leading dot.
	 * @param string                $dir                      Upload directory.
	 * @param callable|null         $unique_filename_callback Custom naming callback.
	 * @param array<string, string> $alt_filenames            Alternate output formats.
	 * @param int|string            $number                   Last suffix used by WordPress.
	 */
	public static function ensure_unique(
		string $filename,
		string $ext,
		string $dir,
		$unique_filename_callback,
		array $alt_filenames,
		$number
	): string {
		$scan             = self::$local_scan;
		self::$local_scan = null;
		$relative         = self::upload_directory( $dir );
		if ( null === $relative || '' === $ext ) {
			return $filename;
		}

		$local     = null !== $scan && $scan['dir'] === $dir && ! is_callable( $unique_filename_callback )
			? $scan['files']
			: self::local_files( $dir );
		$files     = array_merge( $local, self::attachment_filenames( $relative ) );
		$extension = self::filename_extension( $filename, $ext );
		$attempts  = 0;
		$limit     = count( $files ) + 1;

		while ( $attempts <= $limit && self::has_collision( $filename, $alt_filenames, $files, $dir ) ) {
			$new_number = (int) $number + 1;
			$filename   = self::add_number( $filename, $extension, $number, $new_number );

			foreach ( $alt_filenames as $alt_ext => $alt_filename ) {
				$alt_filenames[ $alt_ext ] = self::add_number( $alt_filename, $alt_ext, $number, $new_number );
			}

			$number = $new_number;
			++$attempts;
		}

		return $filename;
	}

	/**
	 * Check exact names and existing subsize variants.
	 *
	 * @param string                $filename      Proposed filename.
	 * @param array<string, string> $alt_filenames Alternate output formats.
	 * @param array<int, string>    $files         Local and offloaded names.
	 * @param string                $dir           Upload directory.
	 */
	private static function has_collision(
		string $filename,
		array $alt_filenames,
		array $files,
		string $dir
	): bool {
		foreach ( array_merge( array( $filename ), array_values( $alt_filenames ) ) as $candidate ) {
			if ( in_array( $candidate, $files, true ) || file_exists( rtrim( $dir, '/\\' ) . '/' . $candidate ) ) {
				return true;
			}

			if ( function_exists( '_wp_check_existing_file_names' )
				&& _wp_check_existing_file_names( $candidate, $files ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Advance a filename suffix using the WordPress naming scheme.
	 *
	 * @param string     $filename   Current candidate.
	 * @param string     $ext        Extension.
	 * @param int|string $number     Current suffix.
	 * @param int        $new_number Next suffix.
	 */
	private static function add_number( string $filename, string $ext, $number, int $new_number ): string {
		return str_replace(
			array( "-{$number}{$ext}", "{$number}{$ext}" ),
			"-{$new_number}{$ext}",
			$filename
		);
	}

	/**
	 * Use the final extension after WordPress has normalized its case.
	 *
	 * @param string $filename Final candidate.
	 * @param string $fallback Original extension.
	 */
	private static function filename_extension( string $filename, string $fallback ): string {
		$extension = pathinfo( $filename, PATHINFO_EXTENSION );
		return '' === $extension ? $fallback : '.' . $extension;
	}

	/**
	 * Scan the local upload directory once.
	 *
	 * @param string $dir Upload directory.
	 * @return array<int, string>
	 */
	private static function local_files( string $dir ): array {
		if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return array();
		}

		$files = scandir( $dir );
		return is_array( $files ) ? array_values( $files ) : array();
	}

	/**
	 * Reject paths outside the upload root.
	 *
	 * @param string $dir            Candidate directory.
	 * @param string $base_directory Current upload root.
	 */
	private static function relative_upload_directory( string $dir, string $base_directory ): ?string {
		if ( '' === $dir || '' === $base_directory || str_contains( $dir . $base_directory, "\0" ) ) {
			return null;
		}

		$dir            = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$base_directory = rtrim( str_replace( '\\', '/', $base_directory ), '/' );

		if ( $dir === $base_directory ) {
			return '';
		}

		$prefix = $base_directory . '/';
		if ( ! str_starts_with( $dir, $prefix ) ) {
			return null;
		}

		$relative = substr( $dir, strlen( $prefix ) );
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}

		return $relative;
	}

	/**
	 * Read original names even when the local copy has been removed.
	 *
	 * @param string $relative_directory Directory below the upload root.
	 * @return array<int, string>
	 */
	private static function attachment_filenames( string $relative_directory ): array {
		global $wpdb;

		if ( ! is_object( $wpdb )
			|| ! isset( $wpdb->postmeta )
			|| ! is_string( $wpdb->postmeta )
			|| ! method_exists( $wpdb, 'esc_like' )
			|| ! method_exists( $wpdb, 'prepare' )
			|| ! method_exists( $wpdb, 'get_col' ) ) {
			return array();
		}

		$prefix  = '' === $relative_directory ? '' : $relative_directory . '/';
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no directory query. Earlier uploads in the same request can already be offloaded.
		$paths = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
				'_wp_attached_file',
				$pattern
			)
		);

		if ( ! is_array( $paths ) ) {
			return array();
		}

		$filenames = array();
		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || '' === $path || str_contains( $path, "\0" ) ) {
				continue;
			}

			$path      = ltrim( str_replace( '\\', '/', $path ), '/' );
			$directory = dirname( $path );
			$directory = '.' === $directory ? '' : $directory;

			if ( $directory === $relative_directory ) {
				$filenames[] = basename( $path );
			}
		}

		// Do not cache this query within the request: WordPress and bulk importers
		// can create several attachments in one request. A cached empty list would
		// allow the next upload to reuse an offloaded attachment's filename.
		return array_values( array_unique( $filenames ) );
	}
}

Manacost_Media_Unique_Filenames::bootstrap();
