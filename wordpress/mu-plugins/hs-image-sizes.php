<?php
/**
 * Plugin Name: HS Image Sizes
 * Description: Pictures inserted into an article by address (old guides, patch notes) get their real width and height when the page is printed, so the text no longer jumps while they load.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Author: Manacost
 *
 * WordPress fills in the size of a picture from the media library. A picture inserted by address has none, and the
 * browser learns it only from the file: about 850 articles, up to 211 pictures in one.
 *
 * The sizes live in the post meta self::META. The first uncached view of an article with unknown pictures queues a
 * background job; the job reads the first bytes of each file and refreshes the cached page. The jobs stand in line one
 * after another, so a wave of first views does not hold up the other jobs of the site. Nothing is measured while a page
 * is being printed, and the text of the article in the database is never changed.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Measures pictures inserted by address and prints their width and height. */
final class HS_Image_Sizes {

	/** Post meta: key of an address => array( width, height ), or array( 0, time of the next attempt ) after a failure. */
	public const META = '_hs_image_sizes';

	/** Single cron event with the post ID. */
	public const HOOK = 'hs_image_sizes_measure';

	/** The only servers the job asks: ours and the news CDN of Blizzard. Together 99.9 % of such pictures (2027-01-01). */
	private const HOSTS = array( 'hs-manacost.ru', 'api.hs-manacost.ru', 'old.kolodahearthstone.ru', 'bnetcmsus-a.akamaihd.net' );

	/** Both addresses of the site keep their own copy of a page. */
	private const PAGES = array( 'hs-manacost.ru', 'hs-manacost.com' );

	/** Pictures and seconds of one run; the rest waits for the next one. */
	private const PER_RUN     = 40;
	private const RUN_SECONDS = 10;

	/** Seconds between two jobs, and how far ahead the line may reach. A page that finds no place asks at its next view. */
	private const STEP = 15;
	private const LINE = 600;

	/** The size is written at the start of a file; a JPEG may keep a colour profile and a preview before it. */
	private const HEAD_BYTES = 131072;

	/** Larger numbers come from a broken header, not from a picture of an article. */
	private const MAX_EDGE = 20000;

	/** Register hooks. */
	public static function register(): void {
		// Before HS_Article_Image_Frame (9), which skips pictures it knows to be small, and before shortcodes (11).
		add_filter( 'the_content', array( self::class, 'add_sizes' ), 8 );
		add_action( self::HOOK, array( self::class, 'measure' ) );
	}

	/**
	 * Print the known sizes and queue the unknown ones.
	 *
	 * @param mixed $content Article text.
	 * @return mixed
	 */
	public static function add_sizes( $content ) {
		$post_id = (int) get_the_ID();
		if ( ! is_string( $content ) || $post_id <= 0 || is_admin() || is_feed() || ! self::is_readable( $content ) ) {
			return $content;
		}
		$sizes   = self::sizes( $post_id );
		$unknown = false;
		$changed = false;
		$tag     = new WP_HTML_Tag_Processor( $content );
		while ( $tag->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$url = self::address( $tag );
			if ( '' === $url ) {
				continue;
			}
			$size = $sizes[ self::key( $url ) ] ?? null;
			if ( self::is_due( $size ) ) {
				$unknown = true;
			} elseif ( $size[0] > 0 ) {
				$tag->set_attribute( 'width', (string) $size[0] );
				$tag->set_attribute( 'height', (string) $size[1] );
				$changed = true;
			}
		}
		if ( $unknown && is_singular( 'post' ) && ! is_preview() && get_queried_object_id() === $post_id && 'publish' === get_post_status( $post_id ) ) {
			self::queue( $post_id );
		}

		return $changed ? $tag->get_updated_html() : $content;
	}

