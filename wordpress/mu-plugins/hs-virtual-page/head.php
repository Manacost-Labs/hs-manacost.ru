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
