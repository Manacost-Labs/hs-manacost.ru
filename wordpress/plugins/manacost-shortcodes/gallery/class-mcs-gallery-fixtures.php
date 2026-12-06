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
 * Only reads. Paid and restricted parts of articles are cut off before the search: an author
 * must not see a code that sits behind a VIP lock.
 */
final class MCS_Gallery_Fixtures {

	private const CACHE_GROUP = 'mcs_gallery';
	private const CACHE_KEY   = 'fixtures_v1';
	private const CACHE_TTL   = 600;

	/** Published items scanned for real usages. */
	private const SCAN_LIMIT = 150;

	/** Longest real usage taken as an example; longer ones fall back to the hand-written example. */
	private const REAL_MAX_LENGTH = 700;

	/** Shortcodes whose enclosed text is restricted; it never becomes an example. */
	private const RESTRICTED = array( 'su_private', 'su_members', 'su_guests', 'su_conditional', 'members_access', 'access', 'members_logged_in', 'is_user_logged_in' );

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
		$key    = self::CACHE_KEY . '_' . md5( implode( ',', $real_tags ) );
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
	 * @param string[] $content Public parts of recent articles.
	 * @return array<string,string>
	 */
	private static function collect( array $content ): array {
		$post_id = self::latest_ids( 'post', 1 );
		$decks   = post_type_exists( 'hs_deck' ) ? self::latest_ids( 'hs_deck', 2 ) : array();
		$images  = self::attachment_ids( 'image', 4 );
		$audio   = self::attachment_ids( 'audio', 3 );
		$video   = self::attachment_ids( 'video', 1 );
		$joined  = implode( "\n", $content );
		$youtube = preg_match( '~https?://(?:www\.)?(?:youtube\.com/watch\?v=|youtu\.be/)[\w-]{11}~', $joined, $match ) ? $match[0] : '';
		$daily   = preg_match( '~https?://(?:www\.)?dailymotion\.com/video/[a-z0-9]+~i', $joined, $daily_match ) ? $daily_match[0] : '';
		$menus   = wp_get_nav_menus();

		$values = array(
			'post_id'         => $post_id ? (string) $post_id[0] : '',
			'post_url'        => $post_id ? (string) get_permalink( $post_id[0] ) : '',
			'deck_id'         => $decks ? (string) $decks[0] : '',
			'deck_ids'        => implode( ',', $decks ),
			'deck_code'       => $decks ? self::deck_code( $decks[0] ) : '',
			'image_id'        => $images ? (string) $images[0] : '',
			'image_ids'       => implode( ',', $images ),
			'image_url'       => $images ? (string) wp_get_attachment_image_url( $images[0], 'large' ) : '',
			'audio_ids'       => implode( ',', $audio ),
			'audio_url'       => $audio ? (string) wp_get_attachment_url( $audio[0] ) : '',
			'video_url'       => $video ? (string) wp_get_attachment_url( $video[0] ) : $youtube,
			'youtube_url'     => $youtube,
			'dailymotion_url' => $daily,
			'menu'            => isset( $menus[0]->name ) ? (string) $menus[0]->name : '',
			'parent_page_id'  => self::parent_page_id(),
			'bg_game'         => self::pinned_bg_game(),
			'future_date'     => gmdate( 'Y-m-d', time() + 45 * DAY_IN_SECONDS ),
		);

		return $values;
	}

	/**
	 * IDs of the latest published items of a post type.
	 *
	 * @param string $post_type Post type.
	 * @param int    $count     How many.
	 * @return list<int>
	 */
	private static function latest_ids( string $post_type, int $count ): array {
		$ids = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => $count,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * IDs of the latest attachments of a MIME family.
	 *
	 * @param string $mime  image, audio or video.
	 * @param int    $count How many.
	 * @return list<int>
	 */
	private static function attachment_ids( string $mime, int $count ): array {
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_mime_type'   => $mime,
				'numberposts'      => $count,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return array_values( array_map( 'intval', $ids ) );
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
	 * Public parts of recent published articles, pages and decks.
	 *
	 * Everything from the first VIP lock on is dropped, as are restricted wrappers and
	 * password-protected items.
	 *
	 * @return list<string>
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

		$content = array();
		foreach ( $posts as $post ) {
			$content[] = self::public_part( (string) $post->post_content );
		}
		return $content;
	}

	/**
	 * Text of an article that every visitor sees.
	 *
	 * @param string $text Raw post content.
	 */
	public static function public_part( string $text ): string {
		$lock = stripos( $text, '[vip_locker' );
		if ( false !== $lock ) {
			$text = substr( $text, 0, $lock );
		}
		$restricted = array_values( array_filter( self::RESTRICTED, 'shortcode_exists' ) );
		if ( $restricted ) {
			$text = (string) preg_replace( '/' . get_shortcode_regex( $restricted ) . '/s', '', $text );
		}
		return $text;
	}

	/**
	 * First short real usage of each tag.
	 *
	 * @param string[] $content Public parts of recent articles.
	 * @param string[] $tags    Tags to look for.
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
