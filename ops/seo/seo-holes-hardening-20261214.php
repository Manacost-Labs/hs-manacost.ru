<?php
/**
 * Bounded, idempotent, reversible WP-CLI migration closing verified SEO holes on hs-manacost.ru.
 *
 * Run as the PHP-FPM user:
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/seo/seo-holes-hardening-20261214.php \
 *     mode=dry_run|apply|rollback [backup=/var/backups/hs-manacost-seo/seo-holes-hardening-20261214.json]
 *
 * Changes owned by this runner:
 *  1. Verify active front page ID 168224; move zero-traffic test pages (109275, 295452) to draft.
 *  2. Mark utility/thin zero-traffic pages (316963 /account/, 316688 /net-dostupa/, 8875, 4105, 4103, 4086, 187146, 29818)
 *     with _indexpilot_noindex = 1 to remove them from sitemap-pt-page-1.xml and fix /account/ robots mismatch.
 *  3. Configure indexpilot_settings[taxonomies][deck_mode] = noindex + sitemap=false (removes sitemap-tax-deck_mode-1.xml)
 *     and fix indexpilot_settings[special][home][description] (removes typo and obsolete Legends of Runeterra reference).
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plans, applies and rolls back the 2026-12-14 SEO hole-hardening DB changes.
 */
final class HS_Seo_Holes_Hardening_20261214 {

	public const EXPECTED_FRONT_PAGE = 168224;

	/**
	 * Forgotten zero-traffic test pages to move to draft.
	 */
	public const DRAFT_PAGES = array(
		109275, // /proba-home-page/.
		295452, // /test-2/.
	);

	/**
	 * Utility and thin zero-traffic stub pages to exclude from sitemap and indexing.
	 */
	public const NOINDEX_PAGES = array(
		316963, // /account/ (fixes X-Robots-Tag noindex vs meta index contradiction + sitemap leak).
		316688, // /net-dostupa/.
		8875,   // /turnirnaya-setka/ ("11111").
		4105,   // /turnir-64-up/ (empty).
		4103,   // /turnir-512-up/ (48-byte stub).
		4086,   // /turnir-reg/ (2015 image stub).
		187146, // /reklama-2/ (duplicate ad test page).
		29818,  // /welcome/ (empty 2016 ad stub).
	);

	public const HOME_DESCRIPTION = 'Актуальные гайды, топ колоды Стандарта и Вольного, тир-лист героев и сборки Полей сражений Hearthstone (Хартстоун) на Манакост.';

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
		foreach ( $args as $arg ) {
			list( $key, $value ) = array_pad( explode( '=', (string) $arg, 2 ), 2, '' );
			if ( array_key_exists( $key, $options ) ) {
				$options[ $key ] = $value;
			}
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
	 * Pure transform updating deck_mode taxonomy and home description inside indexpilot_settings.
	 *
	 * @param array<string, mixed>|null $settings Existing indexpilot_settings option or null.
	 * @return array<string, mixed>|null
	 */
	public static function transform_settings( ?array $settings ): ?array {
		if ( null === $settings ) {
			return null;
		}
		$next = $settings;
		if ( ! is_array( $next['taxonomies'] ?? null ) ) {
			$next['taxonomies'] = array();
		}
		if ( ! is_array( $next['taxonomies']['deck_mode'] ?? null ) ) {
			$next['taxonomies']['deck_mode'] = array();
		}
		$next['taxonomies']['deck_mode']['noindex'] = true;
		$next['taxonomies']['deck_mode']['sitemap'] = false;

		if ( ! is_array( $next['special'] ?? null ) ) {
			$next['special'] = array();
		}
		if ( ! is_array( $next['special']['home'] ?? null ) ) {
			$next['special']['home'] = array();
		}
		$next['special']['home']['description'] = self::HOME_DESCRIPTION;

		return $next;
	}

	/**
	 * Captures current state of all owned posts, meta keys, and IndexPilot setting slices.
	 *
	 * @return array<string, mixed>
	 */
	public static function snapshot(): array {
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

		$statuses = array();
		foreach ( self::DRAFT_PAGES as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				$statuses[ (string) $post_id ] = (string) $post->post_status;
			}
		}

		$noindex = array();
		foreach ( self::NOINDEX_PAGES as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				$noindex[ (string) $post_id ] = (string) get_post_meta( $post_id, '_indexpilot_noindex', true );
			}
		}

