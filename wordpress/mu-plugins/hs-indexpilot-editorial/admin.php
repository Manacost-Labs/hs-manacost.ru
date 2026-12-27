<?php
/**
 * Classic Editor and IndexPilot submenu.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** No public endpoints or save_post handlers. */
final class HS_IndexPilot_Admin {
	private const TABS = array(
		'dictionary' => 'Словарь',
		'analytics'  => 'Поиск и GEO',
		'freshness'  => 'Актуальность',
	);

	/** Load only alongside an active IndexPilot installation. */
	public static function boot(): void {
		if ( defined( 'INDEXPILOT_VERSION' ) ) {
			add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
			add_action( 'indexpilot_metabox_analysis', array( self::class, 'panel' ) );
			add_action( 'wp_ajax_hs_indexpilot_brief', array( self::class, 'brief' ) );
		}
	}

	/** Scope admin styles to the submenu. */
	public static function menu(): void {
		$screen = current_user_can( 'manage_options' )
			? add_submenu_page( 'indexpilot', 'SEO редакции', 'SEO редакции', 'manage_options', 'hs-indexpilot', array( self::class, 'page' ) )
			: add_submenu_page( 'edit.php', 'Проверка статей', 'Проверка статей', 'edit_others_posts', 'hs-indexpilot', array( self::class, 'page' ) );
		if ( $screen ) {
			add_action(
				'admin_print_styles-' . $screen,
				static function (): void {
					wp_enqueue_style( 'hs-indexpilot', plugins_url( 'admin.css', __FILE__ ), array(), '1.0' );
				}
			);
		}
	}

	/** Render a single module, never include a file based on user input. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( current_user_can( 'edit_others_posts' ) ) {
				require_once __DIR__ . '/freshness.php';
				echo '<div class="wrap hs-indexpilot"><h1>Проверка статей</h1>';
				HS_IndexPilot_Freshness::render();
				echo '</div>';
			}
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation.
		$selected = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tab      = isset( self::TABS[ $selected ] ) ? $selected : 'dictionary';
		if ( 'dictionary' === $tab ) {
			wp_enqueue_script( 'hs-indexpilot-dictionary', plugins_url( 'dictionary.js', __FILE__ ), array( 'wp-api-fetch' ), '1.1', true );
		}
		echo '<div class="wrap hs-indexpilot"><h1>SEO редакции</h1><nav aria-label="SEO редакции" class="nav-tab-wrapper">';
		foreach ( self::TABS as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => 'hs-indexpilot',
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			printf( '<a href="%s" class="nav-tab%s"%s>%s</a>', esc_url( $url ), $tab === $key ? ' nav-tab-active' : '', $tab === $key ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
		require_once __DIR__ . '/analytics.php';
		require_once __DIR__ . '/freshness.php';
		match ( $tab ) {
			'analytics' => HS_IndexPilot_Analytics::render(),
			'freshness' => HS_IndexPilot_Freshness::render(),
			default => HS_IndexPilot_Dictionary::render(),
		};
		echo '</div>';
	}

	/**
	 * Minimum cover width in pixels recommended for large Google Discover cards.
	 */
	public const DISCOVER_MIN_COVER_WIDTH = 1200;

