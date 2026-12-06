<?php
/**
 * Read-only source of another author's public record. The edit screen is never loaded.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Author workspace source page and row action. */
final class HS_Roles_Author_Source {

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'page' ) );
		// Keep the read action visible after the deck list compacts its stock actions.
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 1001, 2 );
	}

	/** Register a contextual page, without adding a permanent menu item. */
	public static function page(): void {
		if ( ! HS_Roles_Author::applies() ) {
			return;
		}
		$title = __( 'Исходник для чтения', 'hs-roles' );
		$hook  = add_submenu_page( 'admin.php', $title, $title, 'read', HS_Roles_Author::SOURCE_PAGE, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * Link from a listed record to its read-only source.
	 *
	 * @param array<string, string> $actions Existing actions.
	 * @param WP_Post               $post    Record.
	 * @return array<string, string>
	 */
	public static function row_actions( array $actions, WP_Post $post ): array {
		if ( HS_Roles_Author_Scope::can_read_source( $post ) ) {
			$url                    = add_query_arg(
				array(
					'page' => HS_Roles_Author::SOURCE_PAGE,
					'post' => $post->ID,
				),
				admin_url( 'admin.php' )
			);
			$actions['read_source'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Посмотреть исходник', 'hs-roles' ) . '</a>';
		}
		return $actions;
	}

	/** Authorize before admin headers and enqueue only the source page's script. */
	public static function load(): void {
		self::get_record();
		wp_enqueue_script( 'hs-roles-author-source', plugin_dir_url( __FILE__ ) . 'author-source.js', array(), '1.0.0', true );
	}

	/** Require a GET request and recheck the record's visibility by ID. */
	private static function get_record(): WP_Post {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view, with capability and visibility checks.
		$id = isset( $_GET['post'] ) && is_string( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$post   = $id > 0 ? get_post( $id ) : null;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'GET' !== $method || ! $post instanceof WP_Post || ! HS_Roles_Author_Scope::can_read_source( $post ) ) {
			wp_die( esc_html__( 'Нет доступа к исходнику этой записи.', 'hs-roles' ), '', array( 'response' => 403 ) );
		}
		return $post;
	}

	/** Render plain selectable text, never execute a shortcode or render post HTML here. */
	public static function render(): void {
		$post = self::get_record();
		$deck = HS_Roles_Feed::POST_TYPE === $post->post_type;
		$back = $deck ? add_query_arg( 'post_type', HS_Roles_Feed::POST_TYPE, admin_url( 'edit.php' ) ) : admin_url( 'edit.php' );
		$text = $deck ? '[hs_deck id="' . $post->ID . '"]' : self::public_shortcodes( $post->post_content );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_the_title( $post ) ); ?></h1>
			<p>
				<a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'К списку', 'hs-roles' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( get_permalink( $post ) ); ?>"><?php esc_html_e( 'Открыть на сайте', 'hs-roles' ); ?></a>
			</p>
			<p><?php esc_html_e( 'Только чтение. Изменения не сохраняются. Полный текст доступен на сайте, здесь показаны шорткоды из открытой части записи.', 'hs-roles' ); ?></p>
			<?php if ( '' !== $text ) : ?>
				<p><label for="hs-author-source-text"><?php esc_html_e( 'Исходник для чтения', 'hs-roles' ); ?></label></p>
				<textarea id="hs-author-source-text" class="large-text code" rows="<?php echo $deck ? '2' : '16'; ?>" readonly><?php echo esc_textarea( $text ); ?></textarea>
				<p>
					<button type="button" class="button" id="hs-author-source-copy" hidden><?php esc_html_e( 'Скопировать шорткод', 'hs-roles' ); ?></button>
					<span id="hs-author-source-status" role="status" data-copied="<?php esc_attr_e( 'Скопировано', 'hs-roles' ); ?>" data-fallback="<?php esc_attr_e( 'Текст выделен. Скопируйте его вручную.', 'hs-roles' ); ?>"></span>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'Нет шорткодов, доступных для копирования.', 'hs-roles' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Copy only reviewed editorial tags. An unknown tag or block may contain access-controlled text.
	 * Do not emit source text or continue looking for snippets inside/after such a boundary.
	 *
	 * @param string $content Stored article content.
	 */
	private static function public_shortcodes( string $content ): string {
		$bg_kind  = '(?:\h+kind="(?:hero|trinket|anomaly|dark_gift|companion|timewarp|none)")?';
		$tag      = '\[(?:hs_bg_game\h+id="[a-f0-9]{8}"|hs_deck\h+id="[1-9][0-9]{0,9}"|hs_card\h+id="[A-Za-z0-9_]{1,60}"|hs_bg\h+id="[A-Za-z0-9_]{1,60}"' . $bg_kind . ')\h*/?\]';
		$pattern  = '~(' . $tag . ')|\[/(?:hs_card|hs_bg)\]|<!--|\[~';
		$offset   = 0;
		$snippets = array();
		for ( $index = 0; $index < 100; ++$index ) {
			if ( 1 !== preg_match( $pattern, $content, $matches, PREG_OFFSET_CAPTURE, $offset ) ) {
				break;
			}
			$token = $matches[0][0];
			if ( '[' === $token || '<!--' === $token ) {
				break;
			}
			if ( isset( $matches[1][0] ) ) {
				// A bare tooltip opener could pair with a different tag in the destination article.
				$snippets[] = 1 === preg_match( '~^\[hs_(?:card|bg)\h~', $token ) ? rtrim( substr( $token, 0, -1 ), " \t/" ) . ' /]' : $token;
			}
			$offset = $matches[0][1] + strlen( $token );
		}
		return implode( "\n", array_unique( $snippets ) );
	}
}
