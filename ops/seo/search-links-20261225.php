<?php
/**
 * Bounded, reversible WP-CLI runner for the search fixes approved on 2026-12-25.
 *
 *   sudo -u koloda wp --path=<site> --user=<administrator> eval-file ops/seo/search-links-20261225.php mode=dry_run
 *
 * Repeat with mode=apply backup=/private/unique.json, undo with mode=rollback and the same file.
 *
 *  1. The front page title names the game in Russian too: Yandex shows a news archive for «хартстоун».
 *  2. Nine articles link to the class deck pages directly instead of the addresses retired on 2026-12-03.
 *  3. Three earlier Aberration articles point to the season 15 guide.
 *
 * Modification dates stay as they are: a changed link does not make a 2017 article new.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

final class HS_Search_Links_20261225 {
	private const FRONT_PAGE = 168224;
	private const TITLE_KEY  = '_indexpilot_title';
	private const TITLE      = array( 'Манакост - гайды, колоды и мета Hearthstone', 'Манакост — гайды, колоды и мета Hearthstone (Хартстоун)' );

	private const CLASS_PAGES = array(
		'top-kolody-chernoknizhnika' => 'chernoknizhnik',
		'top-kolody-maga'            => 'mag',
		'top-kolody-oxotnika'        => 'oxotnik',
		'top-kolody-razbojnika'      => 'razbojnik',
		'top-kolody-shamana'         => 'shaman',
		'top-kolody-voina'           => 'voin',
	);

	/** Article ID => number of retired class addresses in it. */
	private const RETIRED = array(
		33825 => 1,
		50887 => 1,
		52971 => 3,
		53391 => 1,
		54541 => 1,
		55061 => 1,
		55915 => 1,
		60302 => 1,
		60559 => 1,
	);

	/** Article ID => the sentence that the link follows. */
	private const GUIDE_AFTER = array(
		316861 => '<strong>22 сентября</strong>.',
		317788 => 'какие карты задают направление и почему одинаковая расстановка не подходит двум разным божествам.',
		322567 => '<strong>[hs_bg id="135981"]Безликий некромант[/hs_bg]</strong> перед боем будет сбрасывать карту и давать Перерождение Заразителю из Подгнилья.',
	);
	private const GUIDE = '<strong>По аберрациям в 15-м сезоне есть отдельный гайд:</strong> <a href="https://hs-manacost.ru/aberraczii-gajd-15-sezon/">Аберрации от А до Я</a>.';

	/** New article text, or null when the article already has it. */
	public static function content( int $id, string $html ): ?string {
		if ( isset( self::GUIDE_AFTER[ $id ] ) ) {
			if ( str_contains( $html, '/aberraczii-gajd-15-sezon/' ) ) {
				return null;
			}
			$anchor = self::GUIDE_AFTER[ $id ];
			$break  = str_contains( $html, "\r\n" ) ? "\r\n\r\n" : "\n\n";
			if ( 1 !== substr_count( $html, $anchor ) ) {
				throw new RuntimeException( "The insertion point of $id has changed." );
			}
			return str_replace( $anchor, $anchor . $break . self::GUIDE, $html );
		}

		$html = preg_replace_callback(
			'~(\shref=")https?://hs-manacost\.ru/top-kolody/(' . implode( '|', array_keys( self::CLASS_PAGES ) ) . ')/(?=")~',
			static fn( array $link ): string => $link[1] . 'https://hs-manacost.ru/hearthstone-top-decks/' . self::CLASS_PAGES[ $link[2] ] . '/',
			$html,
			-1,
			$count
		);
		if ( null !== $html && 0 === $count ) {
			return null;
		}
		if ( null === $html || self::RETIRED[ $id ] !== $count ) {
			throw new RuntimeException( "Unexpected links in $id." );
		}
		return $html;
	}

	private static function read( int $id, string $field ): string {
		// Not clean_post_cache(): WP Rocket purges pages on it, and a preview must change nothing.
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$post = get_post( $id );
		$type = self::FRONT_PAGE === $id ? 'page' : 'post';
		if ( ! $post || $type !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			throw new RuntimeException( "Unexpected publication state for $id." );
		}
		return 'post_content' === $field ? $post->post_content : (string) get_post_meta( $id, $field, true );
	}

	/** @return list<array{id: int, field: string, before: string, after: string}> */
	private static function plan(): array {
		if ( self::FRONT_PAGE !== (int) get_option( 'page_on_front' ) ) {
			throw new RuntimeException( 'Unexpected front page.' );
		}
		$rows  = array();
		$title = self::read( self::FRONT_PAGE, self::TITLE_KEY );
		if ( self::TITLE[0] === $title ) {
			$rows[] = array( 'id' => self::FRONT_PAGE, 'field' => self::TITLE_KEY, 'before' => $title, 'after' => self::TITLE[1] );
		} elseif ( self::TITLE[1] !== $title ) {
			throw new RuntimeException( 'The front page title was edited.' );
		}
		foreach ( array_keys( self::RETIRED + self::GUIDE_AFTER ) as $id ) {
			$before = self::read( $id, 'post_content' );
			$after  = self::content( $id, $before );
			if ( null !== $after ) {
				$rows[] = array( 'id' => $id, 'field' => 'post_content', 'before' => $before, 'after' => $after );
			}
		}
		return $rows;
	}

	private static function save_backup( string $path, array $rows ): void {
		$dir = realpath( dirname( $path ) );
		if ( ! $dir || ! str_starts_with( $path, '/' ) || str_starts_with( $dir . '/', realpath( ABSPATH ) . '/' ) || ( fileperms( $dir ) & 0077 ) ) {
			throw new RuntimeException( 'Use an absolute backup path in a private directory outside WordPress.' );
		}
		$data = json_encode( array( 'site' => home_url( '/' ), 'rows' => $rows ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
		$file = @fopen( $path, 'xb' );
		if ( ! $file ) {
			throw new RuntimeException( 'Cannot create a new backup file.' );
		}
		$saved = chmod( $path, 0600 ) && fwrite( $file, $data ) === strlen( $data ) && fsync( $file );
		fclose( $file );
		if ( ! $saved || self::load_backup( $path ) !== $rows ) {
			throw new RuntimeException( 'Backup verification failed.' );
		}
	}

	private static function load_backup( string $path ): array {
		$json = is_file( $path ) ? file_get_contents( $path ) : false;
		if ( false === $json ) {
			throw new RuntimeException( 'Cannot read the backup file.' );
		}
		$backup = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
		if ( home_url( '/' ) !== ( $backup['site'] ?? null ) || ! is_array( $backup['rows'] ?? null ) ) {
			throw new RuntimeException( 'This backup belongs to another site.' );
		}
		foreach ( $backup['rows'] as $row ) {
			$expected = self::FRONT_PAGE === $row['id'] ? self::TITLE[1] : self::content( (int) $row['id'], (string) $row['before'] );
			if ( $row['after'] !== $expected ) {
				throw new RuntimeException( 'The backup was changed.' );
			}
		}
		return $backup['rows'];
	}

	private static function write( int $id, string $field, string $from, string $to ): void {
		if ( self::read( $id, $field ) !== $from ) {
			throw new RuntimeException( "Concurrent change at $id." );
		}
		if ( 'post_content' !== $field ) {
			update_post_meta( $id, $field, wp_slash( $to ), $from );
		} else {
			$post = get_post( $id );
			if ( ! current_user_can( 'unfiltered_html' ) || ! wp_revisions_enabled( $post ) ) {
				throw new RuntimeException( "Unfiltered HTML and revisions are required for $id." );
			}
			wp_save_post_revision( $id );
			// Runs last: keeps the dates, refuses text rewritten by a save filter or saved by an editor meanwhile.
			$guard = static function ( array $data ) use ( $post, $from, $to ): array {
				global $wpdb;
				if ( $post->post_type !== $data['post_type'] ) {
					return $data;
				}
				if ( wp_unslash( $data['post_content'] ) !== $to ) {
					throw new RuntimeException( "A filter rewrites {$post->ID}." );
				}
				if ( $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM $wpdb->posts WHERE ID = %d", $post->ID ) ) !== $from ) {
					throw new RuntimeException( "Concurrent change at {$post->ID}." );
				}
				$data['post_modified']     = $post->post_modified;
				$data['post_modified_gmt'] = $post->post_modified_gmt;
				return $data;
			};
			add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
			try {
				$result = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $to ) ), true );
			} finally {
				remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
			}
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( "Cannot save $id." );
			}
		}
		if ( self::read( $id, $field ) !== $to ) {
			throw new RuntimeException( "Write verification failed for $id." );
		}
	}

	public static function run( array $args ): array {
		$options = array();
		foreach ( $args as $arg ) {
			if ( ! preg_match( '/^(mode|backup)=(.+)$/D', (string) $arg, $match ) ) {
				throw new RuntimeException( 'Expected mode= and backup=.' );
			}
			$options[ $match[1] ] = $match[2];
		}
		$mode   = $options['mode'] ?? 'dry_run';
		$backup = $options['backup'] ?? '';
		if ( ! in_array( $mode, array( 'dry_run', 'apply', 'rollback' ), true ) ||
			( 'dry_run' !== $mode && ( '' === $backup || ! current_user_can( 'manage_options' ) ) ) ) {
			throw new RuntimeException( 'Expected dry_run, or an administrator with apply/rollback and backup.' );
		}

		$skipped = array();
		$purge   = array();
		if ( 'rollback' === $mode ) {
			$rows = array();
			foreach ( array_reverse( self::load_backup( $backup ) ) as $row ) {
				$current = self::read( $row['id'], $row['field'] );
				if ( $current === $row['after'] ) {
					$rows[] = array( 'before' => $row['after'], 'after' => $row['before'] ) + $row;
				} elseif ( $current !== $row['before'] ) {
					$skipped[] = $row['id'];
				}
			}
		} else {
			$rows = self::plan();
			if ( 'apply' === $mode && $rows ) {
				self::save_backup( $backup, $rows );
			}
		}
		if ( 'dry_run' !== $mode && $rows ) {
			foreach ( $rows as $row ) {
				self::write( $row['id'], $row['field'], $row['before'], $row['after'] );
			}
			// The purge queued by the first save can finish before the last write.
			if ( class_exists( 'Manacost_Cache_Purge' ) ) {
				$purge = array_column( Manacost_Cache_Purge::run_async_purge( 'content_post' ), 'status', 'name' );
			}
		}
		return array( 'mode' => $mode, 'count' => count( $rows ), 'ids' => array_column( $rows, 'id' ), 'skipped' => $skipped, 'purge' => $purge );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	try {
		WP_CLI::line( (string) wp_json_encode( HS_Search_Links_20261225::run( $args ) ) );
	} catch ( Throwable $error ) {
		WP_CLI::error( $error->getMessage() );
	}
}
