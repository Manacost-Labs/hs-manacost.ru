<?php
/**
 * Read-only export of kolodahearthstone.com articles for the hs-manacost.ru import.
 *
 *   sudo -u koloda wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes \
 *     eval-file ops/koloda-migration/export.php out=/var/www/koloda/data/.koloda-migration/bundle.json
 *
 * The bundle holds every published post with its content, terms, featured image,
 * comments and IndexPilot meta, plus the decks, attachments, poll results and
 * VIP locker options those posts depend on. It contains commenter e-mails and the
 * locker bot secret, so it is written with mode 0600 and must stay on the server.
 *
 * Nothing on the source site is modified.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects the export bundle.
 */
final class Koloda_Migration_Export {
	private const UPLOADS_RE = '~https?://(?:www\.)?kolodahearthstone\.(?:com|ru)/wp-content/uploads/[^\s"\'<>\]\)]+~i';

	/** @var array<int, array<string, mixed>> */
	private array $attachments = array();

	/** @var array<int, array<string, mixed>> */
	private array $decks = array();

	/** @var array<string, array<string, mixed>> */
	private array $url_map = array();

	/** @var array<string, int> */
	private array $unresolved = array();

	/**
	 * @return array<string, mixed>
	 */
	public function run(): array {
		global $wpdb;

		$posts = array();
		$ids   = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' ORDER BY post_date ASC" );
		foreach ( $ids as $id ) {
			$posts[] = $this->post( (int) $id );
		}

		$polls = array();
		foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'khs\_poll\_%'" ) as $name ) {
			$polls[ $name ] = get_option( $name );
		}

		// Only settings the importer carries over; tokens, IP logs and stats stay on Koloda.
		$svl = array();
		foreach ( array( 'svl_boosty_url', 'svl_bot_secret', 'svl_bot_token_ttl', 'svl_cookie_days', 'svl_default_banner', 'svl_default_code', 'svl_default_message', 'svl_garland_enabled', 'svl_geo_external', 'svl_telegram_url', 'svl_theme' ) as $name ) {
			$value = get_option( $name, null );
			if ( null !== $value ) {
				$svl[ $name ] = $value;
			}
		}

