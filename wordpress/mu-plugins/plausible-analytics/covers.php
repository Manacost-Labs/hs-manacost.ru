<?php
/**
 * Public article cover metadata for Plausible.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Supply actual attachment IDs even when Newspaper uses background pictures. */
final class Manacost_Cover_Events {
	/**
	 * Published permalink to article and thumbnail.
	 *
	 * @var array<string, array{int,int}>
	 */
	private static array $cards = array();

	/** Scope collection to public lists and Newspaper pagination. */
	public static function boot(): void {
		add_action( 'wp_head', array( self::class, 'listing' ), 21 );
		add_action( 'wp_ajax_nopriv_td_ajax_block', array( self::class, 'pagination' ), 1 );
		add_action( 'wp_ajax_nopriv_td_ajax_loop', array( self::class, 'pagination' ), 1 );
	}

	/** Use the existing production tracker gate. */
	public static function listing(): void {
		if ( ! has_action( 'wp_head', array( 'Manacost_Plausible_Analytics', 'render_tracker' ) ) || is_user_logged_in() || is_preview() || is_feed() ) {
			return;
		}
		$home = is_front_page() || is_home();
		$list = is_category() || is_tag() || is_author() || is_date() || is_post_type_archive( 'post' )
			|| ( class_exists( 'HS_Site_Feed' ) && HS_Site_Feed::is_feed_page() )
			|| ( class_exists( 'HS_Category_Archive_Hubs' ) && HS_Category_Archive_Hubs::is_request() )
			|| ( class_exists( 'HS_Category_Archive_Top_Decks' ) && HS_Category_Archive_Top_Decks::is_request() );
		if ( ! $home && ! $list ) {
			return;
		}
		add_filter( 'td_wp_booster_module_constructor', array( self::class, 'remember' ), 20, 2 );
		add_action( 'wp_footer', array( self::class, 'metadata' ), 19 );
		wp_enqueue_script( 'hs-cover-events', plugins_url( 'covers.js', __FILE__ ), array(), (string) filemtime( __DIR__ . '/covers.js' ), true );
	}

	/**
	 * Remember only public article modules, never drafts or placeholders.
	 *
	 * @param mixed $module Newspaper module.
	 * @param mixed $post   Module post.
	 * @return mixed
	 */
	public static function remember( $module, $post ) {
		if ( $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ) {
			$cover = (int) get_post_thumbnail_id( $post );
			$url   = get_permalink( $post );
			if ( $cover > 0 && $url ) {
				self::$cards[ $url ] = array( $post->ID, $cover );
			}
		}
		return $module;
	}

	/** The initial grid is already printed when the footer runs. */
	public static function metadata(): void {
		echo '<script type="application/json" id="hs-cover-map">';
		echo wp_json_encode( self::$cards, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with escaped HTML delimiters.
		echo '</script>';
	}

	/** Newspaper returns HTML inside a JSON object for load-more requests. */
	public static function pagination(): void {
		add_filter( 'td_wp_booster_module_constructor', array( self::class, 'remember' ), 20, 2 );
		ob_start( array( self::class, 'annotate' ) );
	}

	/**
	 * Annotate cover anchors only. Leave unrelated or malformed responses intact.
	 *
	 * @param string $raw Original Newspaper response.
	 */
	public static function annotate( string $raw ): string {
		if ( ! self::$cards || ! str_contains( $raw, 'td-module-thumb' ) ) {
			return $raw;
		}
		$data = json_decode( $raw );
		if ( ! is_object( $data ) ) {
			return $raw;
		}
		foreach ( array( 'td_data', 'server_reply_html_data' ) as $key ) {
			if ( ! isset( $data->$key ) || ! is_string( $data->$key ) ) {
				continue;
			}
			$tags = new WP_HTML_Tag_Processor( $data->$key );
			while ( $tags->next_tag(
				array(
					'tag_name'   => 'A',
					'class_name' => 'td-image-wrap',
				)
			) ) {
				$url = $tags->get_attribute( 'href' );
				if ( is_string( $url ) && isset( self::$cards[ $url ] ) ) {
					$tags->set_attribute( 'data-article-id', (string) self::$cards[ $url ][0] );
					$tags->set_attribute( 'data-cover-id', (string) self::$cards[ $url ][1] );
				}
			}
			$data->$key = $tags->get_updated_html();
			$encoded    = wp_json_encode( $data );
			return false === $encoded ? $raw : $encoded;
		}
		return $raw;
	}
}
