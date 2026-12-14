<?php
/**
 * Bounded, idempotent, reversible WP-CLI migration for the 2026-12-14 SEO recovery.
 *
 * Run as the PHP-FPM user:
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/seo/seo-recovery-20261214.php \
 *     mode=dry_run|apply|rollback [backup=/var/backups/hs-manacost-seo/seo-recovery-20261214.json]
 *
 * Changes owned by this runner:
 *  1. Verify active front page ID 168224 before any write.
 *  2. Set indexpilot_settings[general][index_paged_archives] = false to restore AIOSEO's
 *     noindexPaginated = 1 policy (paginated archives stay noindex, follow).
 *  3. Populate empty _indexpilot_title on bare-titled hub pages /viprazdel/ (ID 112850)
 *     and /volnyj/ (ID 298505) without overwriting any existing custom editorial title.
 *  4. Collapse the 17 legacy 2-hop redirect chains in wp_*_redirection_items to match
 *     IndexPilot's single-hop targets (defensive hygiene while both tables coexist).
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plans, applies and selectively rolls back the 2026-12-14 SEO recovery DB updates.
 */
final class HS_Seo_Recovery_20261214 {

	public const EXPECTED_FRONT_PAGE = 168224;

	/**
	 * Curated SEO titles written only when _indexpilot_title is currently empty.
	 *
	 * @var array<int, string>
	 */
	public const HUB_TITLES = array(
		112850 => 'VIP раздел — гайды, колоды и аналитика Hearthstone | Манакост',
		298505 => 'Вольный режим Hearthstone — топ колоды и мета | Манакост',
	);

	/**
	 * Redirection items whose legacy target points to a second redirect; mapped to
	 * [expected_source_url, expected_old_target, single_hop_target, target_action_code, target_status].
	 *
	 * @var array<int, array{source: string, old_target: string, new_target: string, code: int, status: string}>
	 */
	public const REDIRECTION_CHAIN_FIXES = array(
		9   => array(
			'source'     => '/fan-koloda-hearthstone-nindzya-kiborg-razbojnik-video-gajd-ot-manakost/',
			'old_target' => 'https://hs-manacost.ru/fan-koloda-hearthstone/',
			'new_target' => 'https://hs-manacost.ru/fan-koloda-hearthstone-4/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		41  => array(
			'source'     => '/turnir-manacost-25-limited-final-turnira-v-21-30-15-marta-zaltir/',
			'old_target' => 'https://hs-manacost.ru/manacost-25-limited/',
			'new_target' => 'https://hs-manacost.ru/manacost-25-limited-2/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		143 => array(
			'source'     => '/23447-2/',
			'old_target' => 'https://hs-manacost.ru/blu-post/',
			'new_target' => 'https://hs-manacost.ru/blu-post/',
			'code'       => 301,
			'status'     => 'disabled',
		),
		254 => array(
			'source'     => '/gaid-nechetniy-mag/',
			'old_target' => 'https://hs-manacost.ru/gaid-nechetniy-mag-rastaxanovy-igrishha/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/mage-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		257 => array(
			'source'     => '/meta-ot-manacost-120-bumnyj-den/',
			'old_target' => 'https://hs-manacost.ru/meta-ot-manacost-120-rastaxanovy-igrishha/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		272 => array(
			'source'     => '/kvest-zefris-oxotnik-spasiteli-ulduma-trump/',
			'old_target' => 'https://hs-manacost.ru/kvest-zefris-oxotnik-spasiteli-ulduma/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/hunter-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		285 => array(
			'source'     => '/itogi-poslednix-nedel-v-hearthstone/',
			'old_target' => 'https://hs-manacost.ru/itogi-3-may/',
			'new_target' => 'https://hs-manacost.ru/category/novosti/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		288 => array(
			'source'     => '/itogi-poslednix-nedel-v-hearthstone-ot-5-iyulya/',
			'old_target' => 'https://hs-manacost.ru/itogi-5-iyulya/',
			'new_target' => 'https://hs-manacost.ru/category/novosti/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		345 => array(
			'source'     => '/6-kolod-alteraka-s-samym-vysokim-vinrejtom-v-pervuyu-nedelyu-posle-patcha/',
			'old_target' => 'https://hs-manacost.ru/top-kolody-alteraka-fevral/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		359 => array(
			'source'     => '/zhrec-v-mete-posle/',
			'old_target' => 'https://hs-manacost.ru/zhrec-v-mete-posle-nerfov/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/zhrec/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		365 => array(
			'source'     => '/rycar-smerti-marsh-korolya-licha/',
			'old_target' => 'https://hs-manacost.ru/rycar-smerti-kolody/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/deathknight-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		377 => array(
			'source'     => '/meta-mage-titans-august/',
			'old_target' => 'https://hs-manacost.ru/meta-shaman-titans-august/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/shaman-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		378 => array(
			'source'     => '/meta-mage-titans-august-2/',
			'old_target' => 'https://hs-manacost.ru/meta-shaman-titans-august/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/shaman-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		385 => array(
			'source'     => '/meta-voin-titans-october/',
			'old_target' => 'https://hs-manacost.ru/meta-voin-titans-november/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/warrior-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		386 => array(
			'source'     => '/druid-meta-masterskaya-chudastera-aprel/',
			'old_target' => 'https://hs-manacost.ru/druid-meta-masterskaya-chudastera-may/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/druid-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		387 => array(
			'source'     => '/zhrec-meta-masterskaya-chudastera-mart/',
			'old_target' => 'https://hs-manacost.ru/dk-meta-masterskaya-chudastera-mart/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/class_in_meta/',
			'code'       => 301,
			'status'     => 'enabled',
		),
		388 => array(
			'source'     => '/obzor-neobychnogo-besoloka-na-slizi-iz-besplodnyx-zemel/',
			'old_target' => 'https://hs-manacost.ru/gajd-chernoknizhnik-na-slizi-besplodnye-zemli/',
			'new_target' => 'https://hs-manacost.ru/category/gajdy-hearthstone/lock-hearthstone/',
			'code'       => 301,
			'status'     => 'enabled',
		),
	);