	/**
	 * Measure the unknown pictures of one article and refresh its cached page.
	 *
	 * @param mixed $post_id Post ID from the cron event.
	 */
	public static function measure( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		// Articles only: refreshing the front page or a parent page would drop the copies of every page below it.
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || ! self::is_readable( $post->post_content ) ) {
			return;
		}
		$known    = self::sizes( $post->ID );
		$sizes    = array();
		$asked    = 0;
		$found    = false;
		$rest     = false;
		$deadline = time() + self::RUN_SECONDS;
		$tag      = new WP_HTML_Tag_Processor( $post->post_content );
		while ( $tag->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$url = self::address( $tag );
			$key = self::key( $url );
			if ( '' === $url || isset( $sizes[ $key ] ) ) {
				continue;
			}
			if ( ! self::is_due( $known[ $key ] ?? null ) ) {
				$sizes[ $key ] = $known[ $key ];
				continue;
			}
			if ( $asked >= self::PER_RUN || time() >= $deadline ) {
				$rest = true;
				continue;
			}
			++$asked;
			$sizes[ $key ] = self::read( $url );
			$found         = $found || $sizes[ $key ][0] > 0;
		}
		if ( $sizes !== $known ) {
			// Pictures no longer in the text drop out here.
			update_post_meta( $post->ID, self::META, $sizes );
		}
		if ( $rest ) {
			self::queue( $post->ID );
		}
		$page = $found ? wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ) : null;
		if ( is_string( $page ) && '/' !== $page && function_exists( 'rocket_clean_files' ) ) {
			// This page only: the lists do not change.
			rocket_clean_files( array_map( static fn( string $host ): string => 'https://' . $host . $page, self::PAGES ) );
		}
	}

	/**
	 * Whether the text has pictures and can be read as HTML: with a picture inside the attributes of a shortcode,
	 * an edit could break the shortcode. Without the check of HS_Article_Image_Frame the text stays as it is.
	 *
	 * @param string $content Article text.
	 */
	private static function is_readable( string $content ): bool {
		return false !== stripos( $content, '<img' ) && class_exists( 'HS_Article_Image_Frame', false ) && ! HS_Article_Image_Frame::has_tag_in_shortcode_attributes( $content );
	}

	/**
	 * Absolute address of a picture that needs its size and may be measured, '' for any other.
	 *
	 * @param WP_HTML_Tag_Processor $tag The <img> tag.
	 */
	private static function address( WP_HTML_Tag_Processor $tag ): string {
		// One written number is the author's choice; the sizes of a srcset and of the media library are not ours.
		if ( null !== $tag->get_attribute( 'width' ) || null !== $tag->get_attribute( 'height' ) || null !== $tag->get_attribute( 'srcset' ) ) {
			return '';
		}
		if ( 1 === preg_match( '/\bwp-image-\d+\b/', (string) $tag->get_attribute( 'class' ) ) ) {
			return '';
		}
		// With a height of its own in the style, a printed width would stretch the picture.
		if ( 1 === preg_match( '/height\s*:\s*(?!auto)\S/i', (string) $tag->get_attribute( 'style' ) ) ) {
			return '';
		}
		$url = trim( (string) $tag->get_attribute( 'src' ) );
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			// The .ru address on the mirror too: the sizes are kept under it.
			$url = 'https://' . self::PAGES[0] . $url;
		}
		$url  = (string) preg_replace( '#^(?:http:)?//#i', 'https://', $url );
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return str_starts_with( $url, 'https://' ) && is_string( $host ) && in_array( strtolower( $host ), self::HOSTS, true ) ? $url : '';
	}

	/**
	 * Short name of an address in the meta: an article may keep two hundred of them.
	 *
	 * @param string $url Absolute address.
	 */
	private static function key( string $url ): string {
		return substr( md5( $url ), 0, 12 );
	}

	/**
	 * Saved sizes of an article; damaged rows count as unknown.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array{0: int, 1: int}>
	 */
	private static function sizes( int $post_id ): array {
		$saved = get_post_meta( $post_id, self::META, true );
		$sizes = array();
		foreach ( is_array( $saved ) ? $saved : array() as $key => $size ) {
			if ( is_array( $size ) && isset( $size[0], $size[1] ) && is_int( $size[0] ) && is_int( $size[1] ) && $size[0] >= 0 && $size[1] > 0 ) {
				$sizes[ (string) $key ] = array( $size[0], $size[1] );
			}
		}

		return $sizes;
	}

	/**
	 * Whether a picture has to be measured: never seen, or failed and its pause is over.
	 *
	 * @param array{0: int, 1: int}|null $size Saved size.
	 */
	private static function is_due( ?array $size ): bool {
		return null === $size || ( 0 === $size[0] && $size[1] <= time() );
	}

	/**
	 * Queue the job once per article, behind the jobs already in the line.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function queue( int $post_id ): void {
		$turn = max( time() + 5, (int) get_transient( self::HOOK ) + self::STEP );
		if ( $turn <= time() + self::LINE && false === wp_next_scheduled( self::HOOK, array( $post_id ) ) ) {
			set_transient( self::HOOK, $turn, 2 * self::LINE );
			wp_schedule_single_event( $turn, self::HOOK, array( $post_id ) );
		}
	}

	/**
	 * Width and height from the first bytes of a file.
	 *
	 * @param string $url Address on one of self::HOSTS.
	 * @return array{0: int, 1: int}
	 */
	private static function read( string $url ): array {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => self::HEAD_BYTES,
				'headers'             => array( 'Range' => 'bytes=0-' . ( self::HEAD_BYTES - 1 ) ),
			)
		);
		$code     = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code || 206 === $code ) {
			$size = @getimagesizefromstring( wp_remote_retrieve_body( $response ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that is not a picture is an expected answer, not a fault to log.
			if ( is_array( $size ) && $size[0] > 0 && $size[1] > 0 && max( $size[0], $size[1] ) <= self::MAX_EDGE ) {
				return array( $size[0], $size[1] );
			}
		}

		// A lost or unreadable file is asked again in a month, a server that did not answer tomorrow.
		return array( 0, time() + ( $code > 0 && $code < 500 && 429 !== $code ? MONTH_IN_SECONDS : DAY_IN_SECONDS ) );
	}
}

HS_Image_Sizes::register();
