<?php
/**
 * Deck feed guard: a user without `hs_deck_publish_to_feed` can save decks only into the hidden pool.
 *
 * The deck feed shows a published deck unless `_hide_from_feed` is '1'. Every write path (editor
 * form, list bulk actions, quick edit, REST meta, plugin AJAX) goes through the metadata API, so
 * the guard sits there; a save_post pass covers decks created without the meta at all.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Forces `_hide_from_feed = '1'` for decks saved by users who may not publish to the feed.
 */
final class HS_Roles_Feed {

	public const META = '_hide_from_feed';

	public const POST_TYPE = 'hs_deck';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'add_post_metadata', array( self::class, 'guard_write' ), 10, 4 );
		add_filter( 'update_post_metadata', array( self::class, 'guard_write' ), 10, 4 );
		add_filter( 'delete_post_metadata', array( self::class, 'guard_delete' ), 10, 3 );
		add_action( 'save_post_' . self::POST_TYPE, array( self::class, 'keep_hidden' ), 99 );
		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( self::class, 'bulk_actions' ), 99 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Whether the current request belongs to a signed-in user without the feed capability.
	 * Cron and WP-CLI without a user keep their behaviour. Administrators (manage_options) are never
	 * restricted, so restoring roles without the capability cannot hide every new deck.
	 */
	public static function restricted(): bool {
		return is_user_logged_in() && ! current_user_can( HS_Roles_Caps::ACCESS ) && ! current_user_can( HS_Roles_Caps::FEED );
	}

	/**
	 * Whether a meta write would show a deck in the feed for a restricted user.
	 *
	 * @param int    $post_id  Post.
	 * @param string $meta_key Key.
	 * @param mixed  $value    Value.
	 */
	private static function reveals( int $post_id, string $meta_key, $value ): bool {
		if ( $post_id <= 0 || self::META !== $meta_key ) {
			return false;
		}
		$flag = is_scalar( $value ) ? (string) $value : '';
		return '1' !== $flag && self::POST_TYPE === get_post_type( $post_id ) && self::restricted();
	}

	/**
	 * Metadata add and update filter: any value other than '1' is stored as '1'.
	 *
	 * @param mixed  $check     Short-circuit value.
	 * @param int    $object_id Post.
	 * @param string $meta_key  Key.
	 * @param mixed  $value     Value.
	 * @return mixed
	 */
	public static function guard_write( $check, $object_id, $meta_key, $value ) {
		if ( null !== $check || ! self::reveals( (int) $object_id, (string) $meta_key, $value ) ) {
			return $check;
		}
		update_post_meta( (int) $object_id, self::META, '1' );
		return true;
	}

	/**
	 * Metadata delete filter: removing the flag would show the deck, so it is set to '1' instead.
	 *
	 * @param mixed  $check     Short-circuit value.
	 * @param int    $object_id Post.
	 * @param string $meta_key  Key.
	 * @return mixed
	 */
	public static function guard_delete( $check, $object_id, $meta_key ) {
		if ( null !== $check || ! self::reveals( (int) $object_id, (string) $meta_key, '' ) ) {
			return $check;
		}
		update_post_meta( (int) $object_id, self::META, '1' );
		return true;
	}

	/**
	 * Safety net after every deck save by a restricted user, including paths that never write the meta.
	 *
	 * @param int $post_id Deck.
	 */
	public static function keep_hidden( $post_id ): void {
		if ( self::restricted() && '1' !== get_post_meta( (int) $post_id, self::META, true ) ) {
			update_post_meta( (int) $post_id, self::META, '1' );
		}
	}

	/**
	 * Deck list: no «Показать в ленте» bulk action for restricted users.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public static function bulk_actions( $actions ): array {
		$actions = (array) $actions;
		if ( self::restricted() ) {
			unset( $actions['hs_show_in_feed'] );
		}
		return $actions;
	}

	/**
	 * Deck editor: the feed checkbox is locked on with a note.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! self::restricted() ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script( 'hs-roles-deck-feed', plugins_url( 'deck-feed.js', __FILE__ ), array(), HS_Roles_Caps::ASSETS, true );
		wp_localize_script(
			'hs-roles-deck-feed',
			'hsRolesDeckFeed',
			array( 'note' => 'Колода сохраняется в скрытый пул. Показать её в ленте колод может редактор.' )
		);
	}
}
