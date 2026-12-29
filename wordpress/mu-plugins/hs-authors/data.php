<?php
/**
 * Authors with their article counts and latest articles.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only queries behind one transient, dropped together with the cached page when an article,
 * an author tag or a staff profile changes.
 *
 * @phpstan-type AuthorPost array{id: int, title: string, url: string, image: string, time: int}
 * @phpstan-type Guest array{name: string, url: string, total: int, photo: string, title: string, bio: string, art: string, links: array<string, string>, post: AuthorPost}
 * @phpstan-type Staff array{name: string, url: string, total: int, photo: string, post: AuthorPost}
 * @phpstan-type AuthorsView array{guests: list<Guest>, staff: list<Staff>}
 */
final class HS_Authors_Data {

	public const TRANSIENT = 'hs_authors_v1';
	private const TTL      = 12 * HOUR_IN_SECONDS;

	/**
	 * A purge waits for the end of the admin request: one is enough for a form with many fields.
	 *
	 * @var bool
	 */
	private static bool $purge_waits = false;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'on_post' ), 10, 3 );
		// Deleting past the trash changes no status.
		add_action( 'deleted_post', array( self::class, 'on_deleted' ), 10, 2 );
		add_action( 'set_object_terms', array( self::class, 'on_tags' ), 10, 6 );
		foreach ( array( 'edited_post_tag', 'delete_post_tag', 'profile_update', 'deleted_user' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ), 10, 0 );
		}
		foreach ( array( 'added', 'updated', 'deleted' ) as $event ) {
			add_action( $event . '_term_meta', array( self::class, 'on_meta' ), 10, 3 );
			add_action( $event . '_user_meta', array( self::class, 'on_meta' ), 10, 3 );
		}
	}

	/**
	 * An article appeared, changed or left the site.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public static function on_post( $new_status, $old_status, $post ): void {
		if ( $post instanceof WP_Post && 'post' === $post->post_type && in_array( 'publish', array( $new_status, $old_status ), true ) ) {
			self::forget();
		}
	}

	/**
	 * An article is gone for good.
	 *
	 * @param mixed $post_id Post.
	 * @param mixed $post    Its last state.
	 */
	public static function on_deleted( $post_id, $post ): void {
		unset( $post_id );
		self::on_post( '', $post instanceof WP_Post ? $post->post_status : '', $post );
	}

	/**
	 * Tags of a published article changed: the REST editor writes them after the status.
	 *
	 * @param mixed $post_id  Post.
	 * @param mixed $terms    Terms as passed.
	 * @param mixed $new_ids  New term taxonomy ids.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $append   Whether terms were added.
	 * @param mixed $old_ids  Previous term taxonomy ids.
	 */
	public static function on_tags( $post_id, $terms, $new_ids, $taxonomy, $append = false, $old_ids = array() ): void {
		unset( $terms, $append );
		if ( 'post_tag' === $taxonomy && array_map( 'intval', (array) $new_ids ) !== array_map( 'intval', (array) $old_ids ) && 'publish' === get_post_status( (int) $post_id ) ) {
			self::forget();
		}
	}

	/**
	 * An author card or a public staff profile changed.
	 *
	 * @param mixed $meta_id   Row or rows.
	 * @param mixed $object_id Term or user.
	 * @param mixed $key       Meta key.
	 */
	public static function on_meta( $meta_id, $object_id, $key ): void {
		unset( $meta_id, $object_id );
		if ( is_string( $key ) && str_starts_with( $key, '_hs_author_' ) ) {
			self::forget();
		}
	}

	/** Drop the numbers now and the cached page once the editor has got an answer. */
	public static function forget(): void {
		delete_transient( self::TRANSIENT );
		if ( self::$purge_waits ) {
			return;
		}
		self::$purge_waits = class_exists( 'HS_Editor_Cloudflare_Deferred_Purge' ) && HS_Editor_Cloudflare_Deferred_Purge::defer_callable( array( self::class, 'purge' ) );
		if ( ! self::$purge_waits ) {
			self::purge();
		}
	}

	/** Refresh the page; a later change in a long request asks again. */
	public static function purge(): void {
		self::$purge_waits = false;
		HS_Authors_Page::purge();
	}

	/**
	 * Cached authors.
	 *
	 * @return array<string, mixed>
	 * @phpstan-return AuthorsView
	 */
	public static function get(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && is_array( $cached['guests'] ?? null ) && is_array( $cached['staff'] ?? null ) ) {
			/**
			 * Stored below.
			 *
			 * @phpstan-var AuthorsView $cached
			 */
			return $cached;
		}
		$tags = self::author_tags();
		$view = array(
			'guests' => self::guests( $tags ),
			'staff'  => self::staff( array_map( static fn( WP_Term $tag ): int => $tag->term_id, $tags ) ),
		);
		// The mirror shares the cache but gives its own addresses: it rewrites the primary ones on output.
		if ( class_exists( 'Manacost_Domain_Mirror' ) ) {
			array_walk_recursive(
				$view,
				static function ( &$value, $key ): void {
					$value = in_array( $key, array( 'url', 'photo', 'image' ), true ) ? Manacost_Domain_Mirror::primary_url( $value ) : $value;
				}
			);
		}
		set_transient( self::TRANSIENT, $view, self::TTL );
		return $view;
	}

	/**
	 * Tags switched to authors.
	 *
	 * @return list<WP_Term>
	 */
	private static function author_tags(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => true,
				'meta_key'   => HS_Authors_Profile::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a dozen rows, cached above.
			)
		);
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn( WP_Term $term ): bool => HS_Authors_Profile::get( $term->term_id )['enabled'] ) ) : array();
	}

	/**
	 * Guests, the latest article first. Co-authors of one article show different articles while they have them.
	 *
	 * @param array<int, WP_Term> $tags Author tags.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Guest>
	 */
	private static function guests( array $tags ): array {
		$found = array();
		foreach ( $tags as $tag ) {
			list( $total, $posts ) = self::articles( array( 'tag_id' => $tag->term_id ), count( $tags ) );
			if ( array() !== $posts ) {
				$found[] = array( $tag, $total, $posts );
			}
		}
		usort( $found, static fn( array $a, array $b ): int => array( get_post_timestamp( $b[2][0] ), $a[0]->name ) <=> array( get_post_timestamp( $a[2][0] ), $b[0]->name ) );
		$guests = array();
		$shown  = array();
		foreach ( $found as list( $tag, $total, $posts ) ) {
			$fresh    = array_values( array_filter( $posts, static fn( WP_Post $post ): bool => ! isset( $shown[ $post->ID ] ) ) );
			$post     = $fresh[0] ?? $posts[0];
			$card     = HS_Authors_Profile::get( $tag->term_id );
			$guests[] = array(
				'name'  => html_entity_decode( $tag->name, ENT_QUOTES, 'UTF-8' ),
				'url'   => (string) get_tag_link( $tag ),
				'total' => $total,
				'photo' => $card['avatar_id'] ? (string) wp_get_attachment_image_url( $card['avatar_id'], 'thumbnail' ) : '',
				'title' => $card['title'],
				'bio'   => $card['bio'],
				'art'   => HS_Authors_Profile::art( $card['art'], $tag->term_id ),
				'links' => $card['links'],
				'post'  => self::article( $post ),
			);

			$shown[ $post->ID ] = true;
		}
		return $guests;
	}

	/**
	 * Accounts with their own articles: a guest's article published by an editor is not one of them.
	 *
	 * @param array<int, int> $guest_tags Author tag ids.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Staff>
	 */
	private static function staff( array $guest_tags ): array {
		$staff = array();
		foreach ( get_users( array( 'has_published_posts' => array( 'post' ) ) ) as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			list( $total, $posts ) = self::articles(
				array(
					'author'      => $user->ID,
					'tag__not_in' => $guest_tags,
				),
				1
			);
			if ( array() === $posts ) {
				continue;
			}
			$profile = HS_Author_Profile_Store::get( $user->ID );
			$staff[] = array(
				'name'  => $profile['display_name'],
				'url'   => get_author_posts_url( $user->ID ),
				'total' => $total,
				// Only an uploaded photo: a Gravatar address would send readers to another service.
				'photo' => $profile['avatar_id'] ? (string) wp_get_attachment_image_url( $profile['avatar_id'], 'thumbnail' ) : '',
				'post'  => self::article( $posts[0] ),
			);
		}
		usort( $staff, static fn( array $a, array $b ): int => array( $b['total'], $a['name'] ) <=> array( $a['total'], $b['name'] ) );
		return $staff;
	}

	/**
	 * Public articles: the common query filters leave out the ones opened by link only.
	 *
	 * @param array<string, mixed> $where Author or tag.
	 * @param int                  $limit Latest articles to read.
	 * @return array{0: int, 1: list<WP_Post>}
	 */
	private static function articles( array $where, int $limit ): array {
		$query = new WP_Query(
			$where + array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'has_password'           => false,
				'ignore_sticky_posts'    => true,
				'posts_per_page'         => max( 1, $limit ),
				'update_post_term_cache' => false,
			)
		);
		return array( (int) $query->found_posts, array_values( array_filter( $query->posts, static fn( $post ): bool => $post instanceof WP_Post ) ) );
	}

	/**
	 * Fields of the latest article.
	 *
	 * @param WP_Post $post Article.
	 * @return array{id: int, title: string, url: string, image: string, time: int}
	 */
	private static function article( WP_Post $post ): array {
		return array(
			'id'    => $post->ID,
			'title' => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
			'url'   => (string) get_permalink( $post ),
			'image' => self::picture( (int) get_post_thumbnail_id( $post ) ),
			'time'  => (int) get_post_timestamp( $post ),
		);
	}

	/**
	 * Small crop of the cover, or nothing: a missing size answers with the original, which can weigh megabytes.
	 *
	 * @param int $image Attachment.
	 */
	private static function picture( int $image ): string {
		foreach ( $image ? array( 'medium', 'td_533x261' ) : array() as $size ) {
			$source = wp_get_attachment_image_src( $image, $size );
			if ( is_array( $source ) && ( ! empty( $source[3] ) || $source[1] <= 600 ) ) {
				return (string) $source[0];
			}
		}
		return '';
	}
}
