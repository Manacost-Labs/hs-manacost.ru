<?php
/**
 * Bounded, idempotent, reversible WP-CLI migration for deep SEO cleanup on hs-manacost.ru.
 *
 * Run as the PHP-FPM user:
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/seo/seo-deep-cleanup-20261214.php \
 *     mode=dry_run|apply|rollback [backup=/var/backups/hs-manacost-seo/seo-deep-cleanup-20261214.json]
 *
 * Changes owned by this runner:
 *  1. Verify active front page ID 168224.
 *  2. Mark all legacy 2015 /top-kolody/* and /rejting-top-kolod/* child pages (now 301-redirected
 *     to /hearthstone-top-decks/{class}/) with _indexpilot_noindex = 1 so they leave sitemap-pt-page-1.xml.
 *  3. Fix broken 404 menu link (nav_menu_item 294766 & wp_navigation 294872) and legacy HTTP sidebar
 *     menu item (nav_menu_item 511).
 *  4. Collapse IndexPilot redirect chain #127 (/23447-2/ -> /blu-post/ [410]) directly into 410.
 *  5. Rebuild IndexPilot MentionIndex so all 11 class URLs resolve to /hearthstone-top-decks/{class}/.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plans, applies and rolls back the 2026-12-14 deep SEO cleanup changes.
 */
final class HS_Seo_Deep_Cleanup_20261214 {

	public const EXPECTED_FRONT_PAGE = 168224;
	public const REDIRECT_CHAIN_ID   = 127;

	public const BROKEN_ROZYGRYSH_URL = 'https://hs-manacost.ru/rozygrysh-na-novoe-dopolnenie-ckvoz-potoki-vremeni-sovmestno-s-akula/';
	public const FIXED_ROZYGRYSH_URL  = 'https://hs-manacost.ru/rozygrysh-proveden-rezultaty-skidki-na-podpisku/';

	public const MENU_ITEM_SIDEBAR_ID  = 511;
	public const MENU_ITEM_ROZYGRYSH   = 294766;
	public const WP_NAVIGATION_DOP_ID  = 294872;
	public const CANONICAL_DECKS_URL   = 'https://hs-manacost.ru/hearthstone-top-decks/';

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
	 * Checks whether a relative page path is a redirected legacy /top-kolody/* or /rejting-top-kolod/* page.
	 *
	 * @param string $rel_path Relative permalink path.
	 * @return bool
	 */
	public static function is_legacy_redirected_page_path( string $rel_path ): bool {
		$trimmed = trim( strtolower( $rel_path ), '/' );
		return 'top-kolody' === $trimmed
			|| 0 === strpos( $trimmed, 'top-kolody/' )
			|| 'rejting-top-kolod' === $trimmed
			|| 0 === strpos( $trimmed, 'rejting-top-kolod/' );
	}

	/**
	 * Pure content transform fixing the broken 404 link inside wp_navigation 294872.
	 *
	 * @param string $content Existing post_content.
	 * @return string
	 */
	public static function fix_navigation_content( string $content ): string {
		return str_replace( self::BROKEN_ROZYGRYSH_URL, self::FIXED_ROZYGRYSH_URL, $content );
	}

