<?php
/**
 * Output buffering for virtual pages inside IndexPilot's wp_head buffer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The page decides when to capture wp_head and which social tags to replace.
 */
trait HS_Virtual_Page_Head {

	/**
	 * Whether this page opened a buffer.
	 *
	 * @var bool
	 */
	private static bool $buffering = false;

	/** Register title and description callbacks for WordPress and AIOSEO. */
	private static function register_titles(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 1000 );
		add_filter( 'aioseo_title', array( self::class, 'title' ), 1000 );
		add_filter( 'aioseo_description', array( self::class, 'description' ), 1000 );
	}

	/** Canonical links run before the domain mirror filter at priority 1000. */
	private static function register_social_meta(): void {
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
	}

	/** Capture inside the IndexPilot deduplication buffer. It treats virtual pages as the home page. */
	private static function register_head_buffer(): void {
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Ignore repeated starts while this page is capturing the head.
	 *
	 * @param bool $current Whether the request belongs to this page.
	 */
	private static function buffer_head( bool $current ): void {
		if ( $current && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social title, description and image. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}
}