		return array(
			'source'      => home_url( '/' ),
			'uploads_dir' => wp_upload_dir()['basedir'],
			'exported_at' => gmdate( 'c' ),
			'posts'       => $posts,
			'decks'       => $this->decks,
			'attachments' => $this->attachments,
			'url_map'     => $this->url_map,
			'unresolved'  => $this->unresolved,
			'polls'       => $polls,
			'svl_options' => $svl,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function post( int $id ): array {
		$post    = get_post( $id );
		$content = (string) $post->post_content;
		$author  = get_userdata( (int) $post->post_author );

		$meta = array();
		foreach ( get_post_meta( $id ) as $key => $values ) {
			if ( str_starts_with( $key, '_indexpilot_' ) || str_starts_with( $key, '_svl_' ) ) {
				$meta[ $key ] = maybe_unserialize( $values[0] );
			}
		}

		$thumb = (int) get_post_thumbnail_id( $id );
		if ( $thumb ) {
			$this->attachment( $thumb );
		}

		preg_match_all( '/\[hs_deck\s+id=["\']?(\d+)/i', $content, $m );
		foreach ( array_unique( $m[1] ) as $deck_id ) {
			$this->deck( (int) $deck_id );
		}
		preg_match_all( '/\[hs_deck_link\s[^\]]*image_id=["\']?(\d+)/i', $content, $m );
		foreach ( array_unique( $m[1] ) as $att ) {
			$this->attachment( (int) $att );
		}
		preg_match_all( '/wp-image-(\d+)|attachment_(\d+)/', $content, $m );
		foreach ( array_filter( array_merge( $m[1], $m[2] ) ) as $att ) {
			$this->attachment( (int) $att );
		}
		preg_match_all( '/\[gallery[^\]]*ids=["\']([\d,\s]+)/i', $content, $m );
		foreach ( $m[1] as $list ) {
			foreach ( array_filter( array_map( 'intval', explode( ',', $list ) ) ) as $att ) {
				$this->attachment( $att );
			}
		}
		preg_match_all( self::UPLOADS_RE, $content, $m );
		foreach ( array_unique( $m[0] ) as $url ) {
			$this->map_url( $url );
		}

		$comments = array();
		foreach ( get_comments( array( 'post_id' => $id, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC' ) ) as $c ) {
			$comments[] = array(
				'id'       => (int) $c->comment_ID,
				'parent'   => (int) $c->comment_parent,
				'author'   => $c->comment_author,
				'email'    => $c->comment_author_email,
				'url'      => $c->comment_author_url,
				'date'     => $c->comment_date,
				'date_gmt' => $c->comment_date_gmt,
				'content'  => $c->comment_content,
				'type'     => $c->comment_type,
				'agent'    => $c->comment_agent,
			);
		}

		return array(
			'id'           => $id,
			'slug'         => $post->post_name,
			'permalink'    => get_permalink( $id ),
			'title'        => $post->post_title,
			'content'      => $content,
			'excerpt'      => $post->post_excerpt,
			'date'         => $post->post_date,
			'date_gmt'     => $post->post_date_gmt,
			'modified'     => $post->post_modified,
			'modified_gmt' => $post->post_modified_gmt,
			'author_login' => $author ? $author->user_login : '',
			'categories'   => wp_get_post_categories( $id, array( 'fields' => 'slugs' ) ),
			'tags'         => array_map(
				static fn( $t ) => array( 'slug' => $t->slug, 'name' => $t->name ),
				wp_get_post_tags( $id )
			),
			'thumbnail_id' => $thumb,
			'meta'         => $meta,
			'comments'     => $comments,
			'locked'       => has_shortcode( $content, 'vip_locker' ),
		);
	}

	private function deck( int $id ): void {
		if ( isset( $this->decks[ $id ] ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post || 'hs_deck' !== $post->post_type ) {
			$this->decks[ $id ] = array( 'missing' => true );
			return;
		}
		$thumb = (int) get_post_thumbnail_id( $id );
		if ( $thumb ) {
			$this->attachment( $thumb );
		}
		$this->decks[ $id ] = array(
			'title'        => $post->post_title,
			'status'       => $post->post_status,
			'code'         => trim( (string) get_post_meta( $id, '_hs_deck_code', true ) ),
			'thumbnail_id' => $thumb,
		);
	}

	private function attachment( int $id ): void {
		if ( $id <= 0 || isset( $this->attachments[ $id ] ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return;
		}
		$file = (string) get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$this->attachments[ $id ] = array(
			'file'        => $file,
			'exists'      => '' !== $file && is_readable( $file ),
			'url'         => wp_get_attachment_url( $id ),
			'mime'        => $post->post_mime_type,
			'title'       => $post->post_title,
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
			'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'date'        => $post->post_date,
			'width'       => is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0,
			'height'      => is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0,
			'sizes'       => is_array( $meta ) && isset( $meta['sizes'] ) ? array_map(
				static fn( $s ) => array( 'file' => $s['file'], 'width' => (int) $s['width'], 'height' => (int) $s['height'] ),
				$meta['sizes']
			) : array(),
		);
	}

	/**
	 * Resolves an uploads URL (full file, -WxH size or -scaled) to its attachment.
	 */
	private function map_url( string $url ): void {
		if ( isset( $this->url_map[ $url ] ) ) {
			return;
		}
		$clean = (string) preg_replace( '/[?#].*$/', '', $url );
		$path  = (string) wp_parse_url( $clean, PHP_URL_PATH );
		$base  = home_url( $path );
		$id    = attachment_url_to_postid( $base );
		$size  = 'full';
		if ( ! $id && preg_match( '/^(.*)-(\d+)x(\d+)(\.[a-z0-9]+)$/i', $path, $m ) ) {
			$id   = attachment_url_to_postid( home_url( $m[1] . $m[4] ) );
			$id   = $id ? $id : attachment_url_to_postid( home_url( $m[1] . '-scaled' . $m[4] ) );
			$size = $m[2] . 'x' . $m[3];
		}
		if ( ! $id ) {
			$this->unresolved[ $url ] = 1;
			return;
		}
		$this->attachment( $id );
		$this->url_map[ $url ] = array(
			'attachment' => $id,
			'size'       => $size,
		);
	}
}

$koloda_out = '';
foreach ( $args as $koloda_arg ) {
	if ( str_starts_with( $koloda_arg, 'out=' ) ) {
		$koloda_out = substr( $koloda_arg, 4 );
	}
}
if ( '' === $koloda_out ) {
	WP_CLI::error( 'Usage: eval-file export.php out=/path/bundle.json' );
}

$koloda_bundle = ( new Koloda_Migration_Export() )->run();
$koloda_json   = wp_json_encode( $koloda_bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
$koloda_old    = umask( 0077 );
file_put_contents( $koloda_out, $koloda_json );
chmod( $koloda_out, 0600 );
umask( $koloda_old );

WP_CLI::success(
	sprintf(
		'%d posts, %d decks, %d attachments (%d missing files), %d mapped URLs, %d unresolved URLs, %d polls -> %s',
		count( $koloda_bundle['posts'] ),
		count( $koloda_bundle['decks'] ),
		count( $koloda_bundle['attachments'] ),
		count( array_filter( $koloda_bundle['attachments'], static fn( $a ) => ! $a['exists'] ) ),
		count( $koloda_bundle['url_map'] ),
		count( $koloda_bundle['unresolved'] ),
		count( $koloda_bundle['polls'] ),
		$koloda_out
	)
);
