<?php
/**
 * Bounded, idempotent, reversible WP-CLI migration for Manacost-SEO-Fixes.md and Manacost-SEO-Top1.md.
 *
 * Run as the PHP-FPM user:
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/seo/seo-plans-20261214.php \
 *     mode=dry_run|apply|rollback [backup=/var/backups/hs-manacost-seo/seo-plans-20261214.json]
 *
 * Changes owned by this runner:
 *  1. Verify active front page ID 168224; move test homepages, redirected old pages and beta VIP stub to draft.
 *  2. Mark legacy shortcode/archive pages with _indexpilot_noindex = 1 without deleting archives.
 *  3. Disable IndexPilot regex redirect #1067 that redirected all /deck-archetype/* URLs to /hearthstone-top-decks/.
 *  4. Update _indexpilot_title on /battleground-meta/ (ID 326822) while preserving URL and VIP lock.
 *  5. Insert 4 idempotent contextual links into posts 326739, 324927, 326755 and 327150.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plans, applies and rolls back the 2026-12-14 SEO content, redirect and metadata changes.
 */
final class HS_Seo_Plans_20261214 {

	public const EXPECTED_FRONT_PAGE = 168224;

	/**
	 * Published pages to move to draft: test homepages (1.2), 301-redirected legacy pages (1.1, 2.3)
	 * and the beta VIP test page (2.3).
	 */
	public const DRAFT_PAGES = array(
		295388, // /novaya-glavnaya-stranica/.
		112600, // /proba-glavnoj-stranicy/.
		96264,  // /testtest/.
		295843, // /arena-tir-list/ -> 301 /arena/class-tier-list/.
		1764,   // /shaman-decks/ -> 301 /hearthstone-top-decks/shaman/.
		297840, // /strategii-bg/ -> 301 /battleground/strategies/.
		311393, // /archetypes/ -> 301 /hearthstone-top-decks/.
		294811, // /beta-test-vip/.
	);

	/**
	 * Published legacy archive/tool pages kept accessible (HTTP 200) but excluded from indexing & sitemap.
	 */
	public const NOINDEX_PAGES = array(
		294750, // /statistika-ot-firestone/.
		294829, // /metastat/.
		295404, // /biblioteka-kart/ (referenced by HS_Manacost_SEO_Content::library_robots).
		117559, // /strimy-2/.
		3574,
		4093,
		4096,
		4097,
		4100,
		4104,
		8537,
		9326,
		37890,
		37976,
		37977,
		37978,
	);

	public const ARCHETYPE_REDIRECT_ID = 1067;

	public const BG_META_POST_ID = 326822;
	public const BG_META_TITLE   = 'Мета Полей сражений в 15 сезоне — тир-лист стратегий и хрономалии';

	/**
	 * Contextual link insertions keyed by post ID.
	 *
	 * @return array<int, array{needle: string, anchor: string, position: string, html: string}>
	 */
	public static function link_specs(): array {
		return array(
			326739 => array(
				'needle'   => '/battleground/games/?hero=BG37_HERO_301',
				'anchor'   => '[hs_bg_game id="803b15a8"]',
				'position' => 'after',
				'html'     => "\n\n" . '<p>Смотрите также <a href="https://hs-manacost.ru/battleground/games/?hero=BG37_HERO_301">финальные столы и сборки Вечноса</a> в реальных партиях на Полях сражений.</p>',
			),
			324927 => array(
				'needle'   => 'https://hs-manacost.ru/hearthstone-top-decks/',
				'anchor'   => '<h4><img',
				'position' => 'before',
				'html'     => '<p>Если после патча список изменился, проверьте <a href="https://hs-manacost.ru/hearthstone-top-decks/">свежие колоды ХС</a> с кодами и статистикой.</p>' . "\n\n",
			),
			326755 => array(
				'needle'   => 'https://hs-manacost.ru/hearthstone-top-decks/voin/',
				'anchor'   => '[hs_deck id="327320"]',
				'position' => 'after',
				'html'     => "\n\n" . '<p>Сравните <a href="https://hs-manacost.ru/hearthstone-top-decks/voin/">другие колоды Воина</a> или посмотрите <a href="https://hs-manacost.ru/hearthstone-top-decks/">колоды всех классов</a>.</p>',
			),
			327150 => array(
				'needle'   => 'https://hs-manacost.ru/battleground/heroes/',
				'anchor'   => '[/su_note]',
				'position' => 'before_last',
				'html'     => "\n\n" . '<p>Проверьте <a href="https://hs-manacost.ru/battleground/heroes/">тир-лист героев</a> и <a href="https://hs-manacost.ru/category/polya-srazhenij/">актуальные стратегии Полей сражений</a>.</p>' . "\n",
			),
		);
	}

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
	 * Pure content transform for inserting one contextual link idempotently.
	 *
	 * @param string                                                                 $content Existing post_content.
	 * @param array{needle: string, anchor: string, position: string, html: string}  $spec    Link insertion spec.
	 */
	public static function insert_link( string $content, array $spec ): string {
		if ( false !== strpos( $content, $spec['needle'] ) ) {
			return $content;
		}
		$anchor = $spec['anchor'];
		$pos    = 'before_last' === $spec['position'] ? strrpos( $content, $anchor ) : strpos( $content, $anchor );
		if ( false === $pos ) {
			return rtrim( $content ) . "\n\n" . trim( $spec['html'] );
		}
		if ( 'after' === $spec['position'] ) {
			$insert_at = $pos + strlen( $anchor );
			return substr( $content, 0, $insert_at ) . $spec['html'] . substr( $content, $insert_at );
		}
		return substr( $content, 0, $pos ) . $spec['html'] . substr( $content, $pos );
	}

