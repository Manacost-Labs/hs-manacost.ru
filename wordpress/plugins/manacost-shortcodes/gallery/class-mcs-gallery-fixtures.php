<?php
/**
 * Shortcode gallery: real site data for the examples (latest deck, images, a YouTube link…).
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Values for the {placeholders} of the gallery examples and real usages of chosen shortcodes in
 * published articles, so previews show the site's own content instead of empty blocks.
 *
 * Only reads, and only what every visitor already sees: published items without a password,
 * decks shown in the feed, files shown in the public part of an article or as its featured image.
 * Paid and restricted parts of articles are cut off before the search, so an author never sees a
 * code behind a VIP lock or a file of someone else's draft, scheduled or private post.
 */
final class MCS_Gallery_Fixtures {

	private const CACHE_GROUP = 'mcs_gallery';
	private const CACHE_KEY   = 'fixtures_v4';
	private const CACHE_TTL   = 600;

	/** Public video from the site's own YouTube channel (@ManacostRu) when no post or feed snapshot has one. */
	private const FALLBACK_YOUTUBE_URL = 'https://www.youtube.com/watch?v=YnfRZP5tvXY';

	/** Bundled silent MP3 asset used when published posts contain no audio attachments. */
	private const DEMO_AUDIO_ASSET = 'assets/demo-audio.mp3';

	/** Published items scanned for real usages. */
	private const SCAN_LIMIT = 150;

	/** Longest real usage taken as an example; longer ones fall back to the hand-written example. */
	private const REAL_MAX_LENGTH = 700;

	/** Published items whose featured images can serve as example pictures. */
	private const FEATURED_LIMIT = 20;

	/** Most files looked up among those the public parts mention. */
	private const MEDIA_LIMIT = 200;

	/** Shortcodes whose enclosed text is restricted; it never becomes an example. */
	private const RESTRICTED = array( 'members_access', 'access', 'members_logged_in', 'is_user_logged_in' );

	/** The same for [su_*] shortcodes, without the prefix the site may have changed. */
	private const RESTRICTED_SU = array( 'private', 'members', 'guests', 'conditional' );

	/**
	 * Placeholder values.
	 *
	 * @var array<string,string>
	 */
	private $values;

	/**
	 * Real usage by tag.
	 *
	 * @var array<string,string>
	 */
	private $real;

	/**
	 * Build from collected values.
	 *
	 * @param array<string,string> $values Placeholder values.
	 * @param array<string,string> $real   Real usages by tag.
	 */
	private function __construct( array $values, array $real ) {
		$this->values = $values;
		$this->real   = $real;
	}