	/**
	 * Use the native Analysis pane. The existing IndexPilot form owns saving.
	 *
	 * @param WP_Post $post Edited article.
	 */
	public static function panel( WP_Post $post ): void {
		if ( 'post' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		wp_enqueue_script( 'hs-indexpilot', plugins_url( 'editor.js', __FILE__ ), array(), '1.1', true );
		printf( '<section id="hs-ip" data-post="%d" data-nonce="%s"><h3>Тема и запросы</h3><div role="status"></div><div class="hs-ip-result"></div><button type="button" class="button">Обновить подсказки</button></section>', (int) $post->ID, esc_attr( wp_create_nonce( 'hs-ip-' . $post->ID ) ) );
	}

	/**
	 * Checks featured and Open Graph cover images against Google Discover requirements without disk I/O.
	 *
	 * @param int $thumbnail_id Post featured image attachment ID.
	 * @param int $og_image_id  Explicit IndexPilot Open Graph image attachment ID.
	 * @return list<string>
	 */
	public static function cover_warnings( int $thumbnail_id, int $og_image_id ): array {
		$warnings     = array();
		$effective_id = $og_image_id > 0 ? $og_image_id : $thumbnail_id;
		if ( $effective_id > 0 ) {
			$width  = 0;
			$height = 0;
			if ( function_exists( 'wp_get_attachment_metadata' ) ) {
				$meta = wp_get_attachment_metadata( $effective_id );
				if ( is_array( $meta ) ) {
					$width  = ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
					$height = ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;
				}
			}
			if ( $width <= 0 && function_exists( 'wp_get_attachment_image_src' ) ) {
				$src = wp_get_attachment_image_src( $effective_id, 'full' );
				if ( is_array( $src ) ) {
					$width  = (int) $src[1];
					$height = (int) $src[2];
				}
			}
			if ( $width > 0 && $width < self::DISCOVER_MIN_COVER_WIDTH ) {
				$dims       = $height > 0 ? $width . '×' . $height . ' px' : $width . ' px';
				$warnings[] = 'Обложка ' . $dims . ': для крупных карточек Google Discover нужна ширина не меньше ' . self::DISCOVER_MIN_COVER_WIDTH . ' px.';
			}
		}
		if ( $og_image_id > 0 && $thumbnail_id > 0 && $og_image_id !== $thumbnail_id ) {
			$warnings[] = 'Картинка для соцсетей (og:image) отличается от миниатюры записи — проверьте после замены обложки.';
		}
		return $warnings;
	}

	/**
	 * Resolves a cover attachment ID from unsaved editor form input (treating explicit empty string as cleared) or saved DB fallback.
	 *
	 * @param array<string, mixed> $input Unsaved form inputs keyed by field name.
	 * @param string               $key   Input field name.
	 * @param int                  $saved Saved attachment ID fallback when the key is omitted.
	 * @return int
	 */
	public static function resolve_cover_id( array $input, string $key, int $saved ): int {
		if ( ! array_key_exists( $key, $input ) ) {
			return max( 0, $saved );
		}
		$raw = is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
		return max( 0, (int) $raw );
	}

	/** Resolve only the unsaved taxonomy selection. No post body is needed. */
	public static function brief(): void {
		$id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_ajax_referer( 'hs-ip-' . $id );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || 'post' !== get_post_type( $id ) ) {
			wp_send_json_error( null, 403 );
		}
		$ids   = isset( $_POST['categories'] ) ? sanitize_text_field( wp_unslash( $_POST['categories'] ) ) : '';
		$names = isset( $_POST['tags'] ) ? sanitize_text_field( wp_unslash( $_POST['tags'] ) ) : '';
		if ( strlen( $names ) > 16000 || strlen( $ids ) > 2000 || ( '' !== $ids && ! preg_match( '/^\d+(,\d+)*$/D', $ids ) ) ) {
			wp_send_json_error( null, 400 );
		}
		$categories = wp_parse_id_list( $ids );
		$names      = array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $names ) ) ) ) );
		if ( count( $categories ) > 100 || count( $names ) > 100 ) {
			wp_send_json_error( null, 400 );
		}
		$cats = $categories ? get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'include'    => $categories,
			)
		) : array();
		$tags = $names ? get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => false,
				'name'       => $names,
			)
		) : array();
		if ( ! is_array( $cats ) || ! is_array( $tags ) ) {
			wp_send_json_error( null, 503 );
		}
		$pending     = array_udiff( $names, array_column( $tags, 'name' ), 'strcasecmp' );
		$brief       = HS_IndexPilot_Topics::selection( $cats, $tags, $pending );
		$terms       = array_merge( array_column( $cats, 'name' ), $names );
		$saved_thumb = function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $id ) : 0;
		$saved_og    = (int) get_post_meta( $id, '_indexpilot_og_image_id', true );
		$posted      = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
		if ( isset( $_POST['thumbnail_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
			$posted['thumbnail_id'] = sanitize_text_field( wp_unslash( $_POST['thumbnail_id'] ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
		if ( isset( $_POST['og_image_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
			$posted['og_image_id'] = sanitize_text_field( wp_unslash( $_POST['og_image_id'] ) );
		}
		$thumb = self::resolve_cover_id( $posted, 'thumbnail_id', $saved_thumb );
		$og    = self::resolve_cover_id( $posted, 'og_image_id', $saved_og );
		wp_send_json_success(
			array(
				'terms'          => $terms,
				'brief'          => $brief,
				'cover_warnings' => self::cover_warnings( $thumb, $og ),
			)
		);
	}
}
