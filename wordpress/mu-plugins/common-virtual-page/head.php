<?php
/**
 * Output buffering for virtual pages inside IndexPilot's wp_head buffer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/head-buffer.php';

/** Metadata callbacks for pages supporting AIOSEO as well as IndexPilot. */
trait HS_Virtual_Page_Head {
	use HS_Virtual_Head_Buffer;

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
}