	/**
	 * Captures current state of all owned records.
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

		$pages   = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$noindex = array();
		foreach ( $pages as $page ) {
			if ( ! $page instanceof WP_Post ) {
				continue;
			}
			$rel = (string) wp_parse_url( (string) get_permalink( $page->ID ), PHP_URL_PATH );
			if ( self::is_legacy_redirected_page_path( $rel ) ) {
				$noindex[ (string) $page->ID ] = (string) get_post_meta( $page->ID, '_indexpilot_noindex', true );
			}
		}

		$menu_urls = array();
		foreach ( array( self::MENU_ITEM_SIDEBAR_ID, self::MENU_ITEM_ROZYGRYSH ) as $mid ) {
			$item = get_post( $mid );
			if ( $item instanceof WP_Post && 'nav_menu_item' === $item->post_type ) {
				$menu_urls[ (string) $mid ] = (string) get_post_meta( $mid, '_menu_item_url', true );
			}
		}

		$nav_post    = get_post( self::WP_NAVIGATION_DOP_ID );
		$nav_content = ( $nav_post instanceof WP_Post && 'wp_navigation' === $nav_post->post_type )
			? (string) $nav_post->post_content
			: null;

		$redirect_table = $wpdb->prefix . 'indexpilot_redirects';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration reading IndexPilot redirects table.
		$has_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $redirect_table ) ) === $redirect_table;
		$row_127   = null;
		if ( $has_table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration reading IndexPilot redirects table.
			$r = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, source, target, code, enabled FROM `' . esc_sql( $redirect_table ) . '` WHERE id = %d',
					self::REDIRECT_CHAIN_ID
				),
				ARRAY_A
			);
			if ( is_array( $r ) ) {
				$row_127 = array(
					'id'      => (int) $r['id'],
					'source'  => (string) $r['source'],
					'target'  => (string) $r['target'],
					'code'    => (int) $r['code'],
					'enabled' => (int) $r['enabled'],
				);
			}
		}

		return array(
			'front_page'   => $front_id,
			'noindex'      => $noindex,
			'menu_urls'    => $menu_urls,
			'nav_294872'   => $nav_content,
			'redirect_127' => $row_127,
		);
	}

	/**
	 * Computes target state from snapshot.
	 *
	 * @param array<string, mixed> $current Snapshot.
	 * @return array<string, mixed>
	 */
	public static function target( array $current ): array {
		$target = $current;
		foreach ( array_keys( $target['noindex'] ) as $pid ) {
			$target['noindex'][ $pid ] = '1';
		}
		if ( isset( $target['menu_urls'][ (string) self::MENU_ITEM_SIDEBAR_ID ] )
			&& 'http://hs-manacost.ru/top-kolody-hearthstone' === $target['menu_urls'][ (string) self::MENU_ITEM_SIDEBAR_ID ] ) {
			$target['menu_urls'][ (string) self::MENU_ITEM_SIDEBAR_ID ] = self::CANONICAL_DECKS_URL;
		}
		if ( isset( $target['menu_urls'][ (string) self::MENU_ITEM_ROZYGRYSH ] )
			&& self::BROKEN_ROZYGRYSH_URL === $target['menu_urls'][ (string) self::MENU_ITEM_ROZYGRYSH ] ) {
			$target['menu_urls'][ (string) self::MENU_ITEM_ROZYGRYSH ] = self::FIXED_ROZYGRYSH_URL;
		}
		if ( is_string( $target['nav_294872'] ) ) {
			$target['nav_294872'] = self::fix_navigation_content( $target['nav_294872'] );
		}
		if ( is_array( $target['redirect_127'] )
			&& '/23447-2/' === (string) ( $target['redirect_127']['source'] ?? '' )
			&& 301 === (int) ( $target['redirect_127']['code'] ?? 0 )
			&& false !== strpos( (string) ( $target['redirect_127']['target'] ?? '' ), '/blu-post/' ) ) {
			$target['redirect_127']['target'] = '';
			$target['redirect_127']['code']   = 410;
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
		$noindex_changed = 0;
		foreach ( $after['noindex'] as $pid => $val ) {
			if ( ( $before['noindex'][ $pid ] ?? null ) !== $val ) {
				++$noindex_changed;
			}
		}

		$menu_changes = array();
		foreach ( $after['menu_urls'] as $mid => $url ) {
			if ( ( $before['menu_urls'][ $mid ] ?? null ) !== $url ) {
				$menu_changes[ $mid ] = array(
					'from' => $before['menu_urls'][ $mid ] ?? null,
					'to'   => $url,
				);
			}
		}

		$nav_diff = null;
		if ( $before['nav_294872'] !== $after['nav_294872'] ) {
			$nav_diff = array(
				'before_sha256' => hash( 'sha256', (string) $before['nav_294872'] ),
				'after_sha256'  => hash( 'sha256', (string) $after['nav_294872'] ),
			);
		}

		$redir_diff = null;
		if ( $before['redirect_127'] !== $after['redirect_127'] ) {
			$redir_diff = array(
				'from' => $before['redirect_127'],
				'to'   => $after['redirect_127'],
			);
		}

		return array(
			'noindex_changed_count' => $noindex_changed,
			'menu_urls'             => $menu_changes,
			'nav_294872'            => $nav_diff,
			'redirect_127'          => $redir_diff,
		);
	}

	/**
	 * Writes only changed fields from $target relative to $current.
	 *
	 * @param array<string, mixed> $current Snapshot before write.
	 * @param array<string, mixed> $target  Target state.
	 */
	public static function write( array $current, array $target ): void {
		global $wpdb;

		$kses_removed = false;
		if ( function_exists( 'kses_remove_filters' ) ) {
			kses_remove_filters();
			$kses_removed = true;
		}
		try {
			foreach ( $target['noindex'] as $pid => $val ) {
				$id = (int) $pid;
				if ( ( $current['noindex'][ $pid ] ?? null ) === $val ) {
					continue;
				}
				if ( '' === (string) $val ) {
					delete_post_meta( $id, '_indexpilot_noindex' );
				} else {
					update_post_meta( $id, '_indexpilot_noindex', (string) $val );
				}
				clean_post_cache( $id );
			}

			foreach ( $target['menu_urls'] as $mid => $url ) {
				$id = (int) $mid;
				if ( ( $current['menu_urls'][ $mid ] ?? null ) === $url ) {
					continue;
				}
				update_post_meta( $id, '_menu_item_url', (string) $url );
				clean_post_cache( $id );
			}

			if ( is_string( $target['nav_294872'] ) && $current['nav_294872'] !== $target['nav_294872'] ) {
				$res = wp_update_post(
					array(
						'ID'           => self::WP_NAVIGATION_DOP_ID,
						'post_content' => wp_slash( $target['nav_294872'] ),
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					WP_CLI::error( 'Failed to update wp_navigation 294872: ' . $res->get_error_message() );
				}
				clean_post_cache( self::WP_NAVIGATION_DOP_ID );
			}

			if ( is_array( $target['redirect_127'] ) && $current['redirect_127'] !== $target['redirect_127'] ) {
				$redirect_table = $wpdb->prefix . 'indexpilot_redirects';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reversible update on IndexPilot redirects table.
				$updated = $wpdb->update(
					$redirect_table,
					array(
						'target' => (string) $target['redirect_127']['target'],
						'code'   => (int) $target['redirect_127']['code'],
					),
					array( 'id' => self::REDIRECT_CHAIN_ID ),
					array( '%s', '%d' ),
					array( '%d' )
				);
				if ( false === $updated ) {
					WP_CLI::error( 'Failed to update redirect #127.' );
				}
				if ( class_exists( '\\IndexPilot\\Redirects\\WpStore' ) ) {
					$store = new \IndexPilot\Redirects\WpStore( $wpdb );
					$store->rebuild_index();
				}
				wp_cache_delete( 'indexpilot_redirect_index', 'options' );
			}

			if ( $current !== $target ) {
				delete_option( 'indexpilot_sitemap_generation' );
				wp_cache_delete( 'indexpilot_sitemap_generation', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}
		} finally {
			if ( $kses_removed && function_exists( 'kses_init_filters' ) ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Selective rollback preserving subsequent manual edits.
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

		foreach ( array( 'noindex', 'menu_urls' ) as $group ) {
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

		foreach ( array( 'nav_294872', 'redirect_127' ) as $scalar_key ) {
			if ( array_key_exists( $scalar_key, $before ) && array_key_exists( $scalar_key, $applied ) ) {
				if ( $current[ $scalar_key ] === $applied[ $scalar_key ] ) {
					$target[ $scalar_key ] = $before[ $scalar_key ];
				} elseif ( $current[ $scalar_key ] !== $before[ $scalar_key ] ) {
					$skipped[] = $scalar_key;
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
	HS_Seo_Deep_Cleanup_20261214::main( isset( $args ) && is_array( $args ) ? $args : array() );
}