	/**
	 * Captures the current state of every post, meta key and redirect row owned by this runner.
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

		$redirect_table = $wpdb->prefix . 'indexpilot_redirects';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration reading IndexPilot's custom redirects table.
		$has_redirects_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $redirect_table ) ) === $redirect_table;
		$redirect_row        = null;
		if ( $has_redirects_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration reading IndexPilot's custom redirects table.
			$redirect_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, source, target, enabled FROM `' . esc_sql( $redirect_table ) . '` WHERE id = %d',
					self::ARCHETYPE_REDIRECT_ID
				),
				ARRAY_A
			);
		}

		$bg_meta_post  = get_post( self::BG_META_POST_ID );
		$bg_meta_title = $bg_meta_post instanceof WP_Post ? (string) get_post_meta( self::BG_META_POST_ID, '_indexpilot_title', true ) : null;

		$contents = array();
		foreach ( array_keys( self::link_specs() ) as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				$contents[ (string) $post_id ] = (string) $post->post_content;
			}
		}

		return array(
			'front_page'    => $front_id,
			'statuses'      => $statuses,
			'noindex'       => $noindex,
			'redirect_1067' => is_array( $redirect_row ) ? array(
				'id'      => (int) $redirect_row['id'],
				'source'  => (string) $redirect_row['source'],
				'target'  => (string) $redirect_row['target'],
				'enabled' => (int) $redirect_row['enabled'],
			) : null,
			'bg_meta_title' => $bg_meta_title,
			'contents'      => $contents,
		);
	}

	/**
	 * Computes the desired target state from the current snapshot.
	 *
	 * @param array<string, mixed> $current Snapshot from snapshot().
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
		if ( is_array( $target['redirect_1067'] ) && false !== strpos( (string) ( $target['redirect_1067']['source'] ?? '' ), 'deck-archetype' ) ) {
			$target['redirect_1067']['enabled'] = 0;
		}
		if ( null !== $target['bg_meta_title'] ) {
			$target['bg_meta_title'] = self::BG_META_TITLE;
		}
		$specs = self::link_specs();
		foreach ( $target['contents'] as $post_id => $content ) {
			$id = (int) $post_id;
			if ( isset( $specs[ $id ] ) ) {
				$target['contents'][ $post_id ] = self::insert_link( (string) $content, $specs[ $id ] );
			}
		}
		return $target;
	}

	/**
	 * Summarizes human-readable diffs without dumping full post HTML.
	 *
	 * @param array<string, mixed> $before Previous state.
	 * @param array<string, mixed> $after  Target state.
	 * @return array<string, mixed>
	 */
	public static function summarize( array $before, array $after ): array {
		$changes = array(
			'statuses'      => array(),
			'noindex'       => array(),
			'redirect_1067' => null,
			'bg_meta_title' => null,
			'contents'      => array(),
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
		if ( ( $before['redirect_1067']['enabled'] ?? null ) !== ( $after['redirect_1067']['enabled'] ?? null ) ) {
			$changes['redirect_1067'] = array(
				'from' => $before['redirect_1067']['enabled'] ?? null,
				'to'   => $after['redirect_1067']['enabled'] ?? null,
			);
		}
		if ( $before['bg_meta_title'] !== $after['bg_meta_title'] ) {
			$changes['bg_meta_title'] = array(
				'from' => $before['bg_meta_title'],
				'to'   => $after['bg_meta_title'],
			);
		}
		foreach ( $after['contents'] as $post_id => $html ) {
			$old = (string) ( $before['contents'][ $post_id ] ?? '' );
			if ( $old !== $html ) {
				$changes['contents'][ $post_id ] = array(
					'before_sha256' => hash( 'sha256', $old ),
					'after_sha256'  => hash( 'sha256', (string) $html ),
					'delta_bytes'   => strlen( (string) $html ) - strlen( $old ),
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

		// WP-CLI runs as user 0 unless --user is passed; bypass KSES so wp_update_post()
		// never strips existing editor HTML or breaks rollback content equality.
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

			if ( is_array( $target['redirect_1067'] ) && ( $current['redirect_1067']['enabled'] ?? null ) !== $target['redirect_1067']['enabled'] ) {
				$redirect_table = $wpdb->prefix . 'indexpilot_redirects';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reversible update on IndexPilot's custom redirects table.
				$updated = $wpdb->update(
					$redirect_table,
					array( 'enabled' => (int) $target['redirect_1067']['enabled'] ),
					array( 'id' => self::ARCHETYPE_REDIRECT_ID ),
					array( '%d' ),
					array( '%d' )
				);
				if ( false === $updated ) {
					WP_CLI::error( 'Failed to update indexpilot_redirects row ' . self::ARCHETYPE_REDIRECT_ID );
				}
				if ( class_exists( '\\IndexPilot\\Redirects\\WpStore' ) ) {
					$store = new \IndexPilot\Redirects\WpStore( $wpdb );
					$store->rebuild_index();
				}
				wp_cache_delete( 'indexpilot_redirect_index', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}

			if ( null !== $target['bg_meta_title'] && $current['bg_meta_title'] !== $target['bg_meta_title'] ) {
				if ( '' === (string) $target['bg_meta_title'] ) {
					delete_post_meta( self::BG_META_POST_ID, '_indexpilot_title' );
				} else {
					update_post_meta( self::BG_META_POST_ID, '_indexpilot_title', (string) $target['bg_meta_title'] );
				}
				clean_post_cache( self::BG_META_POST_ID );
			}

			foreach ( $target['contents'] as $post_id => $html ) {
				$id = (int) $post_id;
				if ( ( $current['contents'][ $post_id ] ?? null ) === $html ) {
					continue;
				}
				$res = wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => wp_slash( (string) $html ),
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					WP_CLI::error( "Failed to update post_content for post {$id}: " . $res->get_error_message() );
				}
				clean_post_cache( $id );
			}
		} finally {
			if ( $kses_removed && function_exists( 'kses_init_filters' ) ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Builds a rollback target that restores only fields still matching the applied values,
	 * preserving any later editorial edits.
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

		foreach ( array( 'statuses', 'noindex', 'contents' ) as $group ) {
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

		if ( is_array( $before['redirect_1067'] ?? null ) && is_array( $applied['redirect_1067'] ?? null ) && is_array( $current['redirect_1067'] ?? null ) ) {
			if ( ( $current['redirect_1067']['enabled'] ?? null ) === ( $applied['redirect_1067']['enabled'] ?? null ) ) {
				$target['redirect_1067']['enabled'] = (int) $before['redirect_1067']['enabled'];
			} elseif ( ( $current['redirect_1067']['enabled'] ?? null ) !== ( $before['redirect_1067']['enabled'] ?? null ) ) {
				$skipped[] = 'redirect_1067';
			}
		}

		if ( array_key_exists( 'bg_meta_title', $before ) && array_key_exists( 'bg_meta_title', $applied ) ) {
			if ( $current['bg_meta_title'] === $applied['bg_meta_title'] ) {
				$target['bg_meta_title'] = $before['bg_meta_title'];
			} elseif ( $current['bg_meta_title'] !== $before['bg_meta_title'] ) {
				$skipped[] = 'bg_meta_title';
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
			WP_CLI::line( (string) wp_json_encode( array( 'mode' => 'dry_run', 'changes' => self::summarize( $current, $target ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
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
			WP_CLI::line( (string) wp_json_encode( array( 'mode' => 'apply', 'backup' => $opts['backup'], 'changes' => self::summarize( $current, $target ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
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
	HS_Seo_Plans_20261214::main( isset( $args ) && is_array( $args ) ? $args : array() );
}