		$raw_settings = get_option( 'indexpilot_settings', null );
		$settings     = is_array( $raw_settings ) ? array(
			'deck_mode'        => is_array( $raw_settings['taxonomies']['deck_mode'] ?? null ) ? $raw_settings['taxonomies']['deck_mode'] : array(),
			'home_description' => (string) ( $raw_settings['special']['home']['description'] ?? '' ),
		) : null;

		return array(
			'front_page' => $front_id,
			'statuses'   => $statuses,
			'noindex'    => $noindex,
			'settings'   => $settings,
		);
	}

	/**
	 * Computes desired target state from current snapshot.
	 *
	 * @param array<string, mixed> $current Snapshot.
	 * @return array<string, mixed>
	 */
	public static function target( array $current ): array {
		$target = $current;
		foreach ( $target['statuses'] as $post_id => $status ) {
			if ( 'publish' === $status ) {
				$target['statuses'][ $post_id ] = 'draft';
			}
		}
		foreach ( array_keys( $target['noindex'] ) as $post_id ) {
			$target['noindex'][ $post_id ] = '1';
		}
		if ( is_array( $target['settings'] ) ) {
			$dm = is_array( $target['settings']['deck_mode'] ?? null ) ? $target['settings']['deck_mode'] : array();
			$dm['noindex'] = true;
			$dm['sitemap'] = false;
			$target['settings']['deck_mode']        = $dm;
			$target['settings']['home_description'] = self::HOME_DESCRIPTION;
		}
		return $target;
	}

	/**
	 * Summarizes diffs cleanly.
	 *
	 * @param array<string, mixed> $before Previous state.
	 * @param array<string, mixed> $after  Target state.
	 * @return array<string, mixed>
	 */
	public static function summarize( array $before, array $after ): array {
		$changes = array(
			'statuses' => array(),
			'noindex'  => array(),
			'settings' => array(),
		);
		foreach ( $after['statuses'] as $post_id => $status ) {
			if ( ( $before['statuses'][ $post_id ] ?? null ) !== $status ) {
				$changes['statuses'][ $post_id ] = array(
					'from' => $before['statuses'][ $post_id ] ?? null,
					'to'   => $status,
				);
			}
		}
		foreach ( $after['noindex'] as $post_id => $val ) {
			if ( ( $before['noindex'][ $post_id ] ?? null ) !== $val ) {
				$changes['noindex'][ $post_id ] = array(
					'from' => $before['noindex'][ $post_id ] ?? null,
					'to'   => $val,
				);
			}
		}
		if ( is_array( $after['settings'] ) && is_array( $before['settings'] ) ) {
			if ( ( $before['settings']['deck_mode'] ?? null ) !== ( $after['settings']['deck_mode'] ?? null ) ) {
				$changes['settings']['deck_mode'] = array(
					'from' => $before['settings']['deck_mode'] ?? null,
					'to'   => $after['settings']['deck_mode'] ?? null,
				);
			}
			if ( ( $before['settings']['home_description'] ?? null ) !== ( $after['settings']['home_description'] ?? null ) ) {
				$changes['settings']['home_description'] = array(
					'from' => $before['settings']['home_description'] ?? null,
					'to'   => $after['settings']['home_description'] ?? null,
				);
			}
		}
		return $changes;
	}

	/**
	 * Writes only changed fields from $target relative to $current.
	 *
	 * @param array<string, mixed> $current Snapshot before write.
	 * @param array<string, mixed> $target  Target state.
	 */
	public static function write( array $current, array $target ): void {
		$kses_removed = false;
		if ( function_exists( 'kses_remove_filters' ) ) {
			kses_remove_filters();
			$kses_removed = true;
		}
		try {
			foreach ( $target['statuses'] as $post_id => $status ) {
				$id = (int) $post_id;
				if ( ( $current['statuses'][ $post_id ] ?? null ) === $status ) {
					continue;
				}
				$res = wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => (string) $status,
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					WP_CLI::error( "Failed to update status for post {$id}: " . $res->get_error_message() );
				}
				clean_post_cache( $id );
			}

			foreach ( $target['noindex'] as $post_id => $val ) {
				$id = (int) $post_id;
				if ( ( $current['noindex'][ $post_id ] ?? null ) === $val ) {
					continue;
				}
				if ( '' === (string) $val ) {
					delete_post_meta( $id, '_indexpilot_noindex' );
				} else {
					update_post_meta( $id, '_indexpilot_noindex', (string) $val );
				}
				clean_post_cache( $id );
			}

			if ( is_array( $target['settings'] ) && $current['settings'] !== $target['settings'] ) {
				$raw = get_option( 'indexpilot_settings', null );
				if ( is_array( $raw ) ) {
					if ( ! is_array( $raw['taxonomies'] ?? null ) ) {
						$raw['taxonomies'] = array();
					}
					$raw['taxonomies']['deck_mode'] = $target['settings']['deck_mode'];
					if ( ! is_array( $raw['special'] ?? null ) ) {
						$raw['special'] = array();
					}
					if ( ! is_array( $raw['special']['home'] ?? null ) ) {
						$raw['special']['home'] = array();
					}
					$raw['special']['home']['description'] = (string) $target['settings']['home_description'];
					update_option( 'indexpilot_settings', $raw );
					if ( function_exists( 'wp_generate_uuid4' ) && false !== get_option( 'indexpilot_sitemap_generation', false ) ) {
						update_option( 'indexpilot_sitemap_generation', wp_generate_uuid4() );
					}
					wp_cache_delete( 'indexpilot_settings', 'options' );
					wp_cache_delete( 'indexpilot_sitemap_generation', 'options' );
					wp_cache_delete( 'alloptions', 'options' );
				}
			}
		} finally {
			if ( $kses_removed && function_exists( 'kses_init_filters' ) ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Builds a selective rollback target preserving later manual edits.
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

		foreach ( array( 'statuses', 'noindex' ) as $group ) {
			if ( ! is_array( $before[ $group ] ?? null ) || ! is_array( $applied[ $group ] ?? null ) ) {
				continue;
			}
			foreach ( $before[ $group ] as $post_id => $old_val ) {
				$cur_val = $current[ $group ][ $post_id ] ?? null;
				$app_val = $applied[ $group ][ $post_id ] ?? null;
				if ( $cur_val === $app_val ) {
					$target[ $group ][ $post_id ] = $old_val;
				} elseif ( $cur_val !== $old_val ) {
					$skipped[] = $group . ':' . $post_id;
				}
			}
		}

		if ( is_array( $before['settings'] ?? null ) && is_array( $applied['settings'] ?? null ) && is_array( $current['settings'] ?? null ) ) {
			foreach ( array( 'deck_mode', 'home_description' ) as $field ) {
				$cur_v = $current['settings'][ $field ] ?? null;
				$app_v = $applied['settings'][ $field ] ?? null;
				$old_v = $before['settings'][ $field ] ?? null;
				if ( $cur_v === $app_v ) {
					$target['settings'][ $field ] = $old_v;
				} elseif ( $cur_v !== $old_v ) {
					$skipped[] = 'settings:' . $field;
				}
			}
		}

		return array(
			'target'  => $target,
			'skipped' => $skipped,
		);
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
			if ( file_exists( $opts['backup'] ) ) {
				WP_CLI::error( 'Refusing to overwrite existing backup file: ' . $opts['backup'] );
			}
			$target = self::target( $current );
			$dir    = dirname( $opts['backup'] );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				WP_CLI::error( 'Unable to create backup directory: ' . $dir );
			}
			$payload = array(
				'created_at' => gmdate( 'c' ),
				'site_url'   => home_url( '/' ),
				'before'     => $current,
				'applied'    => $target,
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI backup artifact written before mutating WordPress DB.
			if ( false === file_put_contents( $opts['backup'], (string) wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) {
				WP_CLI::error( 'Failed to write backup file: ' . $opts['backup'] );
			}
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

		if ( ! is_readable( $opts['backup'] ) ) {
			WP_CLI::error( 'Backup file not readable: ' . $opts['backup'] );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI rollback reading local backup JSON.
		$decoded = json_decode( (string) file_get_contents( $opts['backup'] ), true );
		if ( ! is_array( $decoded ) ) {
			WP_CLI::error( 'Invalid JSON in backup file: ' . $opts['backup'] );
		}
		$plan = self::rollback_target( $current, $decoded );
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
	HS_Seo_Holes_Hardening_20261214::main( isset( $args ) && is_array( $args ) ? $args : array() );
}
