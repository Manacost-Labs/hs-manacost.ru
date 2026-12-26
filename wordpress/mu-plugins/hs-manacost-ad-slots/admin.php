<?php
/**
 * Advertising slots: «Реклама» submenu screens and form handlers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/** Controller for «Рекламные места» and «Витрина мест». */
final class HS_Ad_Slots_Admin {

	public const PARENT   = 'hs-ad-rates';
	public const SLUG     = 'hs-ad-slots';
	public const SHOWCASE = 'hs-ad-showcase';
	public const SAVE     = 'hs_ad_slots_save';
	public const REMOVE   = 'hs_ad_slots_remove';
	public const ROTATION = 'hs_ad_slots_rotation';
	public const FIELD    = 'hs_ad_slot';
	private const DRAFT   = 'hs_ad_slots_draft_';

	/**
	 * Hook suffixes of the owned screens.
	 *
	 * @var list<string>
	 */
	private static array $hooks = array();

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save' ) );
		add_action( 'admin_post_' . self::REMOVE, array( self::class, 'remove' ) );
		add_action( 'admin_post_' . self::ROTATION, array( self::class, 'rotation' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_args' ) );
	}

	/** Submenus under the «Реклама» menu of the ad rates plugin. */
	public static function menu(): void {
		$cap = HS_Ad_Slots_Model::CAP;
		add_submenu_page( self::PARENT, 'Реклама — форматы и цены', 'Форматы и цены', $cap, self::PARENT );
		$due           = count( HS_Ad_Slots_Model::attention() );
		$label         = 'Рекламные места' . ( $due > 0 ? sprintf( ' <span class="awaiting-mod count-%1$d" title="%2$s"><span>%1$d</span></span>', $due, esc_attr( 'Размещения, которые скоро закончатся или уже закончились' ) ) : '' );
		self::$hooks[] = (string) add_submenu_page( self::PARENT, 'Рекламные места', $label, $cap, self::SLUG, array( self::class, 'page' ) );
		self::$hooks[] = (string) add_submenu_page( self::PARENT, 'Витрина рекламных мест', 'Витрина мест', $cap, self::SHOWCASE, array( self::class, 'showcase' ) );
	}

	/**
	 * Drops one-time status flags from the address bar after display.
	 *
	 * @param array<int, string> $args Removable query args.
	 * @return array<int, string>
	 */
	public static function removable_args( array $args ): array {
		$args[] = 'hs-ad-slots';
		return $args;
	}

	/**
	 * Styles and scripts only on the owned screens.
	 *
	 * @param string $hook Current admin hook suffix.
	 */
	public static function assets( string $hook ): void {
		if ( ! in_array( $hook, self::$hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'hs-ad-slots-admin', plugins_url( 'admin.css', __FILE__ ), array(), hs_static_asset_version( __DIR__ . '/admin.css', HS_Ad_Slots_Render::VERSION ) );
		wp_enqueue_style( 'hs-ad-slots-showcase', plugins_url( 'showcase.css', __FILE__ ), array(), hs_static_asset_version( __DIR__ . '/showcase.css', HS_Ad_Slots_Render::VERSION ) );
		wp_enqueue_media();
		wp_enqueue_script( 'hs-ad-slots-admin', plugins_url( 'admin.js', __FILE__ ), array( 'jquery' ), hs_static_asset_version( __DIR__ . '/admin.js', HS_Ad_Slots_Render::VERSION ), true );
	}

	/** Saves one slot; a failed validation keeps the entered values for correction. */
	public static function save(): void {
		if ( ! current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			wp_die( 'Недостаточно прав для изменения рекламы.', 'Нет доступа', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE );
		$slot = isset( $_POST['slot'] ) ? sanitize_key( wp_unslash( $_POST['slot'] ) ) : '';
		// Raw input is validated field by field in HS_Ad_Slots_Model::sanitize().
		$raw    = isset( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result = HS_Ad_Slots_Model::sanitize( $slot, $raw );
		$def    = HS_Ad_Slots_Catalog::get( $slot );
		if ( null === $def || ! $def['wired'] ) {
			self::redirect( '', 'unknown' );
		}
		if ( array() !== $result['errors'] ) {
			set_transient(
				self::DRAFT . get_current_user_id(),
				array(
					'slot'   => $slot,
					'input'  => $result['input'],
					'errors' => $result['errors'],
				),
				15 * MINUTE_IN_SECONDS
			);
			self::redirect( $slot, 'error' );
		}
		$saved = HS_Ad_Slots_Model::save( $slot, $result['data'] );
		HS_Ad_Slots_Cache::refresh( $saved );
		self::redirect( $slot, 'saved' );
	}

	/** Removes the creative from one slot. */
	public static function remove(): void {
		if ( ! current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			wp_die( 'Недостаточно прав для изменения рекламы.', 'Нет доступа', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REMOVE );
		$slot = isset( $_POST['slot'] ) ? sanitize_key( wp_unslash( $_POST['slot'] ) ) : '';
		if ( HS_Ad_Slots_Model::remove( $slot ) ) {
			HS_Ad_Slots_Cache::purge();
		}
		self::redirect( $slot, 'removed' );
	}

	/** Saves how long each header slide stays on screen. */
	public static function rotation(): void {
		if ( ! current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			wp_die( 'Недостаточно прав для изменения рекламы.', 'Нет доступа', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ROTATION );
		$seconds = isset( $_POST['seconds'] ) ? absint( wp_unslash( $_POST['seconds'] ) ) : 0;
		if ( $seconds < 3 || $seconds > 30 ) {
			self::redirect( '', 'rotation-error', array( 'view' => 'carousel' ) );
		}
		if ( HS_Ad_Slots_Model::rotation() !== $seconds ) {
			HS_Ad_Slots_Model::save_rotation( $seconds );
			HS_Ad_Slots_Cache::purge();
		}
		self::redirect( '', 'rotation', array( 'view' => 'carousel' ) );
	}

	/** «Рекламные места»: list of places or the form of one place. */
	public static function page(): void {
		if ( ! current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 'Нет доступа', array( 'response' => 403 ) );
		}
		// Read-only navigation state.
		$slot  = isset( $_GET['slot'] ) ? sanitize_key( wp_unslash( $_GET['slot'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['hs-ad-slots'] ) ? sanitize_key( wp_unslash( $_GET['hs-ad-slots'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$def   = HS_Ad_Slots_Catalog::get( $slot );
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap hs-ad-slots-admin">';
		if ( 'carousel' === $view ) {
			HS_Ad_Slots_Admin_Board::carousel( $state );
		} elseif ( null !== $def && $def['wired'] ) {
			$draft = self::take_draft( $slot );
			HS_Ad_Slots_Admin_View::edit( $slot, $state, $draft['input'], $draft['errors'] );
		} else {
			HS_Ad_Slots_Admin_Board::overview( $state );
		}
		echo '</div>';
	}

	/** «Витрина мест»: the same gallery advertisers see, with the public link. */
	public static function showcase(): void {
		if ( ! current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 'Нет доступа', array( 'response' => 403 ) );
		}
		echo '<div class="wrap hs-ad-slots-admin">';
		HS_Ad_Slots_Admin_View::showcase();
		echo '</div>';
	}

	/**
	 * Admin URL of the list or of one slot.
	 *
	 * @param string                $slot  Slot key or ''.
	 * @param string                $state One-time status flag.
	 * @param array<string, string> $extra More query arguments, such as the tab.
	 */
	public static function url( string $slot = '', string $state = '', array $extra = array() ): string {
		$args = array_merge( array( 'page' => self::SLUG ), $extra );
		if ( '' !== $slot ) {
			$args['slot'] = $slot;
		}
		if ( '' !== $state ) {
			$args['hs-ad-slots'] = $state;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Unsaved input and errors left by a failed save.
	 *
	 * @param string $slot Slot key.
	 * @return array{input: array<string, string>, errors: array<string, string>}
	 */
	private static function take_draft( string $slot ): array {
		$key   = self::DRAFT . get_current_user_id();
		$draft = get_transient( $key );
		$empty = array(
			'input'  => array(),
			'errors' => array(),
		);
		if ( ! is_array( $draft ) || ( $draft['slot'] ?? '' ) !== $slot || ! is_array( $draft['input'] ?? null ) || ! is_array( $draft['errors'] ?? null ) ) {
			return $empty;
		}
		delete_transient( $key );
		return array(
			'input'  => array_map( 'strval', $draft['input'] ),
			'errors' => array_map( 'strval', $draft['errors'] ),
		);
	}

	/**
	 * Back to the screen with a status flag.
	 *
	 * @param string                $slot  Slot key.
	 * @param string                $state Status flag.
	 * @param array<string, string> $extra More query arguments.
	 */
	private static function redirect( string $slot, string $state, array $extra = array() ): never {
		wp_safe_redirect( self::url( $slot, $state, $extra ) );
		exit;
	}
}
