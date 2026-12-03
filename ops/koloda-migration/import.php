<?php
/**
 * Imports the Koloda export bundle into hs-manacost.ru (or test.hs-manacost.ru).
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/koloda-migration/import.php \
 *     bundle=/var/www/koloda/data/.koloda-migration/bundle.json \
 *     report=/var/www/koloda/data/.koloda-migration/report-<site>.json \
 *     admin=<login> author=<login> [dry_run=1] [only=slug,slug] [limit=N] [options=1] [min_free_gb=3]
 *
 * For every published Koloda post it:
 * - imports the images it uses (once; tracked by _koloda_source_attachment);
 * - maps every [hs_deck id] to an hs-manacost deck: one already imported, then
 *   one with the same deck code, otherwise a new deck created through the deck
 *   plugin's own REST route (hidden from the deck feed, Koloda status kept);
 * - rewrites the content and either replaces the hs-manacost teaser with the
 *   same slug (old content kept in _koloda_migration_backup and a revision) or
 *   creates the post with the Koloda date, terms, featured image and IndexPilot meta;
 * - copies approved comments; IndexPilot rules that send the teaser to Koloda are
 *   switched off, other rules aimed at the Koloda copy are pointed at the new URL
 *   (previous state kept in the koloda_migration_redirects option).
 *
 * Re-running is safe: every created object carries its Koloda id.
 * dry_run=1 writes nothing and reports what would happen.
 * Posts with unmapped decks or images are skipped, never written half-mapped.
 * rollback.php reverses posts, comments and redirects from database markers.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-koloda-migration-transform.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

/**
 * Runs one import pass.
 */
final class Koloda_Migration_Import {
	public const SOURCE_POST       = '_koloda_source_id';
	public const SOURCE_ATTACHMENT = '_koloda_source_attachment';
	public const SOURCE_FILE       = '_koloda_source_url';
	public const SOURCE_DECK       = '_koloda_source_deck';
	public const SOURCE_COMMENT    = '_koloda_source_comment';
	public const BACKUP            = '_koloda_migration_backup';
	public const CREATED           = '_koloda_migration_created';
	public const REDIRECT_LOG      = 'koloda_migration_redirects';

	/** Parchment frame used by most hs-manacost articles (owner request 2026-12-03). */
	public const NOTE_OPEN  = '[su_note note_color="#f6eddc" radius="10"]';
	public const NOTE_CLOSE = '[/su_note]';

	/** IndexPilot meta that names Koloda objects or URLs and must not be copied. */
	private const SKIP_META = array( '_indexpilot_mentions', '_indexpilot_canonical', '_indexpilot_og_image_id', '_indexpilot_primary_category' );

	/** Koloda category slug => hs-manacost category slug for newly created posts. */
	private const CATEGORY_MAP = array(
		'meta-otchet'          => 'meta-game',
		'gajdy'                => 'gajdy-hearthstone',
		'polya-srazhenij'      => 'polya-srazhenij',
		'arena'                => 'arena-hearthstone',
		'volnyj'               => 'volnyj-rezhim',
		'gajdy-po-strategiyam' => 'gajdy-po-strategijam-polej-srazhenij',
	);
	private const FALLBACK_CATEGORY = 'gajdy-hearthstone';
	private const VIP_CATEGORY      = 'vip';

	/** Locker settings worth carrying over; ids/stats of the old site are not. */
	private const SVL_OPTIONS = array( 'svl_boosty_url', 'svl_bot_secret', 'svl_bot_token_ttl', 'svl_cookie_days', 'svl_default_banner', 'svl_default_code', 'svl_default_message', 'svl_garland_enabled', 'svl_geo_external', 'svl_telegram_url', 'svl_theme' );

	/** @var array<string, mixed> */
	private array $bundle;

	/** @var array<int, int> */
	private array $attachment_map = array();

	/** @var array<int, int> */
	private array $deck_map = array();

	/** @var array<string, mixed> */
	private array $report = array(
		'posts'       => array(),
		'decks'       => array( 'matched' => 0, 'created' => 0, 'reused' => 0 ),
		'attachments' => array( 'imported' => 0, 'reused' => 0, 'failed' => array() ),
		'redirects'   => array(),
		'comments'    => 0,
		'leftovers'   => array(),
	);

