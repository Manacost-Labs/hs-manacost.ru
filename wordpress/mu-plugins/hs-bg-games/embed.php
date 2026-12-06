<?php
/**
 * Battlegrounds games: a game card inside an article, [hs_bg_game id="ba83a873"].
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Editors and workspace authors copy the shortcode from the feed or a game page. An embedded game is pinned when the article is saved or first shown, so the card and
 * its game page keep working after the game leaves the feed.
 */
final class HS_BG_Games_Embed {

	public const TAG         = 'hs_bg_game';
	public const OPTION      = 'hs_bg_games_pinned';
	private const MAX_PINNED = 500;
	private const PATTERN    = '/\[hs_bg_game\s+[^\]]*?id=["\']?([0-9a-f]{8})/';

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( self::TAG, array( self::class, 'shortcode' ) );
		add_action( 'save_post', array( self::class, 'save_post' ), 10, 2 );
		add_action( 'wp_ajax_hs_bg_games_editor', array( self::class, 'editor' ) );
	}

	/**
	 * Card of an embedded game, or an HTML comment when the game is unknown.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => '' ), is_array( $atts ) ? $atts : array(), self::TAG );
		$slug = strtolower( trim( (string) $atts['id'] ) );
		$game = 1 === preg_match( '/^[0-9a-f]{8}$/D', $slug ) && ! HS_BG_Games_Page::disabled() ? self::find( $slug ) : null;
		if ( null === $game ) {
			return '<!-- hs_bg_game: партия не найдена -->';
		}
		if ( null === self::pinned( $slug ) ) {
			self::pin( array( $game ) );
		}
		return '<div class="hs-bgg-embed" data-card-base="' . esc_url( HS_BG_Games_Render::card_base() ) . '">'
			. HS_BG_Games_Render::card( $game, 'embed', HS_BG_Games_Meta::landing_links( HS_BG_Games_Sync::feed()['games'] ) ) . '</div>';
	}

	/** Whether the current singular page embeds a game (its assets are needed). */
	public static function on_page(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_post();
		return $post instanceof WP_Post && false !== strpos( $post->post_content, '[' . self::TAG ) && has_shortcode( $post->post_content, self::TAG );
	}

	/**
	 * Pin the games an article embeds when it is saved.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $post    Post.
	 */
	public static function save_post( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( (int) $post_id ) || wp_is_post_autosave( (int) $post_id ) || false === strpos( $post->post_content, '[' . self::TAG ) ) {
			return;
		}
		preg_match_all( self::PATTERN, $post->post_content, $matches );
		$games = array();
		foreach ( array_unique( $matches[1] ) as $slug ) {
			$game = null === self::pinned( $slug ) ? self::find( $slug ) : null;
			if ( null !== $game ) {
				$games[] = $game;
			}
		}
		self::pin( $games );
	}

	/** Whether the signed-in user may copy shortcodes (admin-ajax, signed-in users only). */
	public static function editor(): void {
		nocache_headers();
		$workspace_author = class_exists( 'HS_Roles_Author' ) && HS_Roles_Author::applies() && current_user_can( 'read' );
		wp_send_json( array( 'editor' => current_user_can( 'edit_posts' ) || $workspace_author ) );
	}

	/**
	 * A pinned game by its short id.
	 *
	 * @param string $slug First eight characters of the review id.
	 * @return array<string, mixed>|null
	 */
	public static function pinned( string $slug ): ?array {
		$pinned = get_option( self::OPTION, array() );
		$game   = is_array( $pinned ) ? ( $pinned[ $slug ] ?? null ) : null;
		return is_array( $game ) && is_string( $game['id'] ?? null ) && str_starts_with( $game['id'], $slug ) ? $game : null;
	}

	/**
	 * Every pinned game.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$pinned = get_option( self::OPTION, array() );
		return array_values( array_filter( is_array( $pinned ) ? $pinned : array(), static fn( $game ): bool => is_array( $game ) && is_string( $game['id'] ?? null ) ) );
	}

	/**
	 * A game of the feed or a pinned one.
	 *
	 * @param string $slug Short id.
	 * @return array<string, mixed>|null
	 */
	private static function find( string $slug ): ?array {
		foreach ( HS_BG_Games_Sync::feed()['games'] as $game ) {
			if ( str_starts_with( (string) $game['id'], $slug ) ) {
				return $game;
			}
		}
		return self::pinned( $slug );
	}

	/**
	 * Keep games for the articles that embed them.
	 *
	 * @param list<array<string, mixed>> $games Games to pin.
	 */
	private static function pin( array $games ): void {
		if ( array() === $games ) {
			return;
		}
		$pinned = get_option( self::OPTION, array() );
		$pinned = is_array( $pinned ) ? $pinned : array();
		foreach ( $games as $game ) {
			$slug = substr( (string) $game['id'], 0, 8 );
			if ( ! isset( $pinned[ $slug ] ) && count( $pinned ) < self::MAX_PINNED ) {
				$pinned[ $slug ] = $game;
			}
		}
		update_option( self::OPTION, $pinned, false );
	}
}