	/**
	 * Parses key=value CLI arguments.
	 *
	 * @param array<int, string> $args Raw WP-CLI arguments.
	 * @return array{mode: string, backup: string}
	 */
	public static function options( array $args ): array {
		$options = array(
			'mode'   => 'dry_run',
			'backup' => '',
		);
		$seen    = array();
		foreach ( $args as $arg ) {
			$raw = (string) $arg;
			if ( ! str_contains( $raw, '=' ) ) {
				WP_CLI::error( 'Invalid argument (expected key=value): ' . $raw );
			}
			list( $key, $value ) = explode( '=', $raw, 2 );
			if ( ! array_key_exists( $key, $options ) ) {
				WP_CLI::error( 'Unknown argument: ' . $key );
			}
			if ( isset( $seen[ $key ] ) ) {
				WP_CLI::error( 'Duplicate argument: ' . $key );
			}
			$seen[ $key ]    = true;
			$options[ $key ] = $value;
		}
		if ( ! in_array( $options['mode'], array( 'dry_run', 'apply', 'rollback' ), true ) ) {
			WP_CLI::error( 'mode must be dry_run, apply or rollback.' );
		}
		if ( 'dry_run' !== $options['mode'] && '' === $options['backup'] ) {
			WP_CLI::error( 'backup=<file> is required for apply and rollback.' );
		}
		return $options;
	}