	/**
	 * @param array<string, string> $opt Parsed key=value arguments.
	 */
	public function __construct( private array $opt ) {
		$json = file_get_contents( $opt['bundle'] );
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['posts'] ) ) {
			WP_CLI::error( 'Bundle is missing or empty: ' . $opt['bundle'] );
		}
		$this->bundle = $data;
	}

	private function dry(): bool {
		return ! empty( $this->opt['dry_run'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$admin = get_user_by( 'login', $this->opt['admin'] ?? '' );
		if ( ! $admin || ! user_can( $admin, 'manage_options' ) ) {
			WP_CLI::error( 'admin=<login> must name an administrator.' );
		}
		wp_set_current_user( $admin->ID );
		kses_remove_filters();

		$posts = $this->bundle['posts'];
		if ( ! empty( $this->opt['only'] ) ) {
			$only  = array_map( 'trim', explode( ',', $this->opt['only'] ) );
			$posts = array_values( array_filter( $posts, static fn( $p ) => in_array( $p['slug'], $only, true ) ) );
		}
		if ( ! empty( $this->opt['limit'] ) ) {
			$posts = array_slice( $posts, 0, (int) $this->opt['limit'] );
		}

		// Links between migrated articles point at their new home: the matching
		// hs-manacost post keeps its own URL, a new post gets the Koloda slug.
		$links   = array();
		$targets = array();
		foreach ( $this->bundle['posts'] as $p ) {
			$targets[ $p['slug'] ] = $this->find_target( $p );
			$links[ $p['slug'] ]   = $targets[ $p['slug'] ] ? (string) get_permalink( $targets[ $p['slug'] ] ) : home_url( '/' . $p['slug'] . '/' );
		}

		$this->report['dry_run'] = $this->dry();
		$min_free = (float) ( $this->opt['min_free_gb'] ?? 3 ) * 1073741824;
		foreach ( $posts as $p ) {
			// The S3 offload worker frees local uploads ~20 minutes later; stop
			// early instead of filling the disk. A re-run continues where it stopped.
			$free = disk_free_space( wp_upload_dir()['basedir'] );
			if ( ! $this->dry() && false !== $free && $free < $min_free ) {
				WP_CLI::warning( sprintf( 'Stopped before %s: %.1f GB free on the uploads disk.', $p['slug'], $free / 1073741824 ) );
				$this->report['stopped_low_disk'] = $p['slug'];
				break;
			}
			$this->report['posts'][] = $this->import_post( $p, $links, $targets[ $p['slug'] ] );
			$this->write_report();
		}

		if ( ! empty( $this->opt['options'] ) ) {
			$this->report['options'] = $this->import_options();
		}
		$this->write_report();

		return $this->report;
	}

	/**
	 * Progress is saved after every post; rollback.php works from database markers.
	 */
	public function write_report(): void {
		$old = umask( 0077 );
		file_put_contents( $this->opt['report'], wp_json_encode( $this->report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
		umask( $old );
	}

	/**
	 * @param array<string, mixed>  $p      Exported post.
	 * @param array<string, string> $links  Slug => new permalink.
	 * @param int                   $target Existing hs-manacost post or 0.
	 * @return array<string, mixed>
	 */
	private function import_post( array $p, array $links, int $target ): array {
		$content = (string) $p['content'];
		$urls    = array();
		foreach ( $this->bundle['url_map'] as $url => $ref ) {
			if ( str_contains( $content, $url ) ) {
				$new = $this->attachment_url( (int) $ref['attachment'], (string) $ref['size'] );
				if ( '' !== $new ) {
					$urls[ $url ] = $new;
				}
			}
		}
		foreach ( array_keys( $this->bundle['unresolved'] ) as $url ) {
			if ( str_contains( $content, $url ) ) {
				$new = $this->loose_file_url( $url );
				if ( '' !== $new ) {
					$urls[ $url ] = $new;
				}
			}
		}

		preg_match_all( '/\[hs_deck\s+id=["\']?(\d+)/i', $content, $m );
		$decks = array();
		foreach ( array_unique( $m[1] ) as $kid ) {
			$decks[ (int) $kid ] = $this->deck( (int) $kid );
		}
		preg_match_all( '/\[hs_deck_link\s[^\]]*image_id=["\']?(\d+)|wp-image-(\d+)|attachment_(\d+)|\[gallery[^\]]*ids=["\']([\d,\s]+)/i', $content, $m, PREG_SET_ORDER );
		foreach ( $m as $hit ) {
			$ids = array_filter( array( $hit[1] ?? '', $hit[2] ?? '', $hit[3] ?? '' ) );
			if ( ! empty( $hit[4] ) ) {
				$ids = array_merge( $ids, explode( ',', $hit[4] ) );
			}
			foreach ( $ids as $kid ) {
				$this->attachment( (int) trim( (string) $kid ) );
			}
		}

		// An id left unmapped would point at an unrelated hs-manacost deck or image.
		$unmapped = array_keys( array_filter( $this->attachment_map, static fn( $id ) => 0 === $id ) );
		preg_match_all( '/\[hs_deck_link\s[^\]]*image_id=["\']?(\d+)|wp-image-(\d+)|attachment_(\d+)/i', $content, $ids );
		$unmapped = array_values( array_intersect( $unmapped, array_map( 'intval', array_filter( array_merge( $ids[1], $ids[2], $ids[3] ) ) ) ) );

		$transform = new Koloda_Migration_Transform( array_filter( $decks ), $this->attachment_map, $urls, $links );
		$new       = self::frame( $transform->apply( $content ) );
		$leftovers = Koloda_Migration_Transform::leftovers( $new );
		if ( $leftovers ) {
			$this->report['leftovers'][ $p['slug'] ] = $leftovers;
		}

		$row = array(
			'koloda_id'  => (int) $p['id'],
			'slug'       => $p['slug'],
			'koloda_url' => $p['permalink'],
			'action'     => $target ? 'update' : 'create',
			'post_id'    => $target,
			'decks'      => count( $decks ),
			'decks_left' => count( array_filter( $decks, static fn( $d ) => ! $d ) ),
			'leftovers'  => count( $leftovers ),
			'unmapped'   => $unmapped,
		);
		if ( $row['decks_left'] || $unmapped ) {
			$row['action'] = 'skipped';
			WP_CLI::warning( "{$p['slug']}: skipped, unmapped decks or images" );
			return $row;
		}
		if ( $this->dry() ) {
			$row['redirects'] = $this->redirects( $p, $target );
			return $row;
		}

		$post_id = $target ? $this->update_post( $target, $p, $new ) : $this->create_post( $p, $new );
		if ( ! $post_id ) {
			$row['action'] = 'failed';
			return $row;
		}
		$row['post_id']           = $post_id;
		$row['url']               = get_permalink( $post_id );
		$row['redirects']         = $this->redirects( $p, $post_id );
		$this->report['comments'] += $this->import_comments( $post_id, $p['comments'] );

		return $row;
	}

	/**
	 * @param array<string, mixed> $p Exported post.
	 */
	private function find_target( array $p ): int {
		$ids = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				'meta_key'    => self::SOURCE_POST, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => (string) $p['id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'      => 'ids',
				'numberposts' => 1,
			)
		);
		if ( $ids ) {
			return (int) $ids[0];
		}
		$teaser = get_page_by_path( (string) $p['slug'], OBJECT, 'post' );
		if ( $teaser && 'trash' !== $teaser->post_status ) {
			return (int) $teaser->ID;
		}
		// A teaser under its own slug that IndexPilot sends to this Koloda article.
		foreach ( $this->koloda_rules( $p ) as $rule ) {
			$source = url_to_postid( home_url( (string) $rule['source'] ) );
			if ( $source && 'post' === get_post_type( $source ) && 'publish' === get_post_status( $source ) ) {
				return $source;
			}
		}
		// Older teasers were published under their own slug with the same title.
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_title = %s ORDER BY ID DESC LIMIT 1",
				$p['title']
			)
		);
	}

	/**
	 * Replaces the teaser body; the previous body stays in a meta and a revision.
	 *
	 * @param array<string, mixed> $p Exported post.
	 */
	private function update_post( int $post_id, array $p, string $content ): int {
		$old = get_post( $post_id );
		// Posts this import created are trashed on rollback, never "restored".
		if ( '1' !== get_post_meta( $post_id, self::CREATED, true ) && ! metadata_exists( 'post', $post_id, self::BACKUP ) ) {
			add_post_meta(
				$post_id,
				self::BACKUP,
				wp_slash(
					wp_json_encode(
						array(
							'title'     => $old->post_title,
							'content'   => $old->post_content,
							'excerpt'   => $old->post_excerpt,
							'thumbnail' => (int) get_post_thumbnail_id( $post_id ),
							'canonical' => (string) get_post_meta( $post_id, '_indexpilot_canonical', true ),
							'saved_at'  => gmdate( 'c' ),
						),
						JSON_UNESCAPED_UNICODE
					)
				),
				true
			);
		}
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_title'   => $p['title'],
					'post_content' => $content,
					'post_excerpt' => '' !== trim( (string) $old->post_excerpt ) ? $old->post_excerpt : $p['excerpt'],
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::warning( $p['slug'] . ': ' . $result->get_error_message() );
			return 0;
		}
		update_post_meta( $post_id, self::SOURCE_POST, (string) $p['id'] );
		$this->drop_koloda_canonical( $post_id );
		$this->right_sidebar( $post_id );
		if ( ! get_post_thumbnail_id( $post_id ) && $p['thumbnail_id'] ) {
			$thumb = $this->attachment( (int) $p['thumbnail_id'] );
			if ( $thumb ) {
				set_post_thumbnail( $post_id, $thumb );
			}
		}

		return $post_id;
	}

	/**
	 * @param array<string, mixed> $p Exported post.
	 */
	private function create_post( array $p, string $content ): int {
		$author = get_user_by( 'login', $this->opt['author'] ?? '' );
		$cats   = array();
		foreach ( $p['categories'] as $slug ) {
			$term = get_term_by( 'slug', self::CATEGORY_MAP[ $slug ] ?? '', 'category' );
			if ( $term ) {
				$cats[] = (int) $term->term_id;
			}
		}
		if ( ! $cats ) {
			$cats[] = (int) get_term_by( 'slug', self::FALLBACK_CATEGORY, 'category' )->term_id;
		}
		if ( $p['locked'] ) {
			$vip = get_term_by( 'slug', self::VIP_CATEGORY, 'category' );
			if ( $vip ) {
				$cats[] = (int) $vip->term_id;
			}
		}

		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'     => 'post',
					'post_status'   => 'publish',
					'post_name'     => $p['slug'],
					'post_title'    => $p['title'],
					'post_content'  => $content,
					'post_excerpt'  => $p['excerpt'],
					'post_date'     => $p['date'],
					'post_date_gmt' => $p['date_gmt'],
					'post_author'   => $author ? $author->ID : get_current_user_id(),
					'post_category' => array_values( array_unique( $cats ) ),
					'tags_input'    => array_map( static fn( $t ) => $t['name'], $p['tags'] ),
					'meta_input'    => array(
						self::SOURCE_POST       => (string) $p['id'],
						self::CREATED           => '1',
						'_hs_tooltips_enabled' => '1',
					),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			WP_CLI::warning( $p['slug'] . ': ' . $post_id->get_error_message() );
			return 0;
		}
		foreach ( $p['meta'] as $key => $value ) {
			if ( str_starts_with( $key, '_indexpilot_' ) && ! in_array( $key, self::SKIP_META, true ) ) {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
		if ( $p['thumbnail_id'] ) {
			$thumb = $this->attachment( (int) $p['thumbnail_id'] );
			if ( $thumb ) {
				set_post_thumbnail( $post_id, $thumb );
			}
		}
		$this->right_sidebar( (int) $post_id );

		return (int) $post_id;
	}

	/**
	 * Wraps the article in the parchment note unless it is already framed by it.
	 * Some Koloda articles open with their own grey note that covers only the
	 * intro, so any other su_note at the start does not count.
	 */
	public static function frame( string $content ): string {
		$content = trim( $content );
		if ( str_starts_with( $content, self::NOTE_OPEN ) && str_ends_with( $content, self::NOTE_CLOSE ) ) {
			return $content;
		}

		return self::NOTE_OPEN . "\n" . $content . "\n" . self::NOTE_CLOSE;
	}

	/**
	 * The «Vip Раздел» category is set to no sidebar in tagDiv; hs-manacost VIP
	 * articles override that per post, so the moved articles do the same.
	 */
	private function right_sidebar( int $post_id ): void {
		$settings = get_post_meta( $post_id, 'td_post_theme_settings', true );
		$settings = is_array( $settings ) ? $settings : array();
		if ( empty( $settings['td_sidebar_position'] ) ) {
			$settings['td_sidebar_position'] = 'sidebar_right';
			update_post_meta( $post_id, 'td_post_theme_settings', $settings );
		}
	}

	/**
	 * A canonical that points at Koloda would send search engines away after the 301s.
	 */
	private function drop_koloda_canonical( int $post_id ): void {
		if ( str_contains( (string) get_post_meta( $post_id, '_indexpilot_canonical', true ), 'kolodahearthstone.' ) ) {
			delete_post_meta( $post_id, '_indexpilot_canonical' );
		}
	}

	/**
	 * Enabled IndexPilot rules that send visitors to the Koloda copy of this article.
	 *
	 * @param array<string, mixed> $p Exported post.
	 * @return array<int, array<string, mixed>>
	 */
	private function koloda_rules( array $p ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'indexpilot_redirects';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, source, regex, target FROM {$table} WHERE enabled = 1 AND target REGEXP %s ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'^https?://(www\\.)?kolodahearthstone\\.(com|ru)/' . preg_quote( (string) $p['slug'], '' ) . '/?([?#].*)?$'
			),
			ARRAY_A
		);
	}

	/**
	 * A rule whose source is the imported post is switched off (the post now has
	 * the full text); any other rule is pointed at the new permalink. The previous
	 * state of every touched rule is kept in an option for rollback.php.
	 *
	 * @param array<string, mixed> $p Exported post.
	 * @return array<int, array<string, mixed>>
	 */
	private function redirects( array $p, int $post_id ): array {
		global $wpdb;

		$done = array();
		$log  = (array) get_option( self::REDIRECT_LOG, array() );
		foreach ( $this->koloda_rules( $p ) as $rule ) {
			$source = $rule['regex'] ? 0 : url_to_postid( home_url( (string) $rule['source'] ) );
			$action = $post_id && $source === $post_id ? 'disabled' : 'retargeted';
			$done[] = array( 'id' => (int) $rule['id'], 'source' => $rule['source'], 'action' => $action );
			if ( $this->dry() ) {
				continue;
			}
			if ( ! isset( $log[ $rule['id'] ] ) ) {
				$log[ $rule['id'] ] = array( 'action' => $action, 'target' => $rule['target'] );
				update_option( self::REDIRECT_LOG, $log, false );
			}
			$fields = 'disabled' === $action ? array( 'enabled' => 0 ) : array( 'target' => (string) get_permalink( $post_id ) );
			$wpdb->update( $wpdb->prefix . 'indexpilot_redirects', $fields, array( 'id' => (int) $rule['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $done && ! $this->dry() && class_exists( '\IndexPilot\Redirects\WpStore' ) ) {
			( new \IndexPilot\Redirects\WpStore( $wpdb ) )->rebuild_index();
		}
		$this->report['redirects'] = array_merge( $this->report['redirects'], $done );

		return $done;
	}

	/**
	 * Maps a Koloda deck to an hs-manacost deck id (0 when it cannot be resolved).
	 */
	private function deck( int $kid ): int {
		if ( isset( $this->deck_map[ $kid ] ) ) {
			return $this->deck_map[ $kid ];
		}
		$deck = $this->bundle['decks'][ (string) $kid ] ?? null;
		if ( ! $deck || ! empty( $deck['missing'] ) || '' === $deck['code'] ) {
			return $this->deck_map[ $kid ] = 0;
		}

		$id = $this->find_by_meta( 'hs_deck', self::SOURCE_DECK, (string) $kid );
		if ( $id ) {
			++$this->report['decks']['reused'];
			return $this->deck_map[ $kid ] = $id;
		}
		$id = $this->deck_by_code( $deck['code'] );
		if ( $id ) {
			++$this->report['decks']['matched'];
			if ( ! $this->dry() ) {
				add_post_meta( $id, self::SOURCE_DECK, (string) $kid );
			}
			return $this->deck_map[ $kid ] = $id;
		}

		++$this->report['decks']['created'];
		if ( $this->dry() ) {
			return $this->deck_map[ $kid ] = -$kid;
		}
		$request = new WP_REST_Request( 'POST', '/manacost/v1/decks' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					// The deck route requires a title; some Koloda decks have none.
					'title'               => '' !== trim( (string) $deck['title'] ) ? $deck['title'] : 'Колода',
					'deck_code'           => $deck['code'],
					'status'              => 'publish' === $deck['status'] ? 'publish' : 'draft',
					'hide_from_feed'      => '1',
					'dedupe_by_deck_code' => true,
					'format'              => 'koloda-migration',
				)
			)
		);
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		$id       = is_array( $data ) ? (int) ( $data['post_id'] ?? 0 ) : 0;
		if ( ! $id ) {
			WP_CLI::warning( "Deck $kid was not created: " . wp_json_encode( $data ) );
			return $this->deck_map[ $kid ] = 0;
		}
		add_post_meta( $id, self::SOURCE_DECK, (string) $kid );
		add_post_meta( $id, self::CREATED, '1' );
		if ( ! get_post_thumbnail_id( $id ) && ! empty( $deck['thumbnail_id'] ) ) {
			$thumb = $this->attachment( (int) $deck['thumbnail_id'] );
			if ( $thumb ) {
				set_post_thumbnail( $id, $thumb );
			}
		}

		return $this->deck_map[ $kid ] = $id;
	}

	private function deck_by_code( string $code ): int {
		global $wpdb;

		// Same lookup as the deck plugin's dedupe_by_deck_code.
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				 WHERE p.post_type = 'hs_deck' AND p.post_status NOT IN ('trash', 'auto-draft')
				   AND pm.meta_key = '_deck_code' AND TRIM(pm.meta_value) = %s
				 ORDER BY (p.post_status = 'publish') DESC, p.ID ASC LIMIT 1",
				$code
			)
		);
	}

	private function find_by_meta( string $type, string $key, string $value ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				 WHERE p.post_type = %s AND p.post_status <> 'trash' AND pm.meta_key = %s AND pm.meta_value = %s
				 ORDER BY p.ID ASC LIMIT 1",
				$type,
				$key,
				$value
			)
		);
	}

	/**
	 * Imports (once) a Koloda attachment; returns the hs-manacost id or 0.
	 * In a dry run a negative placeholder id is returned for new files.
	 */
	private function attachment( int $kid ): int {
		if ( $kid <= 0 ) {
			return 0;
		}
		if ( isset( $this->attachment_map[ $kid ] ) ) {
			return $this->attachment_map[ $kid ];
		}
		$a = $this->bundle['attachments'][ (string) $kid ] ?? null;
		if ( ! $a ) {
			return 0;
		}
		$id = $this->find_by_meta( 'attachment', self::SOURCE_ATTACHMENT, (string) $kid );
		if ( $id ) {
			++$this->report['attachments']['reused'];
			return $this->attachment_map[ $kid ] = $id;
		}
		if ( $this->dry() ) {
			++$this->report['attachments']['imported'];
			return $this->attachment_map[ $kid ] = -$kid;
		}

		$id = $this->sideload( (string) $a['file'], (string) $a['url'], (string) $a['title'] );
		if ( ! $id ) {
			$this->report['attachments']['failed'][] = $a['url'];
			return $this->attachment_map[ $kid ] = 0;
		}
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_excerpt' => $a['caption'],
					'post_content' => $a['description'],
				)
			)
		);
		if ( '' !== $a['alt'] ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $a['alt'] ) );
		}
		add_post_meta( $id, self::SOURCE_ATTACHMENT, (string) $kid );
		add_post_meta( $id, self::CREATED, '1' );
		++$this->report['attachments']['imported'];

		return $this->attachment_map[ $kid ] = $id;
	}

	/**
	 * Copies a local Koloda file into this site's media library.
	 */
	private function sideload( string $file, string $url, string $title ): int {
		if ( '' === $file || ! is_readable( $file ) ) {
			return 0;
		}
		$tmp = wp_tempnam( basename( $file ) );
		if ( ! $tmp || ! copy( $file, $tmp ) ) {
			return 0;
		}
		$name = rawurldecode( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$svg  = 'svg' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( $svg && ! self::svg_is_inert( (string) file_get_contents( $tmp ) ) ) {
			wp_delete_file( $tmp );
			WP_CLI::warning( "Media $url: SVG with script content refused." );
			return 0;
		}
		// Koloda article diagrams are SVG; allow that type for this upload only.
		$allow_svg = static fn( array $mimes ): array => $mimes + array( 'svg' => 'image/svg+xml' );
		$fix_type  = static fn( $data, $f, $filename ) => str_ends_with( strtolower( (string) $filename ), '.svg' )
			? array( 'ext' => 'svg', 'type' => 'image/svg+xml', 'proper_filename' => false )
			: $data;
		if ( $svg ) {
			add_filter( 'upload_mimes', $allow_svg );
			add_filter( 'wp_check_filetype_and_ext', $fix_type, 99, 3 );
		}
		$id = media_handle_sideload(
			array(
				'name'     => '' !== $name ? $name : basename( $file ),
				'tmp_name' => $tmp,
			),
			0,
			$title
		);
		if ( $svg ) {
			remove_filter( 'upload_mimes', $allow_svg );
			remove_filter( 'wp_check_filetype_and_ext', $fix_type, 99 );
		}
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			WP_CLI::warning( "Media $url: " . $id->get_error_message() );
			return 0;
		}

		return (int) $id;
	}

	/**
	 * An SVG served from this origin must not be able to run script.
	 */
	public static function svg_is_inert( string $svg ): bool {
		return '' !== $svg && 1 !== preg_match( '/<\s*(script|foreignObject|iframe|embed|object)\b|\bon[a-z]+\s*=|javascript:|<!ENTITY/i', $svg );
	}

	/**
	 * New URL for a Koloda attachment at the size the article used.
	 */
	private function attachment_url( int $kid, string $size ): string {
		$id = $this->attachment( $kid );
		if ( $id <= 0 ) {
			return $id < 0 ? 'dry-run://attachment/' . $kid : '';
		}
		if ( 'full' !== $size ) {
			[ $w, $h ] = array_map( 'intval', explode( 'x', $size ) );
			$meta      = wp_get_attachment_metadata( $id );
			foreach ( ( is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array() ) as $s ) {
				if ( (int) $s['width'] === $w && (int) $s['height'] === $h ) {
					return trailingslashit( dirname( (string) wp_get_attachment_url( $id ) ) ) . $s['file'];
				}
			}
		}

		return (string) wp_get_attachment_url( $id );
	}

	/**
	 * Upload referenced by URL only (no attachment row on Koloda).
	 */
	private function loose_file_url( string $url ): string {
		$id = $this->find_by_meta( 'attachment', self::SOURCE_FILE, $url );
		if ( ! $id ) {
			if ( $this->dry() ) {
				return 'dry-run://file';
			}
			$rel  = rawurldecode( (string) preg_replace( '~^.*?/wp-content/uploads/~', '', (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			$file = trailingslashit( (string) $this->bundle['uploads_dir'] ) . $rel;
			$id   = $this->sideload( $file, $url, pathinfo( $rel, PATHINFO_FILENAME ) );
			if ( ! $id ) {
				$this->report['attachments']['failed'][] = $url;
				return '';
			}
			add_post_meta( $id, self::SOURCE_FILE, $url );
			add_post_meta( $id, self::CREATED, '1' );
			++$this->report['attachments']['imported'];
		}

		return (string) wp_get_attachment_url( $id );
	}

	/**
	 * @param array<int, array<string, mixed>> $comments Exported approved comments.
	 */
	private function import_comments( int $post_id, array $comments ): int {
		global $wpdb;

		$map   = array();
		$added = 0;
		foreach ( $comments as $c ) {
			$existing = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
					self::SOURCE_COMMENT,
					(string) $c['id']
				)
			);
			$alive = $existing ? get_comment( $existing ) : null;
			if ( $alive && (int) $alive->comment_post_ID === $post_id && '1' === (string) $alive->comment_approved ) {
				$map[ $c['id'] ] = $existing;
				continue;
			}
			$id = wp_insert_comment(
				wp_slash(
					array(
						'comment_post_ID'      => $post_id,
						'comment_parent'       => $map[ $c['parent'] ] ?? 0,
						'comment_author'       => $c['author'],
						'comment_author_email' => $c['email'],
						'comment_author_url'   => $c['url'],
						'comment_date'         => $c['date'],
						'comment_date_gmt'     => $c['date_gmt'],
						'comment_content'      => $c['content'],
						'comment_type'         => $c['type'] ? $c['type'] : 'comment',
						'comment_agent'        => $c['agent'],
						'comment_approved'     => 1,
						'comment_meta'         => array( self::SOURCE_COMMENT => (string) $c['id'] ),
					)
				)
			);
			if ( $id ) {
				$map[ $c['id'] ] = (int) $id;
				++$added;
			}
		}

		return $added;
	}

	/**
	 * Adds locker settings and poll results that this site does not have yet.
	 *
	 * @return array<int, string>
	 */
	private function import_options(): array {
		$added  = array();
		$values = $this->bundle['svl_options'] + $this->bundle['polls'];
		foreach ( $values as $name => $value ) {
			if ( ! in_array( $name, self::SVL_OPTIONS, true ) && ! str_starts_with( $name, 'khs_poll_' ) ) {
				continue;
			}
			if ( false !== get_option( $name, false ) ) {
				continue;
			}
			$added[] = $name;
			if ( ! $this->dry() ) {
				add_option( $name, $value, '', false );
			}
		}

		return $added;
	}
}

