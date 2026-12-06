<?php
/**
 * Plugin Name: HS Media Favorites
 * Description: Общее избранное медиатеки: звезда на плитке и вкладка «Избранное» в окне медиафайлов.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Избранное одно на всех: пометка хранится в метаполе вложения, её видит и меняет
 * каждый, кто может загружать файлы.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-media-favorites/class-hs-media-favorites-page.php';

/** Shared favourites for the media library. */
final class HS_Media_Favorites {

	/** Attachment meta that marks a favourite (value '1'). */
	public const META_KEY = '_hs_media_favorite';

	/** AJAX action and nonce name. */
	public const ACTION = 'hs_media_favorite';

	/** Submenu page slug under Медиафайлы (upload.php?page=hs-media-favorites). */
	public const PAGE_SLUG = 'hs-media-favorites';

	/** Register hooks. */
	public static function register(): void {
		add_filter( 'wp_prepare_attachment_for_js', array( self::class, 'prepare' ), 10, 2 );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'query' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'ajax' ) );
		add_action( 'wp_enqueue_media', array( self::class, 'enqueue' ) );
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_page' ) );
	}

	/** Register the «Избранное» submenu under «Медиафайлы». */
	public static function register_menu(): void {
		add_media_page(
			__( 'Избранные медиафайлы', 'manacost' ),
			__( 'Избранное', 'manacost' ),
			'upload_files',
			self::PAGE_SLUG,
			array( HS_Media_Favorites_Page::class, 'render' )
		);
	}

	/**
	 * Load assets for «Медиафайлы → Избранное» only on that admin screen.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 * @return void
	 */
	public static function enqueue_page( string $hook_suffix ): void {
		if ( HS_Media_Favorites_Page::SCREEN_HOOK !== $hook_suffix || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$dir = __DIR__ . '/hs-media-favorites/';
		wp_enqueue_style( 'hs-media-favorites-page', plugins_url( 'hs-media-favorites/page.css', __FILE__ ), array(), (string) filemtime( $dir . 'page.css' ) );
		wp_enqueue_script( 'hs-media-favorites-page', plugins_url( 'hs-media-favorites/page.js', __FILE__ ), array( 'wp-util', 'wp-a11y' ), (string) filemtime( $dir . 'page.js' ), true );
		wp_localize_script(
			'hs-media-favorites-page',
			'hsMediaFavoritesPage',
			array(
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
				'labels' => array(
					'copied'        => __( 'Скопировано', 'manacost' ),
					'copiedNotice'  => __( 'Ссылка скопирована в буфер обмена', 'manacost' ),
					'copyFailed'    => __( 'Не удалось скопировать ссылку.', 'manacost' ),
					'removed'       => __( 'Убрано из избранного', 'manacost' ),
					'error'         => __( 'Не удалось изменить избранное. Повторите попытку.', 'manacost' ),
					/* translators: %d: number of favourite media files. */
					'countTemplate' => __( 'В избранном: %d', 'manacost' ),
				),
			)
		);
	}

	/**
	 * Expose the flag to the media views.
	 *
	 * @param mixed $response Attachment data for JS.
	 * @param mixed $attachment Attachment post.
	 * @return mixed
	 */
	public static function prepare( $response, $attachment ) {
		if ( is_array( $response ) && $attachment instanceof WP_Post ) {
			$response['hsFavorite'] = self::is_favorite( $attachment->ID );
		}

		return $response;
	}

	/**
	 * Limit a media-library query to favourites when the «Избранное» tab asks for it.
	 *
	 * Core drops unknown query keys before this filter, so the flag is read from the
	 * request; `wp_ajax_query_attachments()` has already checked `upload_files`.
	 *
	 * @param mixed $query WP_Query arguments.
	 * @return mixed
	 */
	public static function query( $query ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter inside core's capability-checked query-attachments action.
		$flag = isset( $_REQUEST['query']['hsFavorite'] ) && is_scalar( $_REQUEST['query']['hsFavorite'] )
			? sanitize_text_field( wp_unslash( (string) $_REQUEST['query']['hsFavorite'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! is_array( $query ) || ! self::truthy( $flag ) ) {
			return $query;
		}
		$meta_query          = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array();
		$meta_query[]        = array(
			'key'     => self::META_KEY,
			'compare' => 'EXISTS',
		);
		$query['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed meta_key lookup, one page of attachments.

		return $query;
	}

	/** Toggle a favourite for everyone. */
	public static function ajax(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Недостаточно прав для работы с медиатекой.', 'manacost' ) ), 403 );
		}
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Файл не найден. Обновите медиатеку.', 'manacost' ) ), 404 );
		}
		$favorite = self::truthy( isset( $_POST['favorite'] ) ? sanitize_text_field( wp_unslash( $_POST['favorite'] ) ) : '' );
		if ( $favorite ) {
			update_post_meta( $post->ID, self::META_KEY, '1' );
		} else {
			delete_post_meta( $post->ID, self::META_KEY );
		}
		wp_send_json_success(
			array(
				'id'       => $post->ID,
				'favorite' => self::is_favorite( $post->ID ),
			)
		);
	}

	/** Load the star and the tab wherever the media modal is available. */
	public static function enqueue(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$dir = __DIR__ . '/hs-media-favorites/';
		wp_enqueue_style( 'hs-media-favorites', plugins_url( 'hs-media-favorites/favorites.css', __FILE__ ), array( 'media-views' ), (string) filemtime( $dir . 'favorites.css' ) );
		wp_enqueue_script( 'hs-media-favorites', plugins_url( 'hs-media-favorites/favorites.js', __FILE__ ), array( 'media-views', 'wp-a11y' ), (string) filemtime( $dir . 'favorites.js' ), true );
		wp_localize_script(
			'hs-media-favorites',
			'hsMediaFavorites',
			array(
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
				'labels' => array(
					'tab'     => __( 'Избранное', 'manacost' ),
					'add'     => __( 'Добавить в избранное', 'manacost' ),
					'remove'  => __( 'Убрать из избранного', 'manacost' ),
					'added'   => __( 'Добавлено в избранное', 'manacost' ),
					'removed' => __( 'Убрано из избранного', 'manacost' ),
					'error'   => __( 'Не удалось изменить избранное. Повторите попытку.', 'manacost' ),
				),
			)
		);
	}

	/**
	 * Whether an attachment is a favourite.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function is_favorite( int $id ): bool {
		return '' !== (string) get_post_meta( $id, self::META_KEY, true );
	}

	/**
	 * Truthy request flag: 1, true, yes, on.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function truthy( $value ): bool {
		return is_scalar( $value ) && in_array( strtolower( (string) $value ), array( '1', 'true', 'yes', 'on' ), true );
	}
}

HS_Media_Favorites::register();