	/**
	 * Values for the current request; site-wide data is cached for ten minutes.
	 *
	 * @param string[] $real_tags Tags that prefer a real usage from published content.
	 */
	public static function load( array $real_tags ): self {
		sort( $real_tags );
		// The .com mirror runs the same site under its own address: links are cached per host.
		$key    = self::CACHE_KEY . '_' . md5( home_url( '/' ) . '|' . implode( ',', $real_tags ) );
		$cached = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $cached ) || ! isset( $cached['values'], $cached['real'] ) ) {
			$content = self::recent_content();
			$cached  = array(
				'values' => self::collect( $content ),
				'real'   => self::real_usages( $content, $real_tags ),
			);
			wp_cache_set( $key, $cached, self::CACHE_GROUP, self::CACHE_TTL );
		}

		$values            = (array) $cached['values'];
		$values['user_id'] = (string) get_current_user_id();
		return new self( array_map( 'strval', $values ), array_map( 'strval', (array) $cached['real'] ) );
	}

	/**
	 * Value of a placeholder, or null when the site has no such data.
	 *
	 * @param string $name Placeholder name.
	 */
	public function value( string $name ): ?string {
		return isset( $this->values[ $name ] ) && '' !== $this->values[ $name ] && '0' !== $this->values[ $name ] ? $this->values[ $name ] : null;
	}

	/**
	 * Real usage of a shortcode in published content.
	 *
	 * @param string $tag Shortcode tag.
	 */
	public function real( string $tag ): ?string {
		return isset( $this->real[ $tag ] ) && '' !== $this->real[ $tag ] ? $this->real[ $tag ] : null;
	}

	/**
	 * Placeholder values taken from site data.
	 *
	 * @param array<int,string> $content Public parts of recent items by post ID.
	 * @return array<string,string>
	 */
	private static function collect( array $content ): array {
		$post_id = self::latest_ids( 'post', 1 );
		$decks   = post_type_exists( 'hs_deck' ) ? self::latest_ids( 'hs_deck', 2 ) : array();
		$media   = self::public_media( $content );
		$images  = array_slice( $media['image'], 0, 4 );
		$audio   = array_slice( $media['audio'], 0, 3 );
		$video   = array_slice( $media['video'], 0, 1 );
		$joined  = implode( "\n", $content );
		$youtube = self::youtube_url( $joined );

		$values = array(
			'post_id'        => $post_id ? (string) $post_id[0] : '',
			'post_url'       => $post_id ? (string) get_permalink( $post_id[0] ) : '',
			'deck_id'        => $decks ? (string) $decks[0] : '',
			'deck_ids'       => implode( ',', $decks ),
			'deck_code'      => $decks ? self::deck_code( $decks[0] ) : '',
			'image_id'       => $images ? (string) $images[0] : '',
			'image_ids'      => implode( ',', $images ),
			'image_url'      => $images ? (string) wp_get_attachment_image_url( $images[0], 'large' ) : '',
			'audio_ids'      => implode( ',', $audio ),
			'audio_url'      => $audio ? (string) wp_get_attachment_url( $audio[0] ) : self::demo_audio_url(),
			'video_url'      => $video ? (string) wp_get_attachment_url( $video[0] ) : $youtube,
			'youtube_url'    => $youtube,
			'menu'           => self::displayed_menu(),
			'parent_page_id' => self::parent_page_id(),
			'bg_game'        => self::pinned_bg_game(),
			'arena_feed'     => self::arena_feed_filled() ? '1' : '',
			'future_date'    => gmdate( 'Y-m-d', time() + 45 * DAY_IN_SECONDS ),
		);

		return $values;
	}

	/**
	 * Public YouTube video URL: first from public parts of recent posts (watch, youtu.be,
	 * embed, shorts, youtube-nocookie), then from the hs-bg-video feed snapshot, and finally
	 * a public @ManacostRu video fallback so YouTube previews always render.
	 *
	 * @param string $text Joined public parts of recent published items.
	 */
	public static function youtube_url( string $text ): string {
		$pattern = '~https?://(?:(?:www|m)\.)?(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^"\'\s<>]*&)?v=|embed/|shorts/)|youtu\.be/)([\w-]{11})~i';
		if ( 1 === preg_match( $pattern, $text, $match ) ) {
			return 'https://www.youtube.com/watch?v=' . $match[1];
		}
		$from_feed = self::bg_video_youtube_url();
		if ( '' !== $from_feed ) {
			return $from_feed;
		}
		return self::FALLBACK_YOUTUBE_URL;
	}

	/**
	 * First valid public YouTube video ID from the hs-bg-video channel feed snapshot option.
	 */
	private static function bg_video_youtube_url(): string {
		$option = class_exists( 'HS_BG_Video_Sync' ) && defined( 'HS_BG_Video_Sync::OPTION' )
			? (string) constant( 'HS_BG_Video_Sync::OPTION' )
			: 'hs_bg_video_feed';
		$feed   = get_option( $option, array() );
		$videos = is_array( $feed ) && isset( $feed['videos'] ) && is_array( $feed['videos'] ) ? $feed['videos'] : array();
		foreach ( $videos as $video ) {
			$id = is_array( $video ) && isset( $video['id'] ) ? (string) $video['id'] : '';
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]{11}$/D', $id ) ) {
				return 'https://www.youtube.com/watch?v=' . $id;
			}
		}
		return '';
	}

	/**
	 * URL of the bundled silent MP3 sample used when published articles have no audio files.
	 */
	private static function demo_audio_url(): string {
		return is_readable( __DIR__ . '/' . self::DEMO_AUDIO_ASSET )
			? plugins_url( self::DEMO_AUDIO_ASSET, __FILE__ )
			: '';
	}

	/**
	 * IDs of the latest published items of a post type; decks only from the public feed.
	 *
	 * @param string $post_type Post type.
	 * @param int    $count     How many.
	 * @return list<int>
	 */
	private static function latest_ids( string $post_type, int $count ): array {
		if ( 'hs_deck' === $post_type ) {
			$batch_size = max( 20, $count * 10 );
			$candidates = get_posts(
				array(
					'post_type'              => 'hs_deck',
					'post_status'            => 'publish',
					'has_password'           => false,
					'numberposts'            => $batch_size,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'suppress_filters'       => true,
				)
			);
			$candidates = array_values( array_map( 'intval', $candidates ) );
			$visible    = array();
			if ( ! empty( $candidates ) ) {
				update_meta_cache( 'post', $candidates );
				foreach ( $candidates as $deck_id ) {
					if ( '1' !== (string) get_post_meta( $deck_id, '_hide_from_feed', true )
						&& '1' !== (string) get_post_meta( $deck_id, '_hs_deck_archived', true ) ) {
						$visible[] = $deck_id;
						if ( count( $visible ) >= $count ) {
							return $visible;
						}
					}
				}
			}
			if ( count( $candidates ) < $batch_size ) {
				return $visible;
			}
		}

		$query = array(
			'post_type'        => $post_type,
			'post_status'      => 'publish',
			'has_password'     => false,
			'numberposts'      => $count,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		);
		if ( 'hs_deck' === $post_type ) {
			$query['meta_query'] = self::feed_decks(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Fallback only when all newest decks are hidden/archived; cached for ten minutes.
		}
		return array_values( array_map( 'intval', get_posts( $query ) ) );
	}

	/**
	 * Meta query of decks visitors see in the feed: not in the hidden pool, not archived
	 * (the rule of the decks plugin).
	 *
	 * @return array<int|string,mixed>
	 */
	private static function feed_decks(): array {
		$query = array( 'relation' => 'AND' );
		foreach ( array( '_hide_from_feed', '_hs_deck_archived' ) as $key ) {
			$query[] = array(
				'relation' => 'OR',
				array(
					'key'     => $key,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => $key,
					'value'   => '1',
					'compare' => '!=',
				),
			);
		}
		return $query;
	}

	/**
	 * Files every visitor already sees, newest article first, by MIME family: inserted into the
	 * public part of a recent published item (by ID or by its upload path) or set as its
	 * featured image. A file of a draft, a scheduled or private post or a paid part never
	 * qualifies, whoever uploaded it.
	 *
	 * @param array<int,string> $content Public parts of recent items by post ID.
	 * @return array{image:list<int>,audio:list<int>,video:list<int>}
	 */
	private static function public_media( array $content ): array {
		$media = array(
			'image' => array(),
			'audio' => array(),
			'video' => array(),
		);
		$ids   = array_merge( self::inserted_ids( $content ), self::featured_ids( array_slice( array_keys( $content ), 0, self::FEATURED_LIMIT ) ), self::linked_ids( $content ) );
		$ids   = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::MEDIA_LIMIT );
		if ( ! $ids ) {
			return $media;
		}
		$files = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post__in'               => $ids,
				'orderby'                => 'post__in',
				'numberposts'            => count( $ids ),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);
		foreach ( $files as $file ) {
			$family = strtok( (string) $file->post_mime_type, '/' );
			if ( is_string( $family ) && isset( $media[ $family ] ) ) {
				$media[ $family ][] = (int) $file->ID;
			}
		}
		return $media;
	}

	/**
	 * IDs of files inserted by ID: `wp-image-12` classes, `[caption id="attachment_12"]`,
	 * `ids="12,13"` of galleries and playlists. Other IDs are dropped by the attachment query.
	 *
	 * @param array<int,string> $content Public parts.
	 * @return list<int>
	 */
	private static function inserted_ids( array $content ): array {
		$ids = array();
		foreach ( $content as $text ) {
			if ( preg_match_all( '/\b(?:wp-(?:image|audio|video)-|attachment_)(\d+)\b/', $text, $single ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $single[1] ) );
			}
			if ( preg_match_all( '/\bids\s*=\s*["\']?([\d,\s]+)/', $text, $lists ) ) {
				foreach ( $lists[1] as $list ) {
					$ids = array_merge( $ids, array_map( 'intval', array_map( 'trim', explode( ',', $list ) ) ) );
				}
			}
		}
		return $ids;
	}

	/**
	 * Featured images of published items.
	 *
	 * @param int[] $post_ids Published items.
	 * @return list<int>
	 */
	private static function featured_ids( array $post_ids ): array {
		if ( ! $post_ids ) {
			return array();
		}
		update_meta_cache( 'post', $post_ids );
		return array_values( array_map( 'intval', array_map( 'get_post_thumbnail_id', $post_ids ) ) );
	}

	/**
	 * Files uploaded to a published item whose upload path appears in its public part: audio and
	 * video are inserted by link, not by ID.
	 *
	 * @param array<int,string> $content Public parts by post ID.
	 * @return list<int>
	 */
	private static function linked_ids( array $content ): array {
		if ( ! $content ) {
			return array();
		}
		$files = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_parent__in'  => array_keys( $content ),
				'numberposts'      => self::MEDIA_LIMIT,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		$ids   = array();
		foreach ( $files as $file ) {
			$path = (string) get_post_meta( $file->ID, '_wp_attached_file', true );
			if ( '' !== $path && false !== strpos( $content[ $file->post_parent ] ?? '', $path ) ) {
				$ids[] = (int) $file->ID;
			}
		}
		return $ids;
	}

	/**
	 * Name of a menu the theme shows to visitors (assigned to a registered menu location).
	 */
	private static function displayed_menu(): string {
		$locations = array_intersect_key( get_nav_menu_locations(), get_registered_nav_menus() );
		foreach ( $locations as $menu_id ) {
			$menu = $menu_id ? wp_get_nav_menu_object( (int) $menu_id ) : false;
			if ( $menu instanceof WP_Term ) {
				return (string) $menu->name;
			}
		}
		return '';
	}

	/**
	 * Deck code saved with a deck post.
	 *
	 * @param int $deck_id Deck post ID.
	 */
	private static function deck_code( int $deck_id ): string {
		foreach ( array( '_deck_code', 'deck_code' ) as $key ) {
			$code = get_post_meta( $deck_id, $key, true );
			if ( is_string( $code ) && 1 === preg_match( '/^[A-Za-z0-9+\/=]{8,}$/', $code ) ) {
				return $code;
			}
		}
		return '';
	}

	/** A published page that has subpages. */
	private static function parent_page_id(): string {
		$children = get_posts(
			array(
				'post_type'           => 'page',
				'post_status'         => 'publish',
				'post_parent__not_in' => array( 0 ),
				'numberposts'         => 1,
				'fields'              => 'id=>parent',
				'no_found_rows'       => true,
				'suppress_filters'    => true,
			)
		);
		$parent   = $children ? reset( $children ) : 0;
		return $parent ? (string) $parent : '';
	}

	/**
	 * A Battlegrounds game that is already pinned: embedding it pins nothing new.
	 */
	private static function pinned_bg_game(): string {
		if ( ! class_exists( 'HS_BG_Games_Embed' ) || ! defined( 'HS_BG_Games_Embed::OPTION' ) ) {
			return '';
		}
		$pinned = get_option( (string) constant( 'HS_BG_Games_Embed::OPTION' ), array() );
		foreach ( is_array( $pinned ) ? array_keys( $pinned ) : array() as $slug ) {
			if ( 1 === preg_match( '/^[0-9a-f]{8}$/D', (string) $slug ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * Whether the Arena feed already holds decks. On an empty feed its shortcode first downloads
	 * decks from the API and writes them to the database, which a preview must never do.
	 */
	private static function arena_feed_filled(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'manacost_arena_images';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read-only check of the Arena feed table, cached with the other values.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; no input.
		return null !== $wpdb->get_var( "SELECT 1 FROM `{$table}` LIMIT 1" );
	}

	/**
	 * Public parts of recent published articles, pages and feed decks, by post ID.
	 *
	 * Everything from the first VIP lock on is dropped, as are restricted wrappers,
	 * password-protected items and decks hidden from the feed.
	 *
	 * @return array<int,string>
	 */
	private static function recent_content(): array {
		$types = array_values( array_filter( array( 'post', 'page', 'hs_deck' ), 'post_type_exists' ) );
		$posts = get_posts(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'numberposts'            => self::SCAN_LIMIT,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);

		$hidden  = self::hidden_decks( $posts );
		$content = array();
		foreach ( $posts as $post ) {
			if ( ! isset( $hidden[ $post->ID ] ) ) {
				$content[ (int) $post->ID ] = self::public_part( (string) $post->post_content );
			}
		}
		return $content;
	}

	/**
	 * Decks among the items that the feed does not show.
	 *
	 * @param WP_Post[] $posts Published items.
	 * @return array<int,true> Deck IDs as keys.
	 */
	private static function hidden_decks( array $posts ): array {
		$decks = array();
		foreach ( $posts as $post ) {
			if ( 'hs_deck' === $post->post_type ) {
				$decks[] = (int) $post->ID;
			}
		}
		if ( ! $decks ) {
			return array();
		}
		$shown = get_posts(
			array(
				'post_type'        => 'hs_deck',
				'post_status'      => 'publish',
				'post__in'         => $decks,
				'numberposts'      => count( $decks ),
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_query'       => self::feed_decks(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Limited to the scanned deck IDs.
			)
		);
		return array_fill_keys( array_diff( $decks, array_map( 'intval', $shown ) ), true );
	}

	/** Where paid text starts: the VIP shortcode and the VIP Gutenberg block (svl-bot.php uses the same). */
	private const LOCK_MARKERS = array( '[vip_locker', '[panelVIP', 'wp:svl/locker' );

	/**
	 * Text of an article that every visitor sees.
	 *
	 * @param string $text Raw post content.
	 */
	public static function public_part( string $text ): string {
		// Everything from the first VIP lock on is paid: the [vip_locker] shortcode or the VIP plugin's own
		// block, which keeps the locked text in its attributes (<!-- wp:svl/locker {"content":"…"} /-->).
		$cut = strlen( $text );
		foreach ( self::LOCK_MARKERS as $marker ) {
			$at = stripos( $text, $marker );
			if ( false !== $at && $at < $cut ) {
				$cut = $at;
			}
		}
		$text       = substr( $text, 0, $cut );
		$restricted = self::RESTRICTED;
		$prefix     = function_exists( 'su_get_shortcode_prefix' ) ? su_get_shortcode_prefix() : 'su_';
		foreach ( self::RESTRICTED_SU as $id ) {
			$restricted[] = $prefix . $id;
		}
		// Everything from the first restricted wrapper on (access, members, private, conditional…) is not
		// public either, closed or not: pairing it here like WordPress would mean following its rules for
		// nesting, case and HTML comments. Cutting may drop some public text after a closed wrapper;
		// nothing restricted can come back.
		$openers = implode( '|', array_map( static fn( string $tag ): string => preg_quote( $tag, '/' ), $restricted ) );
		if ( preg_match( '/\[(?:' . $openers . ')(?![\w-])/i', $text, $match, PREG_OFFSET_CAPTURE ) ) {
			$text = substr( $text, 0, (int) $match[0][1] );
		}
		return $text;
	}

	/**
	 * First short real usage of each tag.
	 *
	 * @param array<int,string> $content Public parts of recent items.
	 * @param string[]          $tags    Tags to look for.
	 * @return array<string,string>
	 */
	private static function real_usages( array $content, array $tags ): array {
		$found = array();
		$tags  = array_values( array_filter( $tags, 'shortcode_exists' ) );
		foreach ( $tags as $tag ) {
			$regex = '/' . get_shortcode_regex( array( $tag ) ) . '/s';
			foreach ( $content as $text ) {
				if ( false === strpos( $text, '[' . $tag ) || ! preg_match_all( $regex, $text, $matches, PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $matches as $match ) {
					if ( '[' !== $match[1] && strlen( $match[0] ) <= self::REAL_MAX_LENGTH ) {
						$found[ $tag ] = trim( $match[0] );
						continue 3;
					}
				}
			}
		}
		return $found;
	}
}
