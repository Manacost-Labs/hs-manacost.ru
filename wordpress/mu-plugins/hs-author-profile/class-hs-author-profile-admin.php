<?php
/**
 * Admin controller for «Пользователи → Публичный профиль».
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the submenu screen, handles POST/Redirect/GET saves and enqueues assets.
 */
final class HS_Author_Profile_Admin {

	public const PAGE_SLUG    = 'hs-author-profile';
	public const NONCE_ACTION = 'hs_author_profile_save';
	public const NONCE_FIELD  = 'hs_author_profile_nonce';

	/**
	 * Admin screen hook suffix.
	 *
	 * @var string
	 */
	private static string $hook_suffix = '';

	/**
	 * Validation errors from the current POST request.
	 *
	 * @var array<string, string>
	 */
	private static array $errors = array();

	/**
	 * Submitted profile override when validation fails so user input is preserved.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $draft_profile = null;

	/**
	 * Registers WordPress admin hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	/**
	 * Adds «Публичный профиль» under «Пользователи» (or «Профиль» for authors without edit_users).
	 */
	public static function add_menu(): void {
		self::$hook_suffix = (string) add_users_page(
			'Публичный профиль',
			'Публичный профиль',
			'edit_posts',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);

		if ( '' !== self::$hook_suffix ) {
			add_action( 'load-' . self::$hook_suffix, array( self::class, 'handle_request' ) );
		}
	}

	/**
	 * Returns the canonical admin URL for this screen.
	 *
	 * @param int    $target_user_id Optional target user ID (for administrators).
	 * @param string $status         Optional status flag (`saved`).
	 */
	public static function page_url( int $target_user_id = 0, string $status = '' ): string {
		$parent = current_user_can( 'edit_users' ) ? 'users.php' : 'profile.php';
		$args   = array( 'page' => self::PAGE_SLUG );

		if ( $target_user_id > 0 && get_current_user_id() !== $target_user_id && current_user_can( 'edit_users' ) ) {
			$args['user_id'] = $target_user_id;
		}
		if ( '' !== $status ) {
			$args['hs_status'] = $status;
		}

		return add_query_arg( $args, admin_url( $parent ) );
	}

