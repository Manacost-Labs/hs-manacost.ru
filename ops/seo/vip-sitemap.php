<?php
/**
 * wp eval-file ops/seo/vip-sitemap.php mode=dry_run|apply|rollback [backup=/private/new.json]
 * Run as an administrator after verifying all URLs and a fresh restore.
 * Only status changes. The private file records the exact preimage
 * (all 60 rules enabled) so rollback cannot resurrect unrelated disabled rules.
 */
defined( 'ABSPATH' ) || exit;

final class HS_VIP_Sitemap {
	public const POSTS = [
		417 => 304459, 419 => 304142, 420 => 303230, 423 => 305076, 424 => 305703,
		425 => 305835, 426 => 306468, 427 => 306814, 428 => 306871, 429 => 306969,
		430 => 307036, 431 => 307233, 432 => 307443, 433 => 307968, 434 => 308108,
		435 => 308461, 436 => 308458, 437 => 308676, 438 => 308694, 439 => 308767,
		440 => 309335, 441 => 309690, 442 => 309777, 443 => 309860, 444 => 310394,
		446 => 310872, 447 => 311090, 448 => 311496, 449 => 311628, 450 => 174602,
		451 => 312118, 452 => 313186, 453 => 313515, 454 => 313571, 457 => 313718,
		458 => 314266, 459 => 314314, 460 => 314421, 461 => 314494, 462 => 315125,
		463 => 315233, 464 => 315342, 465 => 315958, 466 => 316074, 467 => 316263,
		468 => 316311, 469 => 316684, 470 => 316811, 471 => 317397, 472 => 318123,
		473 => 318449, 474 => 318760, 475 => 319557, 476 => 319750, 477 => 319794,
		478 => 319852, 479 => 320425, 480 => 320463, 481 => 320517, 482 => 320655,
	];
	private const HASH = '60e724696e538e4bf80928785d8a9bb5e850c6f404c66b0edb930ba5ebd0c374';


	public static function transition( array $statuses, string $mode ): ?string {
		$states = array_unique( $statuses );
		if ( ! in_array( $mode, [ 'dry_run', 'apply', 'rollback' ], true ) || count( $states ) !== 1
			|| ! in_array( reset( $states ), [ 'enabled', 'disabled' ], true ) ) {
			throw new RuntimeException( 'Invalid mode or unexpected/mixed rule state.' );
		}
		$target = 'rollback' === $mode ? 'enabled' : 'disabled';
		return reset( $states ) === $target ? null : $target;
	}

	public static function verify( array $records ): void {
		ksort( $records );
		if ( hash( 'sha256', json_encode( $records, JSON_THROW_ON_ERROR ) ) !== self::HASH ) {
			throw new RuntimeException( 'Rule set, source or destination changed.' );
		}
	}

	public static function run( string $mode, string $backup ): int {
		global $wpdb;
		if ( ! in_array( home_url( '/' ), [ 'https://hs-manacost.ru/', 'https://test.hs-manacost.ru/' ], true )
			|| is_multisite() || in_array( 'redirection/redirection.php', get_option( 'active_plugins' ), true )
			|| ( 'dry_run' !== $mode && ! current_user_can( 'manage_options' ) ) ) {
			throw new RuntimeException( 'Unexpected site, active Redirection or insufficient privileges.' );
		}
		$table = $wpdb->prefix . 'redirection_items';
		$ids = implode( ',', array_keys( self::POSTS ) );
		$engines = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=%s AND engine='InnoDB'",
			$table
		) );
		if ( 1 !== (int) $engines || false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Transactional tables required.' );
		}
		try {
			$lock = 'dry_run' === $mode ? '' : ' FOR UPDATE';
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id,url,action_data,status FROM %i WHERE id IN ($ids) AND regex=0 AND action_code=301 AND action_type='url' AND match_type='url' ORDER BY id$lock",
				$table
			) );
			$records = [];
			foreach ( $rows as $row ) {
				$id = self::POSTS[ $row->id ];
				$records[ $row->id ] = [ $id, $row->url, $row->action_data ];
			}
			self::verify( $records );
			$target = self::transition( array_column( $rows, 'status' ), $mode );
			if ( 'disabled' === $target ) {
				foreach ( $records as [ $id, $source ] ) {
					$post = get_post( $id );
					$url = get_permalink( $id );
					if ( ! $post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password
						|| rawurldecode( wp_parse_url( $url, PHP_URL_PATH ) ) !== rawurldecode( $source ) ) {
						throw new RuntimeException( "Publication changed: $id." );
					}
					$decision = IndexPilot\Plugin::instance()->resolver()->indexing( new IndexPilot\Resolver\Context( 'post', $id, 'post' ) );
					if ( ! IndexPilot\Sitemap\EntryPolicy::allows( $url, $decision, false ) ) {
						throw new RuntimeException( "Indexing policy changed: $id." );
					}
				}
			}
			$count = $target ? count( $rows ) : 0;
			if ( 'dry_run' === $mode || ! $target ) {
				$wpdb->query( 'ROLLBACK' );
				return $count;
			}
			$dir = realpath( dirname( $backup ) );
			if ( ! $dir || ! str_starts_with( $backup, '/' ) || str_starts_with( $dir . '/', ABSPATH ) || ( fileperms( $dir ) & 0077 ) ) {
				throw new RuntimeException( 'Require a private directory outside the web root.' );
			}
			$receipt = json_encode( [ home_url( '/' ), 'enabled', $records ], JSON_THROW_ON_ERROR );
			if ( 'apply' === $mode ) {
				$handle = fopen( $backup, 'xb' );
				if ( ! $handle ) {
					throw new RuntimeException( 'Require a new backup file.' );
				}
				try {
					if ( ! chmod( $backup, 0600 ) || strlen( $receipt ) !== fwrite( $handle, $receipt ) || ! fflush( $handle ) || ! fsync( $handle ) ) {
						throw new RuntimeException( 'Backup failed.' );
					}
				} finally {
					fclose( $handle );
				}
			}
			if ( is_link( $backup ) || ! is_file( $backup ) || ( fileperms( $backup ) & 0077 ) || file_get_contents( $backup ) !== $receipt ) {
				throw new RuntimeException( 'Missing or inconsistent backup.' );
			}
			if ( $count !== $wpdb->query( $wpdb->prepare( "UPDATE %i SET status=%s WHERE id IN ($ids)", $table, $target ) )
				|| false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Unexpected update count or transaction failure.' );
			}
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
		delete_option( 'indexpilot_redirected_posts' );
		delete_option( 'indexpilot_sitemap_generation' );
		return $count;
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	try {
		if ( count( $args ) > 2 || ( isset( $args[1] ) && ! str_starts_with( $args[1], 'backup=/' ) ) || ! preg_match( '/^mode=(dry_run|apply|rollback)$/D', $args[0] ?? 'mode=dry_run', $match ) ) {
			throw new RuntimeException( 'Expected mode=dry_run|apply|rollback [backup=/private/new.json].' );
		}
		WP_CLI::line( $match[1] . ' rules=' . HS_VIP_Sitemap::run( $match[1], substr( $args[1] ?? '', 7 ) ) );
	} catch ( Throwable $error ) {
		WP_CLI::error( $error->getMessage() );
	}
}
