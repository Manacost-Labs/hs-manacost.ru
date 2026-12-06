<?php
/**
 * WP-CLI backfill for pictures uploaded before the article image frame existed.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classifies older PNG, WebP, GIF and AVIF pictures used in published articles, so the server
 * can frame them and put their caption over the picture without waiting for the browser.
 *
 * Only adds the `_hs_image_opacity` attachment meta where it is missing; post content is never
 * touched. Re-running skips what is done; a picture whose file cannot be read stays pending, so
 * pass the printed `last` ID as --after to move past it. Rollback: delete that meta for the IDs
 * it printed.
 */
final class HS_Image_Frame_CLI {

	/** Published articles read per database query. */
	private const BATCH = 200;

	/** Largest copy downloaded to classify one picture. */
	private const MAX_DOWNLOAD = 8388608;

	/**
	 * Classify pictures used in published posts and pages that have no stored answer yet.
	 *
	 * ## OPTIONS
	 *
	 * [--scope=<scope>]
	 * : Which pictures: `captioned` (inside a [caption], the only ones whose layout depends on
	 * the answer) or `content` (every media-library picture in the text).
	 * ---
	 * default: captioned
	 * options:
	 *   - captioned
	 *   - content
	 * ---
	 *
	 * [--limit=<number>]
	 * : Classify at most this many pictures in this run.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--after=<id>]
	 * : Only attachments with a larger ID (continue from the `last` ID of the previous run).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--dry-run]
	 * : Count and list the pictures without reading files or writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp hs-image-frame classify --dry-run
	 *     wp hs-image-frame classify --limit=100
	 *     wp hs-image-frame classify --limit=100 --after=12345
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function classify( array $args, array $assoc_args ): void {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		$scope = (string) ( $assoc_args['scope'] ?? 'captioned' );
		if ( ! in_array( $scope, array( 'captioned', 'content' ), true ) ) {
			WP_CLI::error( 'Unknown --scope; use captioned or content.' );
		}
		$limit   = max( 1, (int) ( $assoc_args['limit'] ?? 500 ) );
		$after   = max( 0, (int) ( $assoc_args['after'] ?? 0 ) );
		$dry_run = ! empty( $assoc_args['dry-run'] );

		$pending = array_filter( $this->pending( $scope ), static fn( int $id ): bool => $id > $after, ARRAY_FILTER_USE_KEY );
		$counts  = array( 'pending' => count( $pending ) );
		foreach ( $pending as $mime ) {
			$counts[ $mime ] = ( $counts[ $mime ] ?? 0 ) + 1;
		}
		if ( $dry_run ) {
			foreach ( array_slice( array_keys( $pending ), 0, $limit ) as $id ) {
				WP_CLI::log( sprintf( "%d\t%s\tpending", $id, $pending[ $id ] ) );
			}
			WP_CLI::success( 'Dry run: ' . wp_json_encode( $counts ) );
			return;
		}

		$counts += array(
			HS_Image_Opacity::OPAQUE      => 0,
			HS_Image_Opacity::TRANSPARENT => 0,
			'unreadable'                  => 0,
			'last'                        => $after,
		);
		foreach ( array_slice( array_keys( $pending ), 0, $limit ) as $id ) {
			$result = $this->classify_one( $id ) ?? 'unreadable';
			++$counts[ $result ];
			$counts['last'] = $id;
			WP_CLI::log( sprintf( "%d\t%s\t%s", $id, $pending[ $id ], $result ) );
		}
		WP_CLI::success( wp_json_encode( $counts ) );
	}

	/**
	 * Pictures in published content with a format that can be transparent and no stored answer.
	 *
	 * @param string $scope captioned | content.
	 * @return array<int, string> Attachment ID => MIME type, in ID order.
	 */
	private function pending( string $scope ): array {
		global $wpdb;

		$ids  = array();
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded, read-only keyset scan for a one-off CLI backfill.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ('post', 'page') AND post_content LIKE %s ORDER BY ID LIMIT %d",
					$last,
					'%wp-image-%',
					self::BATCH
				)
			);
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				foreach ( $this->attachment_ids( (string) $row->post_content, $scope ) as $id ) {
					$ids[ $id ] = true;
				}
			}
			$full_batch = self::BATCH === count( $rows );
		} while ( $full_batch );

		$pending = array();
		$ids     = array_keys( $ids );
		sort( $ids );
		foreach ( $ids as $id ) {
			$mime = (string) get_post_mime_type( $id );
			if ( in_array( $mime, HS_Article_Image_Frame::ALPHA_MIMES, true ) && '' === get_post_meta( $id, HS_Article_Image_Frame::META, true ) ) {
				$pending[ $id ] = $mime;
			}
		}

		return $pending;
	}

	/**
	 * Attachment IDs of media-library pictures in one article.
	 *
	 * @param string $content Post content.
	 * @param string $scope   captioned | content.
	 * @return list<int>
	 */
	private function attachment_ids( string $content, string $scope ): array {
		$parts = array( $content );
		if ( 'captioned' === $scope ) {
			$parts = preg_match_all( '#\[(?:wp_)?caption\b[^\]]*\].*?\[/(?:wp_)?caption\]#is', $content, $matches ) ? $matches[0] : array();
		}
		$ids = array();
		foreach ( $parts as $part ) {
			if ( preg_match_all( '/\bwp-image-(\d+)\b/', $part, $found ) ) {
				foreach ( $found[1] as $id ) {
					$ids[] = (int) $id;
				}
			}
		}

		return $ids;
	}

	/**
	 * Classify one attachment from a local copy, or from the smallest uncropped copy in storage.
	 *
	 * @param int $id Attachment.
	 * @return string|null Stored answer, null when no copy could be read.
	 */
	private function classify_one( int $id ): ?string {
		$metadata = wp_get_attachment_metadata( $id );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$local    = HS_Article_Image_Frame::local_sample( $id, $metadata );
		if ( null !== $local ) {
			return HS_Article_Image_Frame::store( $id, $local );
		}

		foreach ( HS_Article_Image_Frame::sample_files( $id, $metadata ) as $file ) {
			$temporary = wp_tempnam( 'hs-image-frame' );
			if ( '' === $temporary ) {
				return null;
			}
			try {
				if ( $this->download( $this->storage_url( $file ), $temporary ) ) {
					// A copy that downloaded but cannot be decoded is an answer too ("unknown").
					return HS_Article_Image_Frame::store( $id, $temporary );
				}
			} finally {
				wp_delete_file( $temporary );
			}
		}

		return null;
	}

	/**
	 * Public URL of an uploads-relative file: object storage when media is offloaded, else the site.
	 *
	 * @param string $file Path relative to the uploads folder.
	 */
	private function storage_url( string $file ): string {
		if ( defined( 'HS_MANACOST_S3_PUBLIC_BASE_URL' ) && defined( 'HS_MANACOST_S3_UPLOAD_PREFIX' ) && class_exists( 'HsManacost\\S3Offload\\PathPolicy' ) ) {
			return HsManacost\S3Offload\PathPolicy::objectUrl( (string) HS_MANACOST_S3_PUBLIC_BASE_URL, (string) HS_MANACOST_S3_UPLOAD_PREFIX, $file );
		}
		$uploads = wp_get_upload_dir();
		$path    = implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $file, '/' ) ) ) );

		return rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' ) . '/' . $path;
	}

	/**
	 * Download a file into a temporary path.
	 *
	 * @param string $url       Public URL.
	 * @param string $temporary Target file.
	 */
	private function download( string $url, string $temporary ): bool {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $temporary,
				'limit_response_size' => self::MAX_DOWNLOAD,
			)
		);

		return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) && filesize( $temporary ) > 0;
	}
}