	/**
	 * Processes form submission on the profile screen (POST/Redirect/GET).
	 */
	public static function handle_request(): void {
		if ( 'POST' !== self::request_method() ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html( 'Недостаточно прав для редактирования публичного профиля.' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$target_id = self::resolve_target_user_id_from_post();
		if ( ! HS_Author_Profile_Store::can_edit_user( get_current_user_id(), $target_id ) ) {
			wp_die( esc_html( 'Вы не можете редактировать публичный профиль этого пользователя.' ), '', array( 'response' => 403 ) );
		}

		$raw    = self::extract_post_payload();
		$result = HS_Author_Profile_Store::sanitize_and_validate( $raw );

		if ( ! empty( $result['errors'] ) ) {
			self::$errors        = $result['errors'];
			self::$draft_profile = self::merge_draft_profile( $target_id, $result['data'] );
			return;
		}

		HS_Author_Profile_Store::save( $target_id, $result['data'] );
		wp_safe_redirect( self::page_url( $target_id, 'saved' ) );
		exit;
	}

	/**
	 * Enqueues scoped assets only on the author profile admin screen.
	 *
	 * @param string $hook_suffix Current screen hook suffix.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( '' === self::$hook_suffix || self::$hook_suffix !== $hook_suffix ) {
			return;
		}

		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		HS_Author_Profile_Render::enqueue_card_style();

		$css_file = __DIR__ . '/admin.css';
		$js_file  = __DIR__ . '/admin.js';
		wp_enqueue_style( 'hs-author-profile-admin', plugins_url( 'admin.css', __FILE__ ), array(), (string) filemtime( $css_file ) );
		wp_enqueue_script( 'hs-author-profile-admin', plugins_url( 'admin.js', __FILE__ ), array(), (string) filemtime( $js_file ), true );
	}

	/**
	 * Renders the admin screen.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html( 'Недостаточно прав для просмотра этой страницы.' ), '', array( 'response' => 403 ) );
		}

		$can_switch_users = current_user_can( 'edit_users' );
		$target_id        = self::resolve_target_user_id( $can_switch_users );

		if ( ! HS_Author_Profile_Store::can_edit_user( get_current_user_id(), $target_id ) ) {
			wp_die( esc_html( 'Вы не можете редактировать публичный профиль этого пользователя.' ), '', array( 'response' => 403 ) );
		}

		$profile = null !== self::$draft_profile ? self::$draft_profile : HS_Author_Profile_Store::get( $target_id );
		$users   = $can_switch_users ? self::list_selectable_users() : array();
		$saved   = 'saved' === self::read_query_string( 'hs_status' ) && empty( self::$errors );

		HS_Author_Profile_View::render(
			array(
				'profile'          => $profile,
				'errors'           => self::$errors,
				'saved'            => $saved,
				'can_switch_users' => $can_switch_users,
				'can_upload_files' => current_user_can( 'upload_files' ),
				'users'            => $users,
				'action_url'       => self::page_url( $target_id ),
				'switch_base_url'  => admin_url( $can_switch_users ? 'users.php' : 'profile.php' ),
			)
		);
	}

	/**
	 * Lists editorial users for the administrator user-switcher dropdown.
	 *
	 * @return list<WP_User>
	 */
	private static function list_selectable_users(): array {
		$query = new WP_User_Query(
			array(
				'capability' => array( 'edit_posts' ),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
				'number'     => 200,
			)
		);

		$results = array();
		foreach ( $query->get_results() as $user ) {
			if ( $user instanceof WP_User ) {
				$results[] = $user;
			}
		}
		return $results;
	}

	/**
	 * Resolves the target user ID from query parameters (GET).
	 *
	 * @param bool $can_switch_users Whether current user may edit other users.
	 */
	private static function resolve_target_user_id( bool $can_switch_users ): int {
		$current_id = get_current_user_id();
		if ( ! $can_switch_users ) {
			return $current_id;
		}
		$requested = self::read_query_int( 'user_id' );
		if ( $requested > 0 && get_userdata( $requested ) instanceof WP_User ) {
			return $requested;
		}
		return $current_id;
	}

	/**
	 * Resolves the target user ID from verified POST payload.
	 */
	private static function resolve_target_user_id_from_post(): int {
		$current_id = get_current_user_id();
		if ( ! current_user_can( 'edit_users' ) ) {
			return $current_id;
		}
		$requested = absint( self::unslashed_post_string( 'target_user_id' ) );
		if ( $requested > 0 && get_userdata( $requested ) instanceof WP_User ) {
			return $requested;
		}
		return $current_id;
	}

	/**
	 * Extracts raw form inputs from a verified POST request.
	 *
	 * @return array<string, mixed>
	 */
	private static function extract_post_payload(): array {
		$links = array();
		foreach ( array_keys( HS_Author_Profile_Store::EXTRA_SOCIALS ) as $network ) {
			$links[ $network ] = self::unslashed_post_string( 'social_' . $network );
		}

		return array(
			'custom_name'  => self::unslashed_post_string( 'custom_name' ),
			'avatar_id'    => self::unslashed_post_string( 'avatar_id' ),
			'title'        => self::unslashed_post_string( 'title' ),
			'bio'          => self::unslashed_post_string( 'bio' ),
			'social_url'   => self::unslashed_post_string( 'social_url' ),
			'social_label' => self::unslashed_post_string( 'social_label' ),
			'links'        => $links,
			'enabled'      => '' !== self::unslashed_post_string( 'card_enabled' ),
		);
	}

	/**
	 * Merges failed-validation draft values onto the stored profile shape for form re-render.
	 *
	 * @param int                  $user_id Target user ID.
	 * @param array<string, mixed> $data    Draft data.
	 * @phpstan-param array{custom_name: string, avatar_id: int, title: string, bio: string, social_url: string, social_label: string, links: array<string, string>, enabled: bool} $data
	 * @return array<string, mixed>
	 */
	private static function merge_draft_profile( int $user_id, array $data ): array {
		$base                 = HS_Author_Profile_Store::get( $user_id );
		$base['custom_name']  = $data['custom_name'];
		$base['display_name'] = '' !== $data['custom_name'] ? $data['custom_name'] : $base['wp_display_name'];
		$base['avatar_id']    = $data['avatar_id'];
		$base['avatar_url']   = HS_Author_Profile_Store::resolve_avatar_url( $user_id, $data['avatar_id'] );
		$base['initials']     = HS_Author_Profile_Store::build_initials( $base['display_name'] );
		$base['title']        = $data['title'];
		$base['bio']          = $data['bio'];
		$base['social_url']   = $data['social_url'];
		$base['social_label'] = '' !== $data['social_label'] ? $data['social_label'] : HS_Author_Profile_Store::DEFAULT_SOCIAL_LABEL;
		$base['links']        = $data['links'];
		$base['enabled']      = $data['enabled'];
		return $base;
	}

	/**
	 * Reads current HTTP request method safely.
	 */
	private static function request_method(): string {
		$method = filter_input( INPUT_SERVER, 'REQUEST_METHOD', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		return is_string( $method ) ? strtoupper( $method ) : 'GET';
	}

	/**
	 * Reads a positive integer GET query parameter without direct superglobal access.
	 *
	 * @param string $key Query key.
	 */
	private static function read_query_int( string $key ): int {
		$val = filter_input( INPUT_GET, $key, FILTER_VALIDATE_INT );
		return is_int( $val ) && $val > 0 ? $val : 0;
	}

	/**
	 * Reads a sanitized key string from GET query parameters.
	 *
	 * @param string $key Query key.
	 */
	private static function read_query_string( string $key ): string {
		$val = filter_input( INPUT_GET, $key, FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		return is_string( $val ) ? sanitize_key( $val ) : '';
	}

	/**
	 * Reads one unslashed POST field after nonce verification.
	 *
	 * @param string $key POST field name.
	 */
	private static function unslashed_post_string( string $key ): string {
		$value = filter_input( INPUT_POST, $key, FILTER_UNSAFE_RAW );
		if ( ! is_string( $value ) ) {
			return '';
		}
		return wp_unslash( $value );
	}
}