$koloda_opt = array();
foreach ( $args as $koloda_arg ) {
	[ $koloda_key, $koloda_value ] = array_pad( explode( '=', $koloda_arg, 2 ), 2, '' );
	$koloda_opt[ $koloda_key ]     = $koloda_value;
}
if ( empty( $koloda_opt['bundle'] ) || empty( $koloda_opt['report'] ) || empty( $koloda_opt['admin'] ) ) {
	WP_CLI::error( 'Usage: eval-file import.php bundle=<json> report=<json> admin=<login> author=<login> [dry_run=1] [only=a,b] [limit=N] [options=1]' );
}

$koloda_report = ( new Koloda_Migration_Import( $koloda_opt ) )->run();

$koloda_actions = array_count_values( array_column( $koloda_report['posts'], 'action' ) );
WP_CLI::success(
	sprintf(
		'%s: %d updated, %d created, %d skipped/failed; decks matched %d / created %d / reused %d; media imported %d / reused %d / failed %d; redirects %d; comments %d; posts with leftovers %d -> %s',
		$koloda_report['dry_run'] ? 'DRY RUN' : 'DONE',
		$koloda_actions['update'] ?? 0,
		$koloda_actions['create'] ?? 0,
		( $koloda_actions['skipped'] ?? 0 ) + ( $koloda_actions['failed'] ?? 0 ),
		$koloda_report['decks']['matched'],
		$koloda_report['decks']['created'],
		$koloda_report['decks']['reused'],
		$koloda_report['attachments']['imported'],
		$koloda_report['attachments']['reused'],
		count( $koloda_report['attachments']['failed'] ),
		count( $koloda_report['redirects'] ),
		$koloda_report['comments'],
		count( $koloda_report['leftovers'] ),
		$koloda_opt['report']
	)
);