	/**
	 * Captures current state of all settings, post meta, and redirection rows owned by this migration.
	 *
	 * @return array<string, mixed>
	 */
	public static function snapshot(): array {
		global $wpdb;

		$front_show = (string) get_option( 'show_on_front', '' );
		$front_id   = (int) get_option( 'page_on_front', 0 );
		if ( 'page' !== $front_show || self::EXPECTED_FRONT_PAGE !== $front_id ) {
			WP_CLI::error(
				sprintf(
					'Refusing to run: expected show_on_front=page & page_on_front=%d, got show_on_front=%s & page_on_front=%d.',
					self::EXPECTED_FRONT_PAGE,
					$front_show,
					$front_id
				)
			);
		}

		$settings = get_option( 'indexpilot_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$has_key  = is_array( $settings['general'] ?? null ) && array_key_exists( 'index_paged_archives', $settings['general'] );

		$hub_titles = array();
		foreach ( array_keys( self::HUB_TITLES ) as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				$hub_titles[ (string) $post_id ] = (string) get_post_meta( $post_id, '_indexpilot_title', true );
			}
		}

		$redirections = array();
		$rd_table     = $wpdb->prefix . 'redirection_items';
		$rd_like      = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $rd_table ) : addcslashes( $rd_table, '_%\\' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration reading Redirection items table.
		$has_rd_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rd_like ) ) === $rd_table;
		if ( $has_rd_table ) {
			foreach ( array_keys( self::REDIRECTION_CHAIN_FIXES ) as $item_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded single-row read by primary key.
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT id, url, action_data, action_code, status FROM `' . esc_sql( $rd_table ) . '` WHERE id = %d',
						$item_id
					),
					ARRAY_A
				);
				if ( is_array( $row ) ) {
					$redirections[ (string) $item_id ] = array(
						'url'         => (string) $row['url'],
						'action_data' => (string) $row['action_data'],
						'action_code' => (int) $row['action_code'],
						'status'      => (string) $row['status'],
					);
				}
			}
		}

		return array(
			'front_page'           => $front_id,
			'index_paged_archives' => $has_key ? (bool) $settings['general']['index_paged_archives'] : null,
			'hub_titles'           => $hub_titles,
			'redirections'         => $redirections,
		);
	}

	/**
	 * Computes the desired target state from the current snapshot without overwriting editorial edits.
	 *
	 * @param array<string, mixed> $current Snapshot from snapshot().
	 * @return array<string, mixed>
	 */
	public static function target( array $current ): array {
		$target                         = $current;
		$target['index_paged_archives'] = false;

		foreach ( self::HUB_TITLES as $post_id => $curated ) {
			$key = (string) $post_id;
			if ( array_key_exists( $key, $target['hub_titles'] ) && '' === trim( (string) $target['hub_titles'][ $key ] ) ) {
				$target['hub_titles'][ $key ] = $curated;
			}
		}

		foreach ( self::REDIRECTION_CHAIN_FIXES as $item_id => $spec ) {
			$key = (string) $item_id;
			if ( ! isset( $target['redirections'][ $key ] ) || ! is_array( $target['redirections'][ $key ] ) ) {
				continue;
			}
			$row = $target['redirections'][ $key ];
			if ( ( $row['status'] ?? '' ) === 'enabled'
				&& ( $row['url'] ?? '' ) === $spec['source']
				&& ( $row['action_data'] ?? '' ) === $spec['old_target'] ) {
				$target['redirections'][ $key ]['action_data'] = $spec['new_target'];
				$target['redirections'][ $key ]['action_code'] = $spec['code'];
				$target['redirections'][ $key ]['status']      = $spec['status'];
			}
		}

		return $target;
	}

	/**
	 * Summarizes human-readable diffs between two snapshots.
	 *
	 * @param array<string, mixed> $before Previous state.
	 * @param array<string, mixed> $after  Target state.
	 * @return array<string, mixed>
	 */
	public static function summarize( array $before, array $after ): array {
		$changes = array(
			'index_paged_archives' => null,
			'hub_titles'           => array(),
			'redirections'         => array(),
		);

		if ( $before['index_paged_archives'] !== $after['index_paged_archives'] ) {
			$changes['index_paged_archives'] = array(
				'from' => $before['index_paged_archives'],
				'to'   => $after['index_paged_archives'],
			);
		}

		foreach ( (array) $after['hub_titles'] as $post_id => $title ) {
			if ( ( $before['hub_titles'][ $post_id ] ?? null ) !== $title ) {
				$changes['hub_titles'][ $post_id ] = array(
					'from' => $before['hub_titles'][ $post_id ] ?? null,
					'to'   => $title,
				);
			}
		}

		foreach ( (array) $after['redirections'] as $item_id => $row ) {
			if ( ( $before['redirections'][ $item_id ] ?? null ) !== $row ) {
				$changes['redirections'][ $item_id ] = array(
					'from' => $before['redirections'][ $item_id ] ?? null,
					'to'   => $row,
				);
			}
		}

		return $changes;
	}

	/**
	 * Writes only changed fields from $target relative to $current.
	 *
	 * @param array<string, mixed> $current Snapshot before write.
	 * @param array<string, mixed> $target  Desired state.
	 */
	public static function write( array $current, array $target ): void {
		global $wpdb;

		if ( $current['index_paged_archives'] !== $target['index_paged_archives'] ) {
			$settings = get_option( 'indexpilot_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
			if ( ! isset( $settings['general'] ) || ! is_array( $settings['general'] ) ) {
				$settings['general'] = array();
			}
			if ( null === $target['index_paged_archives'] ) {
				unset( $settings['general']['index_paged_archives'] );
			} else {
				$settings['general']['index_paged_archives'] = (bool) $target['index_paged_archives'];
			}
			update_option( 'indexpilot_settings', $settings );
			wp_cache_delete( 'indexpilot_settings', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}

		foreach ( (array) $target['hub_titles'] as $post_id => $title ) {
			$id = (int) $post_id;
			if ( ( $current['hub_titles'][ $post_id ] ?? null ) === $title ) {
				continue;
			}
			if ( '' === (string) $title ) {
				delete_post_meta( $id, '_indexpilot_title' );
			} else {
				update_post_meta( $id, '_indexpilot_title', (string) $title );
			}
			clean_post_cache( $id );
		}

		$rd_table   = $wpdb->prefix . 'redirection_items';
		$rd_changed = false;
		foreach ( (array) $target['redirections'] as $item_id => $row ) {
			if ( ( $current['redirections'][ $item_id ] ?? null ) === $row || ! is_array( $row ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reversible single-row update in Redirection table.
			$updated = $wpdb->update(
				$rd_table,
				array(
					'action_data' => (string) $row['action_data'],
					'action_code' => (int) $row['action_code'],
					'status'      => (string) $row['status'],
				),
				array( 'id' => (int) $item_id ),
				array( '%s', '%d', '%s' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				WP_CLI::error( 'Failed to update redirection_items row ' . (int) $item_id );
			}
			$rd_changed = true;
		}
		if ( $rd_changed ) {
			delete_option( 'indexpilot_redirected_posts' );
			delete_option( 'indexpilot_sitemap_generation' );
		}
	}

	/**
	 * Builds a selective rollback target restoring only fields still matching the applied state.
	 *
	 * @param array<string, mixed> $current Current snapshot.
	 * @param array<string, mixed> $backup  Decoded backup JSON.
	 * @return array{target: array<string, mixed>, skipped: list<string>}
	 */
	public static function rollback_target( array $current, array $backup ): array {
		$before  = is_array( $backup['before'] ?? null ) ? $backup['before'] : array();
		$applied = is_array( $backup['applied'] ?? null ) ? $backup['applied'] : array();
		$target  = $current;
		$skipped = array();

		if ( array_key_exists( 'index_paged_archives', $before ) && array_key_exists( 'index_paged_archives', $applied ) ) {
			if ( $current['index_paged_archives'] === $applied['index_paged_archives'] ) {
				$target['index_paged_archives'] = $before['index_paged_archives'];
			} elseif ( $current['index_paged_archives'] !== $before['index_paged_archives'] ) {
				$skipped[] = 'index_paged_archives';
			}
		}

		foreach ( array( 'hub_titles', 'redirections' ) as $group ) {
			if ( ! is_array( $before[ $group ] ?? null ) || ! is_array( $applied[ $group ] ?? null ) ) {
				continue;
			}
			foreach ( $before[ $group ] as $key => $old_val ) {
				$cur_val = $current[ $group ][ $key ] ?? null;
				$app_val = $applied[ $group ][ $key ] ?? null;
				if ( $cur_val === $app_val ) {
					$target[ $group ][ $key ] = $old_val;
				} elseif ( $cur_val !== $old_val ) {
					$skipped[] = $group . ':' . $key;
				}
			}
		}

		return array(
			'target'  => $target,
			'skipped' => $skipped,
		);
	}

	/**
	 * Validates that a backup path is absolute, not a symlink, outside ABSPATH, and resides in a private 0700 directory.
	 *
	 * @param string $backup Absolute backup file path.
	 * @return string Validated real parent directory path.
	 */
	private static function validate_backup_dir( string $backup ): string {
		if ( '' === $backup || ! str_starts_with( $backup, '/' ) || is_link( $backup ) ) {
			WP_CLI::error( 'Backup path must be an absolute non-symlink path: ' . $backup );
		}
		$dir = realpath( dirname( $backup ) );
		if ( false === $dir || ! is_dir( $dir ) ) {
			WP_CLI::error( 'Backup directory must exist as a private 0700 directory outside ABSPATH: ' . dirname( $backup ) );
		}
		$abs_real = realpath( ABSPATH );
		$abs_norm = false !== $abs_real ? rtrim( $abs_real, '/' ) . '/' : rtrim( ABSPATH, '/' ) . '/';
		if ( str_starts_with( rtrim( $dir, '/' ) . '/', $abs_norm ) ) {
			WP_CLI::error( 'Refusing to use backup path inside web root: ' . $backup );
		}
		$perms = fileperms( $dir );
		if ( false === $perms || 0 !== ( $perms & 0077 ) ) {
			WP_CLI::error( 'Backup directory must have private 0700 permissions: ' . $dir );
		}
		return $dir;
	}

	/**
	 * Atomically writes and verifies a 0600 backup file using O_EXCL semantics (no symlink follow).
	 *
	 * @param string               $backup  Target absolute backup file path.
	 * @param array<string, mixed> $payload Backup payload.
	 */
	private static function write_backup( string $backup, array $payload ): void {
		self::validate_backup_dir( $backup );
		try {
			$encoded = json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			WP_CLI::error( 'Failed to encode backup JSON: ' . $e->getMessage() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- O_EXCL ('xb') atomic backup creation prevents symlink overwrite and TOCTOU.
		$handle = @fopen( $backup, 'xb' );
		if ( false === $handle ) {
			WP_CLI::error( 'Refusing to overwrite existing backup or unable to create file: ' . $backup );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- enforce 0600 and fsync before DB mutation.
			if ( ! chmod( $backup, 0600 ) || strlen( $encoded ) !== fwrite( $handle, $encoded ) || ! fflush( $handle ) || ! fsync( $handle ) ) {
				WP_CLI::error( 'Failed to flush private backup file: ' . $backup );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- close O_EXCL backup handle.
			fclose( $handle );
		}
		clearstatcache( true, $backup );
		$file_perms = fileperms( $backup );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-back verification before DB write.
		if ( is_link( $backup ) || ! is_file( $backup ) || false === $file_perms || 0 !== ( $file_perms & 0077 ) || file_get_contents( $backup ) !== $encoded ) {
			WP_CLI::error( 'Backup verification failed before DB write: ' . $backup );
		}
	}

	/**
	 * Safely reads and validates a private backup JSON file for rollback on the matching site.
	 *
	 * @param string $backup Absolute backup file path.
	 * @return array<string, mixed>
	 */
	private static function read_backup( string $backup ): array {
		self::validate_backup_dir( $backup );
		$file_perms = fileperms( $backup );
		if ( ! is_file( $backup ) || ! is_readable( $backup ) || false === $file_perms || 0 !== ( $file_perms & 0077 ) ) {
			WP_CLI::error( 'Backup file must exist, be readable, and have private 0600 permissions: ' . $backup );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI rollback reading verified local backup JSON.
		$raw     = file_get_contents( $backup );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $decoded ) || ! is_array( $decoded['before'] ?? null ) || ! is_array( $decoded['applied'] ?? null ) ) {
			WP_CLI::error( 'Invalid or incomplete backup JSON (requires before & applied maps): ' . $backup );
		}
		if ( ( $decoded['site_url'] ?? null ) !== home_url( '/' ) ) {
			WP_CLI::error( 'Backup site_url mismatch: refusing cross-environment rollback.' );
		}
		return $decoded;
	}

	/**
	 * CLI entrypoint.
	 *
	 * @param array<int, string> $args Raw WP-CLI arguments.
	 */
	public static function main( array $args ): void {
		$opts    = self::options( $args );
		$current = self::snapshot();

		if ( 'dry_run' === $opts['mode'] ) {
			$target = self::target( $current );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'mode'    => 'dry_run',
						'changes' => self::summarize( $current, $target ),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				)
			);
			return;
		}

		if ( 'apply' === $opts['mode'] ) {
			$target  = self::target( $current );
			$payload = array(
				'created_at' => gmdate( 'c' ),
				'site_url'   => home_url( '/' ),
				'before'     => $current,
				'applied'    => $target,
			);
			self::write_backup( $opts['backup'], $payload );
			self::write( $current, $target );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'mode'    => 'apply',
						'backup'  => $opts['backup'],
						'changes' => self::summarize( $current, $target ),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				)
			);
			return;
		}

		$decoded = self::read_backup( $opts['backup'] );
		$plan    = self::rollback_target( $current, $decoded );
		self::write( $current, $plan['target'] );
		WP_CLI::line(
			(string) wp_json_encode(
				array(
					'mode'    => 'rollback',
					'backup'  => $opts['backup'],
					'changes' => self::summarize( $current, $plan['target'] ),
					'skipped' => $plan['skipped'],
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	HS_Seo_Recovery_20261214::main( isset( $args ) && is_array( $args ) ? $args : array() );
}
